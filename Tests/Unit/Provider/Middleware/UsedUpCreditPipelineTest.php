<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Provider\Middleware;

use Closure;
use Netresearch\NrLlm\Domain\DTO\FallbackChain;
use Netresearch\NrLlm\Domain\Enum\FailureClass;
use Netresearch\NrLlm\Domain\Model\LlmConfiguration;
use Netresearch\NrLlm\Domain\Repository\LlmConfigurationRepository;
use Netresearch\NrLlm\Provider\Exception\FallbackChainExhaustedException;
use Netresearch\NrLlm\Provider\Exception\ProviderConnectionException;
use Netresearch\NrLlm\Provider\Exception\ProviderCreditExhaustedException;
use Netresearch\NrLlm\Provider\Exception\ProviderRateLimitException;
use Netresearch\NrLlm\Provider\Fallback\FallbackCandidateResolver;
use Netresearch\NrLlm\Provider\Middleware\CircuitBreakerMiddleware;
use Netresearch\NrLlm\Provider\Middleware\FailureClassifier;
use Netresearch\NrLlm\Provider\Middleware\FallbackMiddleware;
use Netresearch\NrLlm\Provider\Middleware\MiddlewarePipeline;
use Netresearch\NrLlm\Provider\Middleware\ProviderCallContext;
use Netresearch\NrLlm\Provider\Middleware\ProviderOperation;
use Netresearch\NrLlm\Provider\Middleware\TelemetryMiddleware;
use Netresearch\NrLlm\Service\Health\ProviderHealthServiceInterface;
use Netresearch\NrLlm\Service\Telemetry\ProviderRetryCounter;
use Netresearch\NrLlm\Specialized\Exception\ServiceConfigurationException;
use Netresearch\NrLlm\Specialized\Exception\ServiceQuotaExceededException;
use Netresearch\NrLlm\Specialized\Exception\ServiceUnavailableException;
use Netresearch\NrLlm\Specialized\Exception\SpecializedServiceException;
use Netresearch\NrLlm\Tests\Unit\Fixture\InMemoryCircuitBreakerStore;
use Netresearch\NrLlm\Tests\Unit\Fixture\InMemoryTelemetryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Throwable;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Context\Context;

/**
 * What the pipeline makes of used-up credit and of too many requests: the
 * fallback, the circuit, the telemetry row and the log line (ADR-339).
 */
#[CoversClass(FailureClassifier::class)]
#[CoversClass(FallbackMiddleware::class)]
#[CoversClass(CircuitBreakerMiddleware::class)]
#[CoversClass(TelemetryMiddleware::class)]
#[CoversClass(ProviderCreditExhaustedException::class)]
final class UsedUpCreditPipelineTest extends TestCase
{
    private InMemoryTelemetryRepository $telemetry;

    private InMemoryCircuitBreakerStore $circuits;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->telemetry = new InMemoryTelemetryRepository();
        $this->circuits  = new InMemoryCircuitBreakerStore();
    }

    #[Test]
    #[DataProvider('limits')]
    public function aSecondConfigurationAnswersAndTheRowNamesTheReason(Throwable $refusal, string $reason, bool $opensTheCircuit): void
    {
        $answer = $this->ask(['primary' => $refusal, 'alt' => 'answer']);

        self::assertSame('answer', $answer);
        self::assertCount(1, $this->telemetry->records);
        $row = $this->telemetry->records[0];
        self::assertTrue($row->success);
        self::assertSame('alt', $row->servedConfigurationIdentifier);
        self::assertSame($reason, $row->errorReason);
        self::assertStringContainsString('"reason":"' . $reason . '"', implode("\n", $this->logged));
        self::assertSame($opensTheCircuit, $this->circuits->load('primary')->openedAt !== null);
    }

    #[Test]
    #[DataProvider('limits')]
    public function withoutASecondConfigurationTheRefusalAndItsReasonStand(Throwable $refusal, string $reason, bool $opensTheCircuit): void
    {
        try {
            $this->ask(['primary' => $refusal]);
            self::fail('The refusal was swallowed.');
        } catch (Throwable $caught) {
            self::assertSame($refusal, $caught);
        }

        self::assertFalse($this->telemetry->records[0]->success);
        self::assertSame($reason, $this->telemetry->records[0]->errorReason);
        self::assertSame($opensTheCircuit, $this->circuits->load('primary')->openedAt !== null);
    }

    /**
     * @return iterable<string, array{Throwable, string, bool}>
     */
    public static function limits(): iterable
    {
        yield 'used-up credit' => [new ProviderCreditExhaustedException(429), 'insufficient_quota', false];
        yield 'used-up credit with another status' => [new ProviderCreditExhaustedException(402), 'insufficient_quota', false];
        yield 'too many requests' => [new ProviderRateLimitException('slow down', 429), 'rate_limit_exceeded', true];
        yield 'too many requests with another status' => [new ProviderRateLimitException('slow down', 402), 'rate_limit_exceeded', true];
    }

    /**
     * The row is about the configuration that was asked for. What a fallback
     * said is in the log.
     */
    #[Test]
    public function theReasonOfAFallbackIsNotTheOneOfThePrimary(): void
    {
        try {
            $this->ask(['primary' => new ProviderConnectionException('down'), 'alt' => new ProviderCreditExhaustedException(429)]);
            self::fail('The chain did not fail.');
        } catch (FallbackChainExhaustedException $chain) {
            self::assertInstanceOf(ProviderCreditExhaustedException::class, ProviderCreditExhaustedException::causeOf($chain));
        }

        self::assertSame('', $this->telemetry->records[0]->errorReason);
        self::assertStringContainsString('insufficient_quota', $this->logged[1]);
    }

    #[Test]
    public function aCallThatWorkedHasNoReason(): void
    {
        self::assertSame('answer', $this->ask(['primary' => 'answer']));
        self::assertSame('', $this->telemetry->records[0]->errorReason);
    }

    #[Test]
    public function aSpecializedServiceNamesItsReasonToo(): void
    {
        self::assertSame('insufficient_quota', FailureClassifier::reason(ServiceQuotaExceededException::creditExhausted('image', 'dall-e', 429)));
        self::assertSame('rate_limit_exceeded', FailureClassifier::reason(ServiceQuotaExceededException::rateLimitExceeded('image')));
        self::assertSame('', FailureClassifier::reason(ServiceQuotaExceededException::quotaExceeded('image', 'requests')));
        self::assertSame('', FailureClassifier::reason(new RuntimeException('something else')));
    }

    /**
     * The exceptions of the services name other reasons in their context.
     */
    #[Test]
    #[DataProvider('failuresOfAServiceThatAreNoLimit')]
    public function aFailureOfAServiceThatIsNoLimitHasNoReason(SpecializedServiceException $failure): void
    {
        self::assertNotSame('', $failure->context['reason'] ?? '');

        try {
            $this->ask(['primary' => $failure]);
            self::fail('The failure was swallowed.');
        } catch (SpecializedServiceException $caught) {
            self::assertSame($failure, $caught);
        }

        self::assertSame('', $this->telemetry->records[0]->errorReason);
    }

    /**
     * @return iterable<string, array{SpecializedServiceException}>
     */
    public static function failuresOfAServiceThatAreNoLimit(): iterable
    {
        yield 'a wrong key' => [ServiceConfigurationException::invalidApiKey('image', 'fal', 401)];
        yield 'no key' => [ServiceUnavailableException::notConfigured('image', 'fal')];
    }

    #[Test]
    public function theCauseIsFoundWhereverItIsWrapped(): void
    {
        $cause = new ProviderCreditExhaustedException(402);

        self::assertSame($cause, ProviderCreditExhaustedException::causeOf($cause));
        self::assertSame($cause, ProviderCreditExhaustedException::causeOf(new RuntimeException('run failed', 0, $cause)));
        self::assertSame($cause, ProviderCreditExhaustedException::causeOf(FallbackChainExhaustedException::fromAttempts([
            ['configuration' => 'a', 'error' => $cause],
            ['configuration' => 'b', 'error' => new ProviderConnectionException('down')],
        ])));
        self::assertNull(ProviderCreditExhaustedException::causeOf(new RuntimeException('run failed', 0, new ProviderRateLimitException('slow down', 429))));
    }

    #[Test]
    public function creditDoesNotComeBackByWaiting(): void
    {
        self::assertFalse(FailureClass::CREDIT_EXHAUSTED->isRetryableLater());
        foreach (array_diff_key(FailureClass::cases(), [array_search(FailureClass::CREDIT_EXHAUSTED, FailureClass::cases(), true) => true]) as $class) {
            self::assertSame($class->isRetryable(), $class->isRetryableLater(), $class->value);
        }
    }

    /**
     * @param array<string, string|Throwable> $answers by configuration; the first one is asked, the others are its fallbacks
     */
    private function ask(array $answers): mixed
    {
        $configurations = [];
        foreach (array_keys($answers) as $identifier) {
            $configurations[$identifier] = new LlmConfiguration();
            $configurations[$identifier]->setIdentifier($identifier);
            $configurations[$identifier]->setIsActive(true);
        }

        $primary = $configurations['primary'];
        $primary->setFallbackChainDTO(new FallbackChain(array_values(array_diff(array_keys($answers), ['primary']))));
        $repository = self::createStub(LlmConfigurationRepository::class);
        $repository->method('findOneByIdentifier')->willReturnCallback(static fn (string $identifier): ?LlmConfiguration => $configurations[$identifier] ?? null);
        $health = self::createStub(ProviderHealthServiceInterface::class);
        $health->method('reorder')->willReturnArgument(0);
        $settings = self::createStub(ExtensionConfiguration::class);
        $settings->method('get')->willReturn(['telemetry' => ['enabled' => '1'], 'circuitBreaker' => ['enabled' => '1', 'failureThreshold' => 1, 'cooldownSeconds' => 30]]);
        $logger = new class (function (string $line): void {
            $this->logged[] = $line;
        }) extends AbstractLogger {
            /**
             * @param Closure(string): void $write
             */
            public function __construct(private readonly Closure $write) {}

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                ($this->write)($message . ' ' . json_encode(array_filter($context, is_string(...)), JSON_THROW_ON_ERROR));
            }
        };

        return (new MiddlewarePipeline([
            new TelemetryMiddleware($this->telemetry, new Context(), $settings, $logger, new ProviderRetryCounter()),
            new FallbackMiddleware(new FallbackCandidateResolver($repository), $logger, $health),
            new CircuitBreakerMiddleware($this->circuits, $settings),
        ]))->run(
            ProviderCallContext::forConfiguration(ProviderOperation::Chat, $primary),
            static function (ProviderCallContext $context) use ($answers): string {
                $answer = $answers[$context->configuration?->getIdentifier() ?? ''];

                return $answer instanceof Throwable ? throw $answer : $answer;
            },
        );
    }
}

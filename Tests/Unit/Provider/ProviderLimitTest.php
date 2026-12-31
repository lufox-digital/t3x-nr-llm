<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Provider;

use Closure;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Netresearch\NrLlm\Domain\ValueObject\ToolSpec;
use Netresearch\NrLlm\Provider\AbstractProvider;
use Netresearch\NrLlm\Provider\AzureOpenAiProvider;
use Netresearch\NrLlm\Provider\ClaudeProvider;
use Netresearch\NrLlm\Provider\Contract\StreamingCapableInterface;
use Netresearch\NrLlm\Provider\Exception\ProviderConnectionException;
use Netresearch\NrLlm\Provider\Exception\ProviderCreditExhaustedException;
use Netresearch\NrLlm\Provider\Exception\ProviderRateLimitException;
use Netresearch\NrLlm\Provider\Exception\ProviderResponseException;
use Netresearch\NrLlm\Provider\GeminiProvider;
use Netresearch\NrLlm\Provider\GroqProvider;
use Netresearch\NrLlm\Provider\MistralProvider;
use Netresearch\NrLlm\Provider\OllamaProvider;
use Netresearch\NrLlm\Provider\OpenAiProvider;
use Netresearch\NrLlm\Provider\OpenRouterProvider;
use Netresearch\NrLlm\Service\Telemetry\ProviderRetryCounter;
use Netresearch\NrLlm\Tests\Unit\AbstractUnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use ReflectionProperty;
use Stringable;
use Throwable;

/**
 * What an adapter makes of a refusal because of credit or of too many requests,
 * from the answer on the wire to the exception, the log and the next request.
 */
#[CoversClass(AbstractProvider::class)]
#[CoversClass(OpenRouterProvider::class)]
#[CoversClass(OpenAiProvider::class)]
#[CoversClass(ProviderCreditExhaustedException::class)]
#[CoversClass(ProviderRateLimitException::class)]
final class ProviderLimitTest extends AbstractUnitTestCase
{
    /** A text that must not leave the answer of the provider. */
    private const TEXT = 'Account acct_4711 has 0.00 USD left';

    /** @var list<ResponseInterface> */
    private array $answers = [];

    private int $requests = 0;

    /** @var list<string> */
    private array $logged = [];

    /**
     * @param class-string<AbstractProvider> $adapter
     * @param array<string, mixed>           $body
     */
    #[Test]
    #[DataProvider('creditRefusals')]
    public function usedUpCreditIsNamedAndNeverTriedAgain(string $adapter, int $status, array $body): void
    {
        $this->answers = [new Response($status, ['Retry-After' => '0'], json_encode($body, JSON_THROW_ON_ERROR)), $this->anAnswer()];

        try {
            $this->adapter($adapter)->chatCompletion([['role' => 'user', 'content' => 'Hi']]);
            self::fail('The refusal was not raised.');
        } catch (ProviderRateLimitException $refusal) {
            self::assertInstanceOf(ProviderCreditExhaustedException::class, $refusal);
        }

        self::assertSame('insufficient_quota', $refusal->reason());
        self::assertSame($status, $refusal->getCode());
        self::assertSame($status, $refusal->httpStatus);
        self::assertStringContainsString('An administrator has to act', $refusal->getMessage());
        self::assertStringNotContainsString(self::TEXT, $refusal->getMessage());
        self::assertStringContainsString(self::TEXT, $refusal->responseBody);
        self::assertSame(1, $this->requests);
        self::assertCount(1, $this->logged);
        self::assertStringContainsString('insufficient_quota', $this->logged[0]);
        self::assertStringNotContainsString('rate_limit_exceeded', $this->logged[0]);
        self::assertStringNotContainsString(self::TEXT, $this->logged[0]);
    }

    /**
     * @return iterable<string, array{class-string<AbstractProvider>, int, array<string, mixed>}>
     */
    public static function creditRefusals(): iterable
    {
        yield 'OpenAI' => [OpenAiProvider::class, 429, ['error' => ['message' => self::TEXT, 'type' => 'insufficient_quota', 'code' => 'insufficient_quota']]];
        yield 'Claude' => [ClaudeProvider::class, 429, ['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => self::TEXT, 'details' => ['error_code' => 'enforced_spend_limit_reached']]]];
        yield 'Claude, billing' => [ClaudeProvider::class, 402, ['type' => 'error', 'error' => ['type' => 'billing_error', 'message' => self::TEXT]]];
        yield 'Gemini' => [GeminiProvider::class, 402, ['error' => ['code' => 402, 'message' => self::TEXT]]];
        yield 'Groq' => [GroqProvider::class, 400, ['error' => ['message' => self::TEXT, 'code' => 'blocked_api_access']]];
        yield 'Mistral' => [MistralProvider::class, 402, ['message' => self::TEXT, 'code' => '2308', 'type' => 'billing_wallet_depleted']];
        yield 'Ollama' => [OllamaProvider::class, 402, ['error' => self::TEXT]];
        yield 'OpenRouter' => [OpenRouterProvider::class, 402, ['error' => ['code' => 402, 'message' => self::TEXT]]];
        yield 'OpenRouter, a budget' => [OpenRouterProvider::class, 403, ['error' => ['code' => 403, 'message' => self::TEXT, 'metadata' => ['limit_source' => 'openrouter_key_limit']]]];
    }

    /**
     * @param class-string<AbstractProvider> $adapter
     */
    #[Test]
    #[DataProvider('adapters')]
    public function tooManyRequestsAreTriedAgainWhenTheProviderNamesATime(string $adapter): void
    {
        $counter       = new ProviderRetryCounter();
        $this->answers = [$this->refusal(['Retry-After' => '0']), $this->refusal(['Retry-After' => '0']), $this->anAnswer()];

        $this->adapter($adapter, retries: $counter)->chatCompletion([['role' => 'user', 'content' => 'Hi']]);

        self::assertSame(3, $this->requests);
        self::assertSame(2, $counter->total());
        self::assertCount(2, $this->logged);
        self::assertStringContainsString('rate_limit_exceeded', $this->logged[0]);
        self::assertStringNotContainsString(self::TEXT, $this->logged[0]);
    }

    /**
     * @return iterable<string, array{class-string<AbstractProvider>}>
     */
    public static function adapters(): iterable
    {
        foreach ([OpenAiProvider::class, AzureOpenAiProvider::class, OpenRouterProvider::class] as $adapter) {
            yield substr((string) strrchr($adapter, '\\'), 1) => [$adapter];
        }
    }

    /**
     * @param class-string<AbstractProvider> $adapter
     */
    #[Test]
    #[DataProvider('adapters')]
    public function theNamedTimeIsWaited(string $adapter): void
    {
        $this->answers = [$this->refusal(['Retry-After' => '1']), $this->anAnswer()];

        $start = hrtime(true);
        $this->adapter($adapter)->chatCompletion([['role' => 'user', 'content' => 'Hi']]);

        self::assertGreaterThanOrEqual(1.0, (hrtime(true) - $start) / 1e9);
        self::assertSame(2, $this->requests);
    }

    /**
     * @param class-string<AbstractProvider> $adapter
     * @param array<string, string>          $headers
     */
    #[Test]
    #[DataProvider('timesNobodyWaitsFor')]
    public function withoutATimeOrWithALongOneNobodyWaits(string $adapter, array $headers, ?int $retryAfter, int $retries): void
    {
        $this->answers = [$this->refusal($headers), $this->anAnswer()];

        $start = hrtime(true);
        try {
            $this->adapter($adapter, $retries)->chatCompletion([['role' => 'user', 'content' => 'Hi']]);
            self::fail('The refusal was not raised.');
        } catch (ProviderRateLimitException $refusal) {
            self::assertNotInstanceOf(ProviderCreditExhaustedException::class, $refusal);
            self::assertSame('rate_limit_exceeded', $refusal->reason());
            self::assertSame($retryAfter, $refusal->retryAfter);
            self::assertSame(429, $refusal->getCode());
        }

        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
        self::assertSame(1, $this->requests);
    }

    /**
     * @return iterable<string, array{class-string<AbstractProvider>, array<string, string>, ?int, int}>
     */
    public static function timesNobodyWaitsFor(): iterable
    {
        foreach (self::adapters() as $name => [$adapter]) {
            yield $name . ', no time' => [$adapter, [], null, 3];
            yield $name . ', a time over the limit' => [$adapter, ['Retry-After' => '11'], 11, 3];
            yield $name . ', retries are switched off' => [$adapter, ['Retry-After' => '0'], 0, 0];
        }
    }

    /**
     * Each wait is short enough, all of them together are not.
     */
    #[Test]
    public function allWaitsOfOneCallHaveOneLimit(): void
    {
        $this->answers = [$this->refusal(['Retry-After' => '1']), $this->refusal(['Retry-After' => '10']), $this->anAnswer()];

        $this->expectException(ProviderRateLimitException::class);
        try {
            $this->adapter(OpenAiProvider::class)->chatCompletion([['role' => 'user', 'content' => 'Hi']]);
        } finally {
            self::assertSame(2, $this->requests);
        }
    }

    /**
     * A stream that was refused before its first text falls back to a blocking
     * request, but only after the time the provider names.
     */
    #[Test]
    #[DataProvider('refusalsOfAStream')]
    public function aRefusedStreamIsSentAgainOnlyAfterANamedTime(string $code, ?string $retryAfter, int $requests): void
    {
        $output        = [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Hello']]]];
        $this->answers = [
            new Response(429, $retryAfter === null ? [] : ['Retry-After' => $retryAfter], json_encode(['error' => ['code' => $code]], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode(['status' => 'completed', 'output' => $output], JSON_THROW_ON_ERROR)),
        ];
        $adapter = $this->adapter(OpenAiProvider::class);
        self::assertInstanceOf(OpenAiProvider::class, $adapter);

        $answer = null;
        try {
            $answer = $adapter->chatCompletionWithToolsStreamingText(
                [['role' => 'user', 'content' => 'Hi']],
                [new ToolSpec(name: 'read', description: 'Reads.', parameters: ['type' => 'object'])],
                ['model' => 'gpt-6-sol', 'openai_tools_transport' => 'responses'],
                static function (string $text): void {},
            )->content;
        } catch (ProviderRateLimitException $refusal) {
            self::assertSame($code, $refusal->reason());
        }

        self::assertSame($requests, $this->requests);
        self::assertSame($requests === 2 ? 'Hello' : null, $answer);
    }

    /**
     * The stream and the blocking request after it are one call for the person.
     */
    #[Test]
    public function aStreamAndTheRequestAfterItShareTheLimitOfTheWaits(): void
    {
        $output        = [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Hello']]]];
        $completed     = new Response(200, [], json_encode(['status' => 'completed', 'output' => $output], JSON_THROW_ON_ERROR));
        $this->answers = [$this->refusal(['Retry-After' => '1']), $this->refusal(['Retry-After' => '10']), $completed, $this->refusal(['Retry-After' => '1']), $completed];
        $adapter       = $this->adapter(OpenAiProvider::class);
        self::assertInstanceOf(OpenAiProvider::class, $adapter);
        $ask = static fn (): string => $adapter->chatCompletionWithToolsStreamingText(
            [['role' => 'user', 'content' => 'Hi']],
            [new ToolSpec(name: 'read', description: 'Reads.', parameters: ['type' => 'object'])],
            ['model' => 'gpt-6-sol', 'openai_tools_transport' => 'responses'],
            static function (string $text): void {},
        )->content;

        try {
            $ask();
            self::fail('The second refusal names a time that is over the limit.');
        } catch (ProviderRateLimitException) {
            self::assertSame(2, $this->requests);
        }

        // The next call has the whole limit again.
        $this->requests = 3;
        self::assertSame('Hello', $ask());
        self::assertSame(0, (new ReflectionProperty(AbstractProvider::class, 'waitedBefore'))->getValue($adapter));
    }

    /**
     * The refused stream was the first try, so the retries of the provider
     * record cover both kinds of requests together.
     */
    #[Test]
    #[TestWith([0, 1, false])]
    #[TestWith([1, 2, false])]
    #[TestWith([2, 3, true])]
    public function aRefusedStreamCountsAsATry(int $maxRetries, int $requests, bool $isAnswered): void
    {
        $output    = [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Hello']]]];
        $completed = new Response(200, [], json_encode(['status' => 'completed', 'output' => $output], JSON_THROW_ON_ERROR));
        $adapter   = $this->adapter(OpenAiProvider::class, $maxRetries);
        self::assertInstanceOf(OpenAiProvider::class, $adapter);

        // The second call has all of its retries again.
        foreach ([1, 2] as $call) {
            $this->requests = 0;
            $this->answers  = [$this->refusal(['Retry-After' => '0']), $this->refusal(['Retry-After' => '0']), $completed];
            $answer         = null;
            try {
                $answer = $adapter->chatCompletionWithToolsStreamingText(
                    [['role' => 'user', 'content' => 'Hi']],
                    [new ToolSpec(name: 'read', description: 'Reads.', parameters: ['type' => 'object'])],
                    ['model' => 'gpt-6-sol', 'openai_tools_transport' => 'responses'],
                    static function (string $text): void {},
                )->content;
            } catch (ProviderRateLimitException) {
                // Expected where no retry is left.
            }

            self::assertSame($requests, $this->requests, 'call ' . $call);
            self::assertSame($isAnswered ? 'Hello' : null, $answer);
        }
    }

    /**
     * A limit or an overload can be reported inside a stream that has begun. The
     * stream was the first try then too, and text that was shown is not sent
     * again.
     *
     * @param class-string<Throwable>|null $failure
     */
    #[Test]
    #[DataProvider('refusalsInsideAStream')]
    public function aStreamThatEndsWithARefusalCountsAsATry(string $event, string $code, string $text, int $maxRetries, int $requests, ?string $failure): void
    {
        $error = ['code' => $code, 'message' => self::TEXT];
        $body  = $text === '' ? '' : 'data: ' . json_encode(['type' => 'response.output_text.delta', 'delta' => $text], JSON_THROW_ON_ERROR) . "\n\n";
        $body .= 'data: ' . json_encode($event === 'error' ? ['type' => $event] + $error : ['type' => $event, 'response' => ['status' => 'failed', 'error' => $error, 'output' => []]], JSON_THROW_ON_ERROR) . "\n\n";
        $output    = [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Hello']]]];
        $completed = json_encode(['status' => 'completed', 'output' => $output], JSON_THROW_ON_ERROR);
        $adapter   = $this->adapter(OpenAiProvider::class, $maxRetries);
        self::assertInstanceOf(OpenAiProvider::class, $adapter);

        // The second call has all of its retries again.
        foreach ([1, 2] as $call) {
            $this->requests = 0;
            $this->logged   = [];
            $this->answers  = [new Response(200, ['Content-Type' => 'text/event-stream'], $body), $this->refusal(['Retry-After' => '0']), new Response(200, [], $completed)];
            $answer         = null;
            $thrown         = null;
            try {
                $answer = $adapter->chatCompletionWithToolsStreamingText(
                    [['role' => 'user', 'content' => 'Hi']],
                    [new ToolSpec(name: 'read', description: 'Reads.', parameters: ['type' => 'object'])],
                    ['model' => 'gpt-6-sol', 'openai_tools_transport' => 'responses'],
                    static function (string $text): void {},
                )->content;
            } catch (Throwable $thrown) {
                // Compared below.
            }

            self::assertSame($requests, $this->requests, 'call ' . $call);
            self::assertSame($failure, $thrown instanceof Throwable ? $thrown::class : null);
            self::assertSame($failure === null ? 'Hello' : null, $answer);
            if ($thrown instanceof ProviderRateLimitException) {
                self::assertSame('rate_limit_exceeded', $thrown->reason());
                self::assertStringContainsString('rate_limit_exceeded', implode('', $this->logged));
            }

            self::assertStringNotContainsString(self::TEXT, implode('', $this->logged));
        }
    }

    /**
     * @return iterable<string, array{string, string, string, int, int, class-string<Throwable>|null}>
     */
    public static function refusalsInsideAStream(): iterable
    {
        yield 'too many requests, no retry' => ['error', 'rate_limit_exceeded', '', 0, 1, ProviderRateLimitException::class];
        yield 'too many requests in a failed response, no retry' => ['response.failed', 'rate_limit_exceeded', '', 0, 1, ProviderRateLimitException::class];
        yield 'too many requests, one retry' => ['error', 'rate_limit_exceeded', '', 1, 2, ProviderRateLimitException::class];
        yield 'too many requests, two retries' => ['error', 'rate_limit_exceeded', '', 2, 3, null];
        yield 'too many requests after text' => ['error', 'rate_limit_exceeded', 'Hel', 3, 1, ProviderRateLimitException::class];
        yield 'an overload, no retry' => ['error', 'server_error', '', 0, 1, ProviderConnectionException::class];
        yield 'an overload after text' => ['error', 'server_error', 'Hel', 3, 1, ProviderConnectionException::class];
    }

    /**
     * @return iterable<string, array{string, ?string, int}>
     */
    public static function refusalsOfAStream(): iterable
    {
        yield 'used-up credit' => ['insufficient_quota', '0', 1];
        yield 'too many requests, a named time' => ['rate_limit_exceeded', '0', 2];
        yield 'too many requests, no time' => ['rate_limit_exceeded', null, 1];
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function aBudgetThatRunningRequestsHoldIsNoUsedUpCredit(bool $streamed): void
    {
        $this->answers = [new Response(402, [], '{"error":{"code":402,"message":"Wait","metadata":{"limit_source":"openrouter_in_flight_budget"}}}')];

        try {
            $this->chat($this->adapter(OpenRouterProvider::class), $streamed);
            self::fail('The refusal was not raised.');
        } catch (ProviderRateLimitException $refusal) {
            self::assertSame('rate_limit_exceeded', $refusal->reason());
            self::assertSame(402, $refusal->httpStatus);
        }
    }

    /**
     * No other provider documents a 402 that passes by itself.
     */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function a402OfAnotherProviderIsNoRateLimit(bool $streamed): void
    {
        $this->answers = [new Response(402, [], '{"error":{"message":"Pay"}}')];

        try {
            $this->chat($this->adapter(GroqProvider::class), $streamed);
            self::fail('The refusal was not raised.');
        } catch (ProviderResponseException $refusal) {
            self::assertNotInstanceOf(ProviderRateLimitException::class, $refusal);
            self::assertSame(402, $refusal->httpStatus);
        }
    }

    /**
     * A failure inside an answer comes with status 200, on the Responses
     * transport, blocking and streamed.
     */
    #[Test]
    #[DataProvider('failuresInsideAnAnswer')]
    public function creditThatEndsInsideAnAnswerIsNamedToo(string $type, string $answer, bool $streamed): void
    {
        $this->answers = [new Response(200, ['Content-Type' => $type], $answer), $this->anAnswer()];
        $adapter       = $this->adapter(OpenAiProvider::class);
        self::assertInstanceOf(OpenAiProvider::class, $adapter);
        $tools   = [new ToolSpec(name: 'read', description: 'Reads.', parameters: ['type' => 'object'])];
        $options = ['model' => 'gpt-6-sol', 'openai_tools_transport' => 'responses'];

        try {
            $streamed
                ? $adapter->chatCompletionWithToolsStreamingText([['role' => 'user', 'content' => 'Hi']], $tools, $options, static function (string $text): void {})
                : $adapter->chatCompletionWithTools([['role' => 'user', 'content' => 'Hi']], $tools, $options);
            self::fail('The refusal was not raised.');
        } catch (ProviderCreditExhaustedException $refusal) {
            self::assertSame(429, $refusal->getCode());
        }

        self::assertSame(1, $this->requests);
        self::assertStringNotContainsString(self::TEXT, $refusal->getMessage() . implode('', $this->logged));
    }

    /**
     * The same code with HTTP 429 is a rate limit too.
     */
    #[Test]
    public function tooManyRequestsInsideAnAnswerAreNamedToo(): void
    {
        $this->answers = [new Response(200, [], json_encode(['status' => 'failed', 'error' => ['code' => 'rate_limit_exceeded', 'message' => self::TEXT], 'output' => []], JSON_THROW_ON_ERROR))];
        $adapter       = $this->adapter(OpenAiProvider::class);
        self::assertInstanceOf(OpenAiProvider::class, $adapter);

        try {
            $adapter->chatCompletionWithTools(
                [['role' => 'user', 'content' => 'Hi']],
                [new ToolSpec(name: 'read', description: 'Reads.', parameters: ['type' => 'object'])],
                ['model' => 'gpt-6-sol', 'openai_tools_transport' => 'responses'],
            );
            self::fail('The refusal was not raised.');
        } catch (ProviderRateLimitException $refusal) {
            self::assertSame('rate_limit_exceeded', $refusal->reason());
            self::assertSame(429, $refusal->getCode());
        }

        self::assertCount(1, $this->logged);
        self::assertStringNotContainsString(self::TEXT, $this->logged[0]);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function failuresInsideAnAnswer(): iterable
    {
        $error  = ['code' => 'insufficient_quota', 'message' => self::TEXT];
        $failed = ['status' => 'failed', 'error' => $error, 'output' => []];
        yield 'blocking' => ['application/json', json_encode($failed, JSON_THROW_ON_ERROR), false];
        yield 'streamed, the answer failed' => ['text/event-stream', 'data: ' . json_encode(['type' => 'response.failed', 'response' => $failed], JSON_THROW_ON_ERROR) . "\n\n", true];
        yield 'streamed, an error' => ['text/event-stream', 'data: ' . json_encode(['type' => 'error'] + $error, JSON_THROW_ON_ERROR) . "\n\n", true];
    }

    private function chat(AbstractProvider $adapter, bool $streamed): void
    {
        $messages = [['role' => 'user', 'content' => 'Hi']];
        if (!$streamed) {
            $adapter->chatCompletion($messages);

            return;
        }

        self::assertInstanceOf(StreamingCapableInterface::class, $adapter);
        iterator_to_array($adapter->streamChatCompletion($messages), false);
    }

    /**
     * @param class-string<AbstractProvider> $class
     */
    private function adapter(string $class, int $maxRetries = 3, ?ProviderRetryCounter $retries = null): AbstractProvider
    {
        $factory = new HttpFactory();
        $adapter = new $class($factory, $factory, $this->recordingLogger(), $this->createVaultServiceMock(), $this->createSecureHttpClientFactoryMock(), $retries);
        $adapter->configure(['apiKeyIdentifier' => $this->randomApiKey(), 'defaultModel' => 'gpt-5.2', 'baseUrl' => 'https://ai.example.com/v1', 'maxRetries' => $maxRetries]);
        $adapter->setHttpClient(new class (fn (): ResponseInterface => $this->answers[$this->requests++] ?? self::fail('One request too many.')) implements ClientInterface {
            /**
             * @param Closure(): ResponseInterface $answer
             */
            public function __construct(private readonly Closure $answer) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                // OpenRouter reads its list of models first.
                return $request->getMethod() === 'GET' ? new Response(200, [], '{"data":[]}') : ($this->answer)();
            }
        });

        return $adapter;
    }

    private function recordingLogger(): AbstractLogger
    {
        return new class (function (string $line): void {
            $this->logged[] = $line;
        }) extends AbstractLogger {
            /**
             * @param Closure(string): void $write
             */
            public function __construct(private readonly Closure $write) {}

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                ($this->write)($message . ' ' . json_encode($context, JSON_THROW_ON_ERROR));
            }
        };
    }

    /**
     * @param array<string, string> $headers
     */
    private function refusal(array $headers): Response
    {
        return new Response(429, $headers, json_encode(['error' => ['message' => self::TEXT, 'code' => 'rate_limit_exceeded']], JSON_THROW_ON_ERROR));
    }

    private function anAnswer(): Response
    {
        return new Response(200, [], json_encode(['model' => 'gpt-5.2', 'choices' => [['message' => ['content' => 'Hello'], 'finish_reason' => 'stop']]], JSON_THROW_ON_ERROR));
    }
}

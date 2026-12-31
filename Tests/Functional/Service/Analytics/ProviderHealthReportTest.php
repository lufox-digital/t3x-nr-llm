<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Analytics;

use Netresearch\NrLlm\Domain\Model\Provider;
use Netresearch\NrLlm\Domain\Repository\ProviderRepository;
use Netresearch\NrLlm\Provider\CircuitBreaker\CircuitBreakerConfig;
use Netresearch\NrLlm\Provider\CircuitBreaker\CircuitBreakerStoreInterface;
use Netresearch\NrLlm\Provider\CircuitBreaker\CircuitKey;
use Netresearch\NrLlm\Provider\CircuitBreaker\CircuitState;
use Netresearch\NrLlm\Service\Analytics\ProviderHealthReport;
use Netresearch\NrLlm\Tests\Functional\AbstractFunctionalTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * The readout ADR-063 deferred, against real telemetry rows and the real
 * `nrllm_circuit` cache.
 */
#[CoversClass(ProviderHealthReport::class)]
#[CoversClass(CircuitBreakerConfig::class)]
final class ProviderHealthReportTest extends AbstractFunctionalTestCase
{
    private const TABLE = 'tx_nrllm_telemetry';

    #[Test]
    public function scoreCarriesItsSampleCountAndTheWindowItWasTakenOver(): void
    {
        $this->insertRow('openai', true, 100);
        $this->insertRow('openai', true, 300);
        $this->insertRow('openai', false, 200);

        $readout = $this->report()->readout();

        self::assertSame(900, $readout['windowSeconds']);
        $row = $this->rowFor($readout, 'openai');
        self::assertSame(3, $row['sampleCount']);
        self::assertEqualsWithDelta(2 / 3, $row['successRate'], 0.0001);
        self::assertEqualsWithDelta(200.0, $row['avgLatencyMs'], 0.0001);
        self::assertTrue($row['latencyMeasured']);
        self::assertNotNull($row['score']);
        self::assertEqualsWithDelta(0.7253, $row['score'], 0.0001);
    }

    #[Test]
    public function aProviderRescuedOnEveryRunReportsNoLatencyRatherThanZero(): void
    {
        // Present in the window, never self-served: the score (0.20) and the
        // success rate (0.00) are real statements about the primary's first
        // attempt, the latency is not a measurement at all.
        $this->insertRow('openai', true, 150, 1);
        $this->insertRow('openai', true, 250, 2);

        $row = $this->rowFor($this->report()->readout(), 'openai');

        self::assertSame(2, $row['sampleCount']);
        self::assertSame(0.0, $row['successRate']);
        self::assertNull($row['avgLatencyMs'], 'Never answered on its own is not "answered in 0 ms".');
        self::assertFalse($row['latencyMeasured'], 'The template branches on this, since Fluid cannot test for null.');
        self::assertNotNull($row['score']);
        self::assertEqualsWithDelta(0.2, $row['score'], 0.0001);
    }

    #[Test]
    public function theConfigurationsThatALimitStoppedAreNamedByItsKind(): void
    {
        $this->insertRow('openai', false, 100, configuration: 'team-a', reason: 'insufficient_quota');
        $this->insertRow('openai', true, 100, 1, 'team-b', 'insufficient_quota');
        $this->insertRow('openai', false, 100, configuration: 'team-c', reason: 'rate_limit_exceeded');
        $this->insertRow('claude', true, 100);

        $readout = $this->report()->readout();

        self::assertSame(['credit' => ['stopped' => true, 'configurations' => 'team-a, team-b'], 'rate' => ['stopped' => true, 'configurations' => 'team-c']], $this->rowFor($readout, 'openai')['limits']);
        self::assertSame(['credit' => ['stopped' => false, 'configurations' => ''], 'rate' => ['stopped' => false, 'configurations' => '']], $this->rowFor($readout, 'claude')['limits']);
    }

    /**
     * Used-up credit does not end by itself, too many requests do.
     */
    #[Test]
    public function usedUpCreditIsShownLongerThanTheWindowOfTheScores(): void
    {
        $this->insertProvider('OpenAI', 'https://ai.example.com/v1');
        $this->insertRow('custom', false, 100, configuration: 'team-a', reason: 'insufficient_quota', age: 604_790);
        $this->insertRow('custom', false, 100, configuration: 'team-b', reason: 'insufficient_quota', age: 604_801);
        $this->insertRow('custom', false, 100, configuration: 'team-c', reason: 'rate_limit_exceeded', age: 890);
        $this->insertRow('custom', false, 100, configuration: 'team-d', reason: 'rate_limit_exceeded', age: 901);

        self::assertSame(['credit' => ['stopped' => true, 'configurations' => 'team-a'], 'rate' => ['stopped' => true, 'configurations' => 'team-c']], $this->rowFor($this->report()->readout(), 'custom')['limits']);
    }

    /**
     * No active record and no call in the window of the scores: the week still
     * holds for the provider.
     */
    #[Test]
    public function aProviderThatOnlyTheCreditNamesHasARow(): void
    {
        $this->insertRow('openai', false, 100, configuration: 'team-a', reason: 'insufficient_quota', age: 86_400);
        $this->insertRow('', false, 100, configuration: '', reason: 'insufficient_quota', age: 86_400);

        $providers = $this->report()->readout()['providers'];

        self::assertSame(['openai'], array_column($providers, 'provider'));
        self::assertSame(['stopped' => true, 'configurations' => 'team-a'], $providers[0]['limits']['credit']);
        self::assertSame(0, $providers[0]['sampleCount']);
    }

    /**
     * The scores are kept for a minute, the limits are read each time.
     */
    #[Test]
    public function aProviderThatOnlyTheRateLimitNamesHasARow(): void
    {
        self::assertSame([], $this->report()->readout()['providers']);

        $this->insertRow('openai', false, 100, configuration: 'team-a', reason: 'rate_limit_exceeded');

        $providers = $this->report()->readout()['providers'];
        self::assertSame(['openai'], array_column($providers, 'provider'));
        self::assertSame(['stopped' => true, 'configurations' => 'team-a'], $providers[0]['limits']['rate']);
        self::assertSame(0, $providers[0]['sampleCount'], 'the scores do not know the call yet');
    }

    /**
     * Images, speech and translation call without a configuration.
     */
    #[Test]
    public function aLimitWithoutAConfigurationIsShownWithoutAName(): void
    {
        $this->insertRow('deepl', false, 100, configuration: '', reason: 'insufficient_quota');
        $this->insertRow('openai', false, 100, configuration: '', reason: 'rate_limit_exceeded');
        $this->insertRow('openai', false, 100, configuration: 'team-a', reason: 'rate_limit_exceeded');

        $readout = $this->report()->readout();

        self::assertSame(['stopped' => true, 'configurations' => ''], $this->rowFor($readout, 'deepl')['limits']['credit']);
        self::assertSame(['stopped' => true, 'configurations' => 'team-a'], $this->rowFor($readout, 'openai')['limits']['rate']);
    }

    #[Test]
    public function aProviderWithoutTelemetryHasNoScoreRatherThanAZero(): void
    {
        // ollama is configured and active; nothing called it.
        $this->importFixture('Providers.csv');
        $this->insertRow('openai', true, 100);

        $row = $this->rowFor($this->report()->readout(), 'ollama');

        self::assertSame(0, $row['sampleCount']);
        self::assertNull($row['score'], 'No samples means no score — not the neutral 0.5, not 0.0.');
        self::assertNull($row['successRate']);
        self::assertNull($row['avgLatencyMs']);
        self::assertFalse($row['latencyMeasured']);
    }

    #[Test]
    public function aConfiguredProviderThatWasNeverCalledStillGetsARow(): void
    {
        $this->importFixture('Providers.csv');

        $providers = array_column($this->report()->readout()['providers'], 'provider');

        self::assertContains('ollama', $providers);
        self::assertContains('openai', $providers);
    }

    #[Test]
    public function reorderSwitchIsReportedInBothPositions(): void
    {
        $this->storeNrLlmConfig(['health' => ['reorderFallback' => '0']]);
        self::assertFalse($this->report()->readout()['reorderFallback']);

        $this->storeNrLlmConfig(['health' => ['reorderFallback' => '1']]);
        self::assertTrue($this->report()->readout()['reorderFallback']);
    }

    #[Test]
    public function circuitStateIsReadBackPerProvider(): void
    {
        $this->insertRow('openai', false, 100);
        $this->store()->save('openai', new CircuitState(5, time()), 300);
        $this->store()->save('groq', CircuitState::closed(), 300);

        $readout = $this->report()->readout();

        self::assertSame('open', $this->rowFor($readout, 'openai')['circuits'][0]['status']);
        self::assertSame(5, $this->rowFor($readout, 'openai')['circuits'][0]['consecutiveFailures']);
        // groq has neither telemetry nor a provider record, so it is not a row
        // at all — an all-closed circuit is not a reason to list a provider.
        self::assertSame([], array_filter(
            $readout['providers'],
            static fn (array $row): bool => $row['provider'] === 'groq',
        ));
    }

    #[Test]
    public function eachEndpointOfAnAdapterTypeReportsItsOwnCircuit(): void
    {
        $down = $this->insertProvider('Gateway down', 'https://down.example/v1');
        $this->insertProvider('Gateway healthy', 'https://healthy.example/v1');
        $this->insertProvider('Second key', 'https://healthy.example/v1');
        $record = $this->getService(ProviderRepository::class)->findByUid($down);
        self::assertInstanceOf(Provider::class, $record);
        $this->store()->save(CircuitKey::of($record), new CircuitState(5, time()), 300);

        self::assertEqualsCanonicalizing(
            [
                ['records' => 'Gateway down', 'status' => 'open', 'consecutiveFailures' => 5],
                ['records' => 'Gateway healthy, Second key', 'status' => 'closed', 'consecutiveFailures' => 0],
            ],
            $this->rowFor($this->report()->readout(), 'custom')['circuits'],
        );
    }

    #[Test]
    public function anInactiveRecordIsListedOnlyWhileItsCircuitHoldsFailures(): void
    {
        $this->insertProvider('Gateway', 'https://gateway.example/v1');
        $this->insertProvider('Switched off', 'https://off.example/v1', false);
        $down   = $this->insertProvider('Switched off, still called', 'https://down.example/v1', false);
        $record = $this->getService(ProviderRepository::class)->findByUid($down);
        self::assertInstanceOf(Provider::class, $record);
        $this->store()->save(CircuitKey::of($record), new CircuitState(5, time()), 300);

        self::assertEqualsCanonicalizing(
            [
                ['records' => 'Gateway', 'status' => 'closed', 'consecutiveFailures' => 0],
                ['records' => 'Switched off, still called', 'status' => 'open', 'consecutiveFailures' => 5],
            ],
            $this->rowFor($this->report()->readout(), 'custom')['circuits'],
        );
    }

    #[Test]
    public function aSingleCircuitNamesNoRecord(): void
    {
        $this->insertProvider('Gateway', 'https://gateway.example/v1');

        self::assertSame(
            [['records' => '', 'status' => 'closed', 'consecutiveFailures' => 0]],
            $this->rowFor($this->report()->readout(), 'custom')['circuits'],
        );
    }

    #[Test]
    public function anAdHocCircuitIsNotAProviderRowAndDoesNotColourTheProvidersOwn(): void
    {
        // A direct call with a pinned provider records no provider in telemetry
        // and keys its circuit on the transient identifier, one per operation.
        // Neither the telemetry window nor the provider records can produce that
        // key, and the store cannot be enumerated — so the open ad-hoc circuit
        // is absent here while the openai row reports its OWN (closed) circuit.
        // Documented as a limitation on providerKeys() and in Analytics.rst;
        // closing it means giving the transient configuration a provider
        // identity upstream, which this readout cannot do.
        $this->importFixture('Providers.csv');
        $this->store()->save('ad-hoc:chat:openai', new CircuitState(9, time()), 300);

        $readout = $this->report()->readout();

        self::assertSame([], array_filter(
            $readout['providers'],
            static fn (array $row): bool => $row['provider'] === 'ad-hoc:chat:openai',
        ));
        self::assertSame('closed', $this->rowFor($readout, 'openai')['circuits'][0]['status']);
        self::assertSame(0, $this->rowFor($readout, 'openai')['circuits'][0]['consecutiveFailures']);
    }

    #[Test]
    public function anElapsedCooldownReadsAsHalfOpen(): void
    {
        $this->insertRow('openai', false, 100);
        $this->store()->save('openai', new CircuitState(5, time() - 100), 300);

        // Default cooldown is 30s, so 100s ago is past it: a probe is due.
        self::assertSame('half_open', $this->rowFor($this->report()->readout(), 'openai')['circuits'][0]['status']);
    }

    #[Test]
    public function theConfiguredCooldownDecidesTheStatusNotADefaultOfItsOwn(): void
    {
        // The same state as above, but the operator widened the cooldown. A
        // reader with its own default would call this half-open while the
        // middleware still fails fast on it.
        $this->storeNrLlmConfig(['circuitBreaker' => ['cooldownSeconds' => '600']]);
        $this->insertRow('openai', false, 100);
        $this->store()->save('openai', new CircuitState(5, time() - 100), 900);

        self::assertSame('open', $this->rowFor($this->report()->readout(), 'openai')['circuits'][0]['status']);
    }

    #[Test]
    public function aDisabledCircuitBreakerIsReported(): void
    {
        $this->storeNrLlmConfig(['circuitBreaker' => ['enabled' => '0']]);

        self::assertFalse($this->report()->readout()['circuitBreakerEnabled']);
    }

    /**
     * Write the raw stored nr_llm extension configuration, narrowing the untyped
     * $GLOBALS shape step by step so the writes stay PHPStan-clean.
     *
     * @param array<string, mixed> $nrLlm
     */
    private function storeNrLlmConfig(array $nrLlm): void
    {
        $confVars = $GLOBALS['TYPO3_CONF_VARS'] ?? [];
        if (!is_array($confVars)) {
            $confVars = [];
        }

        $extensions = $confVars['EXTENSIONS'] ?? [];
        if (!is_array($extensions)) {
            $extensions = [];
        }

        $extensions['nr_llm']       = $nrLlm;
        $confVars['EXTENSIONS']     = $extensions;
        $GLOBALS['TYPO3_CONF_VARS'] = $confVars;
    }

    private function report(): ProviderHealthReport
    {
        return $this->getService(ProviderHealthReport::class);
    }

    private function store(): CircuitBreakerStoreInterface
    {
        $store = $this->get(CircuitBreakerStoreInterface::class);
        self::assertInstanceOf(CircuitBreakerStoreInterface::class, $store);

        return $store;
    }

    /**
     * @param array{
     *     windowSeconds: int,
     *     reorderFallback: bool,
     *     circuitBreakerEnabled: bool,
     *     providers: list<array{
     *         provider: string,
     *         sampleCount: int,
     *         score: float|null,
     *         successRate: float|null,
     *         avgLatencyMs: float|null,
     *         latencyMeasured: bool,
     *         limits: array{credit: array{stopped: bool, configurations: string}, rate: array{stopped: bool, configurations: string}},
     *         circuits: list<array{records: string, status: string, consecutiveFailures: int}>
     *     }>
     * } $readout
     *
     * @return array{
     *     provider: string,
     *     sampleCount: int,
     *     score: float|null,
     *     successRate: float|null,
     *     avgLatencyMs: float|null,
     *     latencyMeasured: bool,
     *     limits: array{credit: array{stopped: bool, configurations: string}, rate: array{stopped: bool, configurations: string}},
     *     circuits: list<array{records: string, status: string, consecutiveFailures: int}>
     * }
     */
    private function rowFor(array $readout, string $provider): array
    {
        foreach ($readout['providers'] as $row) {
            if ($row['provider'] === $provider) {
                return $row;
            }
        }

        self::fail(sprintf('No readout row for provider "%s".', $provider));
    }

    private function insertProvider(string $name, string $endpoint, bool $active = true): int
    {
        $connection = $this->getService(ConnectionPool::class)->getConnectionForTable('tx_nrllm_provider');
        $connection->insert('tx_nrllm_provider', [
            'pid'          => 0,
            'identifier'   => strtolower(str_replace(' ', '-', $name)),
            'name'         => $name,
            'adapter_type' => 'custom',
            'endpoint_url' => $endpoint,
            'is_active'    => $active ? 1 : 0,
        ]);

        return (int) $connection->lastInsertId();
    }

    private function insertRow(string $provider, bool $success, int $latencyMs, int $fallbackAttempts = 0, string $configuration = 'primary', string $reason = '', int $age = 0): void
    {
        $this->getService(ConnectionPool::class)
            ->getConnectionForTable(self::TABLE)
            ->insert(self::TABLE, [
                'pid'                      => 0,
                'correlation_id'           => 'corr-' . uniqid('', true),
                'operation'                => 'chat',
                'provider'                 => $provider,
                'model'                    => '',
                'configuration_identifier' => $configuration,
                'be_user'                  => 0,
                'success'                  => $success ? 1 : 0,
                'error_class'              => '',
                'error_reason'             => $reason,
                'latency_ms'               => $latencyMs,
                'cache_hit'                => 0,
                'fallback_attempts'        => $fallbackAttempts,
                'crdate'                   => time() - $age,
            ]);
    }
}

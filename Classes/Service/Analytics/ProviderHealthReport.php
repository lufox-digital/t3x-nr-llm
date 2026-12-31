<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Analytics;

use Netresearch\NrLlm\Domain\Repository\ProviderRepository;
use Netresearch\NrLlm\Provider\CircuitBreaker\CircuitBreakerConfig;
use Netresearch\NrLlm\Provider\CircuitBreaker\CircuitBreakerStoreInterface;
use Netresearch\NrLlm\Provider\CircuitBreaker\CircuitKey;
use Netresearch\NrLlm\Provider\Exception\ProviderCreditExhaustedException;
use Netresearch\NrLlm\Provider\Exception\ProviderRateLimitException;
use Netresearch\NrLlm\Service\Health\ProviderHealthScore;
use Netresearch\NrLlm\Service\Health\ProviderHealthServiceInterface;
use Netresearch\NrLlm\Service\Health\ProviderLimitRepository;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

/**
 * The resilience state of every provider, as one readable answer (ADR-063).
 *
 * ADR-063 built two mechanisms and no way to look at them: health scores over
 * the telemetry window ({@see ProviderHealthServiceInterface}) and
 * circuit state per endpoint (ADR-336) in the `nrllm_circuit` cache
 * ({@see CircuitBreakerStoreInterface}). This joins them for the analytics
 * module — the numbers stay where they are computed, only the reading is here.
 *
 * Three things it is careful about, because each is a way to misread the page:
 *
 *  - **A score without its sample size and window says nothing.** A 0.9 over
 *    two calls and a 0.9 over two thousand are different facts, so the window
 *    is asked of the health service rather than restated here, and every row
 *    carries its sample count.
 *  - **No telemetry is not a score of zero.** A provider absent from the
 *    window gets `sampleCount = 0` and NULL score/success/latency, never the
 *    neutral 0.5 the advisor hands its own callers or a 0.0 that would read as
 *    "broken". The absence is structural, not a flag a template may forget.
 *    The rule repeats one level down: a provider that WAS called but whose every
 *    run a fallback rescued has a real score and success rate — its first
 *    attempt lost — and NO latency, because not one run measured its own. That
 *    row carries `avgLatencyMs = null` and `latencyMeasured = false`.
 *  - **A switch that is off makes the scores decorative.** Both gates
 *    (`health.reorderFallback`, `circuitBreaker.enabled`) travel with the
 *    numbers so the view can say when they change nothing.
 */
final readonly class ProviderHealthReport
{
    /**
     * Used-up credit does not come back by itself (ADR-339), so it is shown for
     * longer than the window of the scores. A week covers a weekend and a
     * holiday without a call.
     */
    private const CREDIT_WINDOW_SECONDS = 604800;

    public function __construct(
        private ProviderHealthServiceInterface $health,
        private CircuitBreakerStoreInterface $circuitStore,
        private ProviderRepository $providerRepository,
        private ExtensionConfiguration $extensionConfiguration,
        private ProviderLimitRepository $limits,
    ) {}

    /**
     * @return array{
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
     * }
     */
    public function readout(): array
    {
        $scores  = $this->health->all();
        $circuit = CircuitBreakerConfig::fromExtensionConfiguration($this->extensionConfiguration);
        $records = $this->recordNamesByCircuit();
        $credit  = $this->limits->stoppedBy(ProviderCreditExhaustedException::REASON, time() - self::CREDIT_WINDOW_SECONDS);
        $rate    = $this->limits->stoppedBy(ProviderRateLimitException::REASON, time() - $this->health->windowSeconds());

        $rows = [];
        foreach ($this->providerKeys($scores, $records, $credit + $rate) as $provider) {
            $score = $scores[$provider] ?? null;

            $rows[] = [
                'provider'     => $provider,
                'sampleCount'  => $score->sampleCount ?? 0,
                'score'        => $score?->score,
                'successRate'  => $score?->successRate,
                'avgLatencyMs' => $score?->avgLatencyMs,
                // Fluid cannot tell null from 0.0 in a condition (an unquoted
                // NULL parses as the string "NULL"), so the template gets the
                // same discriminator it already uses for the score column: a
                // flag, never the value itself. Read by the latency cell in
                // Resources/Private/Templates/Backend/Analytics/Index.html.
                'latencyMeasured' => $score?->avgLatencyMs !== null,
                'limits'          => [
                    'credit' => self::limit($credit[$provider] ?? []),
                    'rate'   => self::limit($rate[$provider] ?? []),
                ],
                'circuits' => $this->circuits($records[$provider] ?? [$provider => []], $circuit->cooldownSeconds),
            ];
        }

        return [
            'windowSeconds'         => $this->health->windowSeconds(),
            'reorderFallback'       => $this->health->reorderEnabled(),
            'circuitBreakerEnabled' => $circuit->enabled,
            'providers'             => $rows,
        ];
    }

    /**
     * Whether the provider refused the last call of a configuration, and which.
     * Images, speech and translation call without one and have no name here.
     *
     * @param list<string> $configurations
     *
     * @return array{stopped: bool, configurations: string}
     */
    private static function limit(array $configurations): array
    {
        return [
            'stopped'        => $configurations !== [],
            'configurations' => implode(', ', array_filter($configurations, static fn (string $name): bool => $name !== '')),
        ];
    }

    /**
     * The state of each circuit of one adapter type. The record names are left
     * out when there is only one: the row then says all there is to say.
     *
     * @param array<string, list<string>> $recordNames record names by circuit key
     *
     * @return list<array{records: string, status: string, consecutiveFailures: int}>
     */
    private function circuits(array $recordNames, int $cooldownSeconds): array
    {
        $now      = time();
        $circuits = [];
        foreach ($recordNames as $key => $names) {
            $state      = $this->circuitStore->load($key);
            $circuits[] = [
                'records'             => count($recordNames) > 1 ? implode(', ', $names) : '',
                'status'              => $state->status($now, $cooldownSeconds)->value,
                'consecutiveFailures' => $state->consecutiveFailures,
            ];
        }

        return $circuits;
    }

    /**
     * The names of the provider records, by adapter type and circuit. An
     * inactive record is in only while its circuit holds failures: a
     * configuration can still call it.
     *
     * @return array<string, array<string, list<string>>>
     */
    private function recordNamesByCircuit(): array
    {
        $records = [];
        foreach ($this->providerRepository->findAll() as $provider) {
            $adapterType = $provider->getAdapterType();
            $key         = CircuitKey::of($provider);
            if ($adapterType !== '' && ($provider->isActive() || !$this->circuitStore->load($key)->isPristine())) {
                $records[$adapterType][$key][] = $provider->getName();
            }
        }

        return $records;
    }

    /**
     * Every provider worth a row, sorted, without duplicates.
     *
     * The union of three sets, because none alone is the answer: the
     * configured active providers (so one that has not been called shows up as
     * "no data" instead of vanishing) and the providers the telemetry window
     * saw (so a specialized service's provider — image, speech, translation,
     * which call through {@see \Netresearch\NrLlm\Provider\Middleware\ProviderCallContext::forService()}
     * with an explicit provider string — is not hidden just because no provider
     * record carries that adapter type). Health is keyed by ADAPTER TYPE, not by
     * provider record, so two records on the same adapter share one row. A
     * circuit belongs to an endpoint (ADR-336), so that row can list several.
     * The third set are the providers that a limit stopped: used-up credit is
     * shown for longer than the window of the scores, and the scores are cached.
     *
     * NOT covered: ad-hoc calls with a pinned provider
     * ({@see \Netresearch\NrLlm\Service\LlmServiceManager::chat()} and siblings
     * with a `provider` option). Their transient configuration carries no model,
     * so `telemetryProvider()` is empty: telemetry stores an empty provider —
     * which {@see \Netresearch\NrLlm\Service\Health\ProviderHealthRepositoryInterface::scoresSince()}
     * excludes — and {@see \Netresearch\NrLlm\Provider\Middleware\CircuitBreakerMiddleware}
     * keys their circuit on the identifier instead (`ad-hoc:chat:openai`), one
     * per operation. No set can produce that key, and the store offers no
     * way to enumerate keys, so an ad-hoc circuit is not in this table — while
     * an `openai` row, if a provider record exists, reports the SEPARATE circuit
     * keyed `openai`. Closing this means giving the transient configuration its
     * pinned provider identity upstream (telemetry and circuit key would follow);
     * it cannot be papered over here, and guessing `ad-hoc:<operation>:<provider>`
     * per operation would merge several circuits into one badge that states less
     * than it seems to.
     *
     * @param array<string, ProviderHealthScore>         $scores
     * @param array<string, array<string, list<string>>> $records
     * @param array<string, list<string>>                $limits
     *
     * @return list<string>
     */
    private function providerKeys(array $scores, array $records, array $limits): array
    {
        $keys = array_keys($scores + $records + $limits);
        sort($keys);

        return $keys;
    }
}

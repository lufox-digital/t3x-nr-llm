<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Health;

use Netresearch\NrLlm\Service\Health\ProviderLimitRepository;
use Netresearch\NrLlm\Tests\Functional\AbstractFunctionalTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;

#[CoversClass(ProviderLimitRepository::class)]
final class ProviderLimitRepositoryTest extends AbstractFunctionalTestCase
{
    private const SINCE = 1_700_000_000;

    #[Test]
    public function theLastCallOfEachConfigurationDecides(): void
    {
        // Two accounts of one provider: the answer to one does not hide the other.
        $this->insertRow('openai', 'team-a', 'insufficient_quota');
        $this->insertRow('openai', 'team-b', 'insufficient_quota');
        $this->insertRow('openai', 'team-c', 'rate_limit_exceeded');
        $this->insertRow('openai', 'topped-up', 'insufficient_quota');
        $this->insertRow('openai', 'topped-up', '');
        $this->insertRow('claude', 'team-a', 'rate_limit_exceeded');
        $this->insertRow('claude', 'team-a', 'insufficient_quota');
        $this->insertRow('ollama', 'local', '');

        self::assertSame(['claude' => ['team-a'], 'openai' => ['team-a', 'team-b']], $this->stoppedBy('insufficient_quota'));
        self::assertSame(['openai' => ['team-c']], $this->stoppedBy('rate_limit_exceeded'));
    }

    #[Test]
    public function anAnswerFromTheCacheDoesNotEndALimit(): void
    {
        $this->insertRow('openai', 'team-a', 'insufficient_quota');
        $this->insertRow('openai', 'team-a', '', cacheHit: 1);

        self::assertSame(['openai' => ['team-a']], $this->stoppedBy('insufficient_quota'));
    }

    /**
     * Such a call says nothing about the credit of the configuration.
     */
    #[Test]
    #[DataProvider('callsWithoutAnOwnAnswer')]
    public function onlyAnAnswerOfTheConfigurationItselfEndsALimit(int $success, string $served): void
    {
        $this->insertRow('openai', 'team-a', 'insufficient_quota');
        $this->insertRow('openai', 'team-b', 'rate_limit_exceeded');
        $this->insertRow('openai', 'team-a', '', success: $success, served: $served);
        $this->insertRow('openai', 'team-b', '', success: $success, served: $served);

        self::assertSame(['openai' => ['team-a']], $this->stoppedBy('insufficient_quota'));
        self::assertSame(['openai' => ['team-b']], $this->stoppedBy('rate_limit_exceeded'));

        $this->insertRow('openai', 'team-a', '');
        self::assertSame([], $this->stoppedBy('insufficient_quota'));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function callsWithoutAnOwnAnswer(): iterable
    {
        yield 'a budget refusal, an open circuit or a timeout' => [0, 'team-a'];
        yield 'an open circuit, and a fallback answered' => [1, 'fallback'];
    }

    /**
     * Images, speech and translation call without a configuration.
     */
    #[Test]
    public function aLimitWithoutAConfigurationEndsWithAnAnswerToo(): void
    {
        $this->insertRow('deepl', '', 'insufficient_quota');
        self::assertSame(['deepl' => ['']], $this->stoppedBy('insufficient_quota'));

        $this->insertRow('deepl', '', '');
        self::assertSame([], $this->stoppedBy('insufficient_quota'));
    }

    #[Test]
    public function aCallBeforeTheWindowSaysNothing(): void
    {
        $this->insertRow('openai', 'team-a', 'insufficient_quota', time: self::SINCE - 1);
        self::assertSame([], $this->stoppedBy('insufficient_quota'));

        $this->insertRow('openai', 'team-a', 'insufficient_quota', time: self::SINCE);
        self::assertSame(['openai' => ['team-a']], $this->stoppedBy('insufficient_quota'));
    }

    /**
     * A call without a provider record has no row to be shown in.
     */
    #[Test]
    public function aCallWithoutAProviderIsLeftOut(): void
    {
        $this->insertRow('', '', 'insufficient_quota');

        self::assertSame([], $this->stoppedBy('insufficient_quota'));
    }

    /**
     * @return array<string, list<string>>
     */
    private function stoppedBy(string $reason): array
    {
        $configurations = $this->getService(ProviderLimitRepository::class)->stoppedBy($reason, self::SINCE);
        ksort($configurations);

        return $configurations;
    }

    private function insertRow(string $provider, string $configuration, string $reason, int $cacheHit = 0, int $time = self::SINCE, ?int $success = null, ?string $served = null): void
    {
        $this->getService(ConnectionPool::class)->getConnectionForTable('tx_nrllm_telemetry')->insert('tx_nrllm_telemetry', [
            'pid'                             => 0,
            'correlation_id'                  => 'corr-' . uniqid('', true),
            'operation'                       => 'chat',
            'provider'                        => $provider,
            'configuration_identifier'        => $configuration,
            'served_configuration_identifier' => $served ?? $configuration,
            'success'                         => $success ?? ($reason === '' ? 1 : 0),
            'error_reason'                    => $reason,
            'cache_hit'                       => $cacheHit,
            'crdate'                          => $time,
        ]);
    }
}

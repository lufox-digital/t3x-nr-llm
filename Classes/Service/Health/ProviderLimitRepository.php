<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Health;

use Netresearch\NrLlm\Utility\SafeCastTrait;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Which configurations a provider refuses because of a limit (ADR-339), read from
 * the telemetry.
 *
 * By configuration and not by provider: two accounts of one provider are two
 * configurations, and an answer to one says nothing about the credit of the
 * other.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class ProviderLimitRepository
{
    use SafeCastTrait;

    private const TABLE = 'tx_nrllm_telemetry';

    public function __construct(
        private ConnectionPool $connectionPool,
    ) {}

    /**
     * The configurations by provider that stopped for the given reason since the
     * given time. A later call ends that only when the configuration answered it
     * itself or stopped for the other reason. A budget refusal, an open circuit or
     * a timeout says nothing about the account.
     *
     * A result that {@see \Netresearch\NrLlm\Provider\Middleware\IdempotencyMiddleware}
     * returns again counts as an answer, because its row looks like one.
     *
     * @return array<string, list<string>>
     */
    public function stoppedBy(string $reason, int $since): array
    {
        $last = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $last->selectLiteral('MAX(uid)')
            ->from(self::TABLE)
            ->where(
                $last->expr()->gte('crdate', $last->createNamedParameter($since, Connection::PARAM_INT)),
                $last->expr()->eq('cache_hit', $last->createNamedParameter(0, Connection::PARAM_INT)),
                // A pinned provider without a record is stored without a name.
                $last->expr()->neq('provider', $last->createNamedParameter('')),
                $last->expr()->or(
                    $last->expr()->neq('error_reason', $last->createNamedParameter('')),
                    $last->expr()->and(
                        $last->expr()->eq('success', $last->createNamedParameter(1, Connection::PARAM_INT)),
                        $last->expr()->eq('served_configuration_identifier', $last->quoteIdentifier('configuration_identifier')),
                    ),
                ),
            )
            ->groupBy('provider', 'configuration_identifier');
        $uids = array_map(self::toInt(...), $last->executeQuery()->fetchFirstColumn());
        if ($uids === []) {
            return [];
        }

        $query = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $rows  = $query->select('provider', 'configuration_identifier')
            ->from(self::TABLE)
            ->where(
                $query->expr()->in('uid', $query->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)),
                $query->expr()->eq('error_reason', $query->createNamedParameter($reason)),
            )
            ->orderBy('configuration_identifier')
            ->executeQuery()
            ->fetchAllAssociative();

        $configurations = [];
        foreach ($rows as $row) {
            $configurations[self::toStr($row['provider'])][] = self::toStr($row['configuration_identifier']);
        }

        return $configurations;
    }
}

<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Proposal;

use Closure;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Netresearch\NrLlm\Domain\ValueObject\StoredProposal;
use Netresearch\NrLlm\Service\KeyedDigest;
use Netresearch\NrLlm\Utility\SafeCastTrait;
use Psr\Log\LoggerInterface;
use Throwable;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Reads the rows of a stored proposal (ADR-327): the versions a workspace
 * holds, their live rows and the digests that show an edit of either.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class ProposalRows
{
    use SafeCastTrait;

    private const DIGEST = 'nr_llm.proposal';

    /** Columns that change without an edit, or that publishing keeps. */
    private const NOT_COMPARED = ['tstamp', 'SYS_LASTCHANGED', 'sorting', 't3ver_stage'];

    public function __construct(
        private ConnectionPool $connectionPool,
        private CacheManager $caches,
        private LoggerInterface $logger,
    ) {}

    /**
     * Every row of a versioned table in the workspace, by `table:uid`: the
     * table, its uid, the uid of its live row and its state.
     *
     * @param (Closure(string, int, int): bool)|null $filter table, live uid, page
     *
     * @return array<string, array{string, int, int, int}>
     */
    public function versionsIn(int $workspace, ?Closure $filter = null): array
    {
        $versions = [];
        foreach (array_keys($this->tca()) as $table) {
            if (!$this->isVersioned($table)) {
                continue;
            }

            $query = $this->connectionPool->getQueryBuilderForTable($table);
            $query->getRestrictions()->removeAll();
            $query->select('uid', 'pid', 't3ver_oid', 't3ver_state')->from($table)->where(
                $query->expr()->eq('t3ver_wsid', $query->createNamedParameter($workspace, Connection::PARAM_INT)),
            )->orderBy('uid');
            foreach ($query->executeQuery()->fetchAllAssociative() as $row) {
                $uid  = self::toInt($row['uid']);
                $live = self::toInt($row['t3ver_oid']);
                if (!$filter instanceof Closure || $filter($table, $live ?: $uid, self::toInt($row['pid'])) === true) {
                    $versions[$table . ':' . $uid] = [$table, $uid, $live, self::toInt($row['t3ver_state'])];
                }
            }
        }

        return $versions;
    }

    /**
     * What the workspace holds of the page, its translations and the records
     * on it.
     *
     * @return list<array{string, int, int}>
     */
    public function versionsOnPage(int $workspace, int $page): array
    {
        $isPage = fn (int $uid): bool => $uid === $page || self::toInt($this->rows('pages', [$uid])[$uid]['l10n_parent'] ?? 0) === $page;

        return array_map(
            static fn (array $version): array => [$version[0], $version[1], $version[2]],
            array_values($this->versionsIn($workspace, static fn (string $table, int $uid, int $pid): bool => $table === 'pages' ? $isPage($uid) : $pid === $page)),
        );
    }

    /**
     * @return list<array{string, int, int, string}>
     */
    public function stillThere(StoredProposal $proposal): array
    {
        return array_values(array_filter($proposal->versions, function (array $version) use ($proposal): bool {
            $row = $this->rows($version[0], [$version[1]])[$version[1]] ?? [];

            return self::toInt($row['t3ver_wsid'] ?? 0) === $proposal->workspace && self::toInt($row['t3ver_oid'] ?? 0) === $version[2];
        }));
    }

    /**
     * The columns of the tables of these versions that a digest covers. A note
     * keeps them, because an update can add a column to a table while a
     * proposal waits.
     *
     * @param list<array{0: string, 1: int, 2: int, 3?: string}> $versions
     * @param list<array<string, mixed>>                         $rows     of the versions
     *
     * @return array<string, list<string>>
     */
    public function columnsOf(array $versions, array $rows): array
    {
        $columns = [];
        foreach ($versions as $position => [$table]) {
            $columns[$table] = array_values(array_diff(array_keys($rows[$position]), self::NOT_COMPARED));
        }

        return $columns;
    }

    /**
     * The keyed digest of a row, so any edit of these columns shows. A column
     * that is gone counts as one that differs.
     *
     * @param array<string, mixed>        $row
     * @param array<string, list<string>> $columns by table
     */
    public function digestOf(string $table, array $row, array $columns): ?string
    {
        return KeyedDigest::of(self::DIGEST, [$table, array_intersect_key($row, array_flip($columns[$table] ?? []))]);
    }

    /**
     * One digest of the live rows under these versions; null without an
     * encryption key, because nothing could be compared then.
     *
     * @param list<array{0: string, 1: int, 2: int, 3?: string}> $versions
     * @param list<array<string, mixed>>                         $live
     * @param array<string, list<string>>                        $columns
     */
    public function liveDigest(array $versions, array $live, array $columns): ?string
    {
        return KeyedDigest::of(self::DIGEST, array_map(fn (array $version, array $row): ?string => $this->digestOf($version[0], $row, $columns), $versions, $live));
    }

    /**
     * Equal for as long as the encryption key is the same; '' without one.
     */
    public function key(): string
    {
        return KeyedDigest::of(self::DIGEST, 'the encryption key') ?? '';
    }

    /**
     * Whether a digest that differs means an edit: the encryption key is the
     * one of the note, and no column it covers is gone.
     *
     * @param list<array{0: string, 1: int, 2: int, 3?: string}> $versions
     * @param list<array<string, mixed>>                         $rows     of the versions, empty for one that is gone
     */
    public function isComparable(StoredProposal $proposal, array $versions, array $rows): bool
    {
        foreach ($versions as $position => [$table]) {
            if ($rows[$position] !== [] && (!isset($proposal->columns[$table]) || array_diff($proposal->columns[$table], array_keys($rows[$position])) !== [])) {
                return false;
            }
        }

        return hash_equals($proposal->key, $this->key());
    }

    /**
     * Whether a person changed a version since it was stored. In a column that
     * an update added since, a value counts that is neither empty nor the one
     * of the live row, so the default of a new column is no edit.
     *
     * @param array{0: string, 1: int, 2: int, 3?: string} $version
     * @param array<string, mixed>                         $row
     * @param array<string, mixed>                         $live
     */
    public function wasEdited(StoredProposal $proposal, array $version, array $row, array $live): bool
    {
        $added = array_filter($this->added($proposal, $version[0], $row), static fn (string $value): bool => !in_array($value, ['', '0'], true));

        return $this->digestOf($version[0], $row, $proposal->columns) !== ($version[3] ?? '')
            || array_diff_assoc($added, $this->added($proposal, $version[0], $live)) !== [];
    }

    /**
     * What the columns hold that an update added since the note was written.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, string>
     */
    public function added(StoredProposal $proposal, string $table, array $row): array
    {
        return array_map(self::toStr(...), array_diff_key($row, array_flip([...$proposal->columns[$table] ?? [], ...self::NOT_COMPARED])));
    }

    /**
     * The rows of the versions (position 1), or of the live rows under them
     * (position 2), in their order.
     *
     * @param list<array{0: string, 1: int, 2: int, 3?: string}> $versions
     *
     * @return list<array<string, mixed>>
     */
    public function under(array $versions, int $position, bool $lock = false): array
    {
        return array_map(function (array $version) use ($position, $lock): array {
            $uid = $position === 1 ? $version[1] : $version[2];

            return $this->rows($version[0], [$uid], $lock)[$uid] ?? [];
        }, $versions);
    }

    /**
     * @param list<int> $uids
     * @param bool      $lock nobody else changes the rows before the transaction ends. SQLite has no row locks and needs none: only one connection writes at a time
     *
     * @return array<int, array<string, mixed>>
     */
    public function rows(string $table, array $uids, bool $lock = false): array
    {
        $connection = $this->connectionPool->getConnectionForTable($table);
        $query      = $this->connectionPool->getQueryBuilderForTable($table);
        $query->getRestrictions()->removeAll();
        $query->select('*')->from($table)->where($query->expr()->in('uid', $query->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)));

        $rows    = [];
        $locking = $lock && !$connection->getDatabasePlatform() instanceof SQLitePlatform ? ' FOR UPDATE' : '';
        foreach ($connection->executeQuery($query->getSQL() . $locking, $query->getParameters(), $query->getParameterTypes())->fetchAllAssociative() as $row) {
            $rows[self::toInt($row['uid'] ?? 0)] = $row;
        }

        return $rows;
    }

    /**
     * The entries tagged with a page of the proposal: core's own flush leaves
     * the workspace's root line of the pages below it.
     *
     * @param list<Closure(): void> $deferred
     */
    public function flush(StoredProposal $proposal, array $deferred = []): void
    {
        $tags = $proposal->table === 'pages'
            ? array_map(static fn (int $uid): string => 'pageId_' . $uid, [$proposal->uid, ...array_column($proposal->versions, 1)])
            : [];
        try {
            foreach ($deferred as $flush) {
                $flush();
            }

            if ($tags !== []) {
                $this->caches->flushCachesInGroupByTags('pages', $tags);
            }
        } catch (Throwable $failure) {
            $this->logger->warning('A cache flush after a proposal failed.', ['exceptionClass' => $failure::class]);
        }
    }

    public function isVersioned(string $table): bool
    {
        $definition = $this->tca()[$table] ?? null;
        $control    = is_array($definition) ? ($definition['ctrl'] ?? null) : null;

        return is_array($control) && (bool) ($control['versioningWS'] ?? false);
    }

    public function translationPointer(string $table): string
    {
        $definition = $this->tca()[$table] ?? null;
        $control    = is_array($definition) ? ($definition['ctrl'] ?? null) : null;

        return is_array($control) ? self::toStr($control['transOrigPointerField'] ?? '') : '';
    }

    /**
     * @return array<string, mixed>
     */
    public function tca(): array
    {
        $tca = $GLOBALS['TCA'] ?? null;

        return is_array($tca) ? array_filter($tca, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }
}

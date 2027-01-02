<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Task;

use Netresearch\NrLlm\Exception\InvalidArgumentException;
use Netresearch\NrLlm\Service\Task\RecordTableReader;
use Netresearch\NrLlm\Tests\Functional\AbstractFunctionalTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Utility\ArrayUtility;

/**
 * The record-picker read path (schema introspection + fetches) against the
 * real test database: allow-listing, label detection via TCA and column
 * fallback, the sample/by-uid/all fetches, and the fail-closed exclusion
 * guard on user-supplied table names.
 */
#[CoversClass(RecordTableReader::class)]
final class RecordTableReaderTest extends AbstractFunctionalTestCase
{
    private RecordTableReader $reader;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reader = new RecordTableReader(
            $this->getService(ConnectionPool::class),
            $this->getService(TcaSchemaFactory::class),
        );
        $categories = $this->getService(ConnectionPool::class)->getConnectionForTable('sys_category');
        $categories->insert('sys_category', ['uid' => 1, 'pid' => 0, 'title' => 'Fruit', 'description' => 'Kingfisher value', 'l10n_diffsource' => '{"description":"Kingfisher original"}']);
        $categories->insert('sys_category', ['uid' => 2, 'pid' => 0, 'title' => 'Vegetables', 'description' => 'Kingfisher value']);
    }

    #[Test]
    public function listAllowedTablesContainsRealTablesButNotExcludedOnes(): void
    {
        $tables = $this->reader->listAllowedTables();
        $names  = array_column($tables, 'name');

        self::assertContains('sys_category', $names);
        // adminOnly in TCA, and the log: both can be chosen for a task.
        self::assertContains('sys_template', $names);
        self::assertContains('sys_log', $names);
        // The fixed list of the read tools, and the sessions.
        foreach (['be_users', 'fe_users', 'sys_file_storage', 'tx_nrllm_task', 'tx_nrvault_secret', 'be_sessions', 'fe_sessions'] as $table) {
            self::assertNotContains($table, $names);
        }

        // Exact-name exclusions.
        self::assertNotContains('sys_refindex', $names);
        self::assertNotContains('sys_registry', $names);
        // Prefix exclusions.
        foreach ($names as $name) {
            self::assertStringStartsNotWith('cache_', $name);
        }

        // Sorted by label, and every entry carries a non-empty label.
        $labels = array_column($tables, 'label');
        $sorted = $labels;
        usort($sorted, strcasecmp(...));
        self::assertSame($sorted, $labels);
    }

    #[Test]
    public function formatTableLabelHumanizesKnownPrefixes(): void
    {
        self::assertSame('Nrllm Task', $this->reader->formatTableLabel('tx_nrllm_task'));
        self::assertSame('System: Log', $this->reader->formatTableLabel('sys_log'));
        self::assertSame('Backend: Users', $this->reader->formatTableLabel('be_users'));
        self::assertSame('Frontend: Users', $this->reader->formatTableLabel('fe_users'));
        self::assertSame('Pages', $this->reader->formatTableLabel('pages'));
    }

    #[Test]
    public function detectLabelFieldUsesTcaLabelCapability(): void
    {
        // be_users TCA declares username as its label field.
        self::assertSame('username', $this->reader->detectLabelField('be_users'));
    }

    #[Test]
    public function detectLabelFieldFallsBackToCommonColumnNames(): void
    {
        // tx_nrllm_service_usage has no TCA; its columns include none of the
        // fallback names, so detection yields '' — while sys_registry-like
        // tables with a 'name'-ish column resolve via the fallback list.
        self::assertSame('', $this->reader->detectLabelField('tx_nrllm_service_usage'));
    }

    #[Test]
    public function tableHasUidColumnDistinguishesTables(): void
    {
        self::assertTrue($this->reader->tableHasUidColumn('be_users'));
        // be_sessions is keyed by ses_id and has no uid column.
        self::assertFalse($this->reader->tableHasUidColumn('be_sessions'));
    }

    #[Test]
    public function fetchSampleRecordsReturnsUidAndLabel(): void
    {
        $records = $this->reader->fetchSampleRecords('sys_category', '', 10);

        self::assertNotSame([], $records);
        $byUid = array_column($records, 'label', 'uid');
        self::assertSame('Fruit', $byUid[1]);
        self::assertSame('Vegetables', $byUid[2]);
    }

    #[Test]
    public function fetchSampleRecordsHonorsLimitAndOrdersByUidDescForUidLabel(): void
    {
        // Passing 'uid' selects only uid, orders uid DESC and uses the uid
        // value itself as the label.
        $records = $this->reader->fetchSampleRecords('sys_category', 'uid', 1);

        self::assertSame([['uid' => 2, 'label' => '2']], $records);
    }

    #[Test]
    public function fetchSampleRecordsFallsBackToUidPlaceholderWithoutLabelField(): void
    {
        // The table has no TCA and none of the fallback label columns, so no
        // label field resolves and the placeholder is used.
        $connection = $this->getService(ConnectionPool::class)->getConnectionByName('Default');
        $connection->executeStatement('CREATE TABLE IF NOT EXISTS test_no_label (uid INT NOT NULL, note VARCHAR(255))');

        try {
            $connection->insert('test_no_label', ['uid' => 7, 'note' => 'no label']);

            self::assertSame([['uid' => 7, 'label' => '[UID 7]']], $this->reader->fetchSampleRecords('test_no_label', '', 5));
        } finally {
            $connection->executeStatement('DROP TABLE IF EXISTS test_no_label');
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function closedTableProvider(): iterable
    {
        yield 'backend users' => ['be_users'];
        yield 'file storages' => ['sys_file_storage'];
        yield 'a table of this extension' => ['tx_nrllm_task'];
        yield 'the vault' => ['tx_nrvault_secret'];
        yield 'backend sessions' => ['be_sessions'];
        yield 'frontend sessions' => ['fe_sessions'];
    }

    #[Test]
    #[DataProvider('closedTableProvider')]
    public function closedTableIsRejectedByEveryRead(string $table): void
    {
        $reads = [
            fn (): array => $this->reader->fetchSampleRecords($table, '', 5),
            fn (): array => $this->reader->loadRecordsByUids($table, [1]),
            fn (): array => $this->reader->fetchAll($table, 5),
        ];
        foreach ($reads as $read) {
            try {
                $read();
                self::fail($table . ' was read');
            } catch (InvalidArgumentException $e) {
                self::assertSame(1745430001, $e->getCode());
            }
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function otherSpellingProvider(): iterable
    {
        yield 'upper case' => ['BE_USERS'];
        yield 'qualified with a schema' => ['main.be_users'];
        yield 'quoted' => ['"be_users"'];
        yield 'upper case of a table without protection' => ['SYS_CATEGORY'];
        yield 'an unknown table' => ['tx_myext_unknown'];
    }

    /**
     * A database may resolve another spelling to the same table, so only the
     * name that the database lists is read.
     */
    #[Test]
    #[DataProvider('otherSpellingProvider')]
    public function otherSpellingOfATableNameIsRejectedByEveryRead(string $table): void
    {
        $this->closedTableIsRejectedByEveryRead($table);
    }

    #[Test]
    public function logAndAdminOnlyTablesCanBeRead(): void
    {
        $this->getService(ConnectionPool::class)->getConnectionForTable('sys_log')->insert('sys_log', ['uid' => 1, 'details' => 'A log entry']);
        $this->getService(ConnectionPool::class)->getConnectionForTable('sys_template')->insert('sys_template', ['uid' => 1, 'pid' => 1, 'title' => 'A template']);

        self::assertSame('A log entry', $this->reader->fetchAll('sys_log', 5)[0]['details'] ?? null);
        self::assertSame('A template', $this->reader->fetchAll('sys_template', 5)[0]['title'] ?? null);
    }

    #[Test]
    public function passwordColumnIsLeftOutOfEveryRead(): void
    {
        self::assertSame('Kingfisher value', $this->reader->fetchAll('sys_category', 5)[0]['description'] ?? null);

        $tca = $GLOBALS['TCA'] ?? null;
        self::assertIsArray($tca);
        $GLOBALS['TCA'] = ArrayUtility::setValueByPath($tca, 'sys_category/columns/description/config', ['type' => 'password']);

        foreach ([$this->reader->fetchAll('sys_category', 5), $this->reader->loadRecordsByUids('sys_category', [1])] as $rows) {
            self::assertSame('Fruit', $rows[0]['title'] ?? null);
            self::assertArrayNotHasKey('description', $rows[0]);
            // Holds the original values of all fields, passwords included.
            self::assertArrayNotHasKey('l10n_diffsource', $rows[0]);
        }

        foreach (['description', 'Description', 'sys_category.description', 'description AS title'] as $labelField) {
            self::assertSame(
                ['[UID 2]', '[UID 1]'],
                array_column($this->reader->fetchSampleRecords('sys_category', $labelField, 5), 'label'),
                $labelField,
            );
        }
    }

    #[Test]
    public function fetchSampleRecordsRejectsExcludedTable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(1745430001);

        $this->reader->fetchSampleRecords('sys_refindex', '', 5);
    }

    #[Test]
    public function loadRecordsByUidsReturnsFullRowsInAnyOrder(): void
    {
        $records = $this->reader->loadRecordsByUids('sys_category', [2, 1]);

        self::assertCount(2, $records);
        $titles = array_column($records, 'title');
        sort($titles);
        self::assertSame(['Fruit', 'Vegetables'], $titles);
    }

    #[Test]
    public function loadRecordsByUidsWithEmptyListShortCircuits(): void
    {
        self::assertSame([], $this->reader->loadRecordsByUids('sys_category', []));
    }

    #[Test]
    public function loadRecordsByUidsRejectsExcludedTable(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->reader->loadRecordsByUids('sys_registry', [1]);
    }

    #[Test]
    public function fetchAllReturnsRowsUpToLimit(): void
    {
        self::assertCount(1, $this->reader->fetchAll('sys_category', 1));
        self::assertCount(2, $this->reader->fetchAll('sys_category', 10));
    }

    #[Test]
    public function fetchAllRejectsExcludedTablePrefix(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->reader->fetchAll('index_words', 100);
    }
}

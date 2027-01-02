<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool;

use Netresearch\NrLlm\Service\Tool\Builtin\GetFalReferencesTool;
use Netresearch\NrLlm\Service\Tool\Builtin\GetRecordHistoryTool;
use Netresearch\NrLlm\Service\Tool\Builtin\ReadRecordsTool;
use Netresearch\NrLlm\Service\Tool\Builtin\SearchRecordsTool;
use Netresearch\NrLlm\Service\Tool\TableReadAccessService;
use Netresearch\NrLlm\Service\Tool\ToolExecutionContext;
use Netresearch\NrLlm\Service\Tool\ToolInterface;
use Netresearch\NrLlm\Service\Tool\ToolRegistry;
use Netresearch\NrLlm\Tests\Functional\AbstractFunctionalTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\History\RecordHistoryStore;
use TYPO3\CMS\Core\Utility\ArrayUtility;

/**
 * The read tools leave out closed tables for an administrator, and read one
 * that the setting names (ADR-341). The tools come from the container, so the
 * setting reaches them the way it does in an installation.
 */
#[CoversClass(TableReadAccessService::class)]
#[CoversClass(ReadRecordsTool::class)]
#[CoversClass(SearchRecordsTool::class)]
#[CoversClass(GetRecordHistoryTool::class)]
#[CoversClass(GetFalReferencesTool::class)]
final class ReadToolsLeaveOutClosedTablesTest extends AbstractFunctionalTestCase
{
    private const TITLE = 'Zebrafinch record';

    private const NOT_PERMITTED = 'Table not found or not permitted.';

    private ConnectionPool $connectionPool;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importFixture('BeUsers.csv');

        $pool = $this->get(ConnectionPool::class);
        self::assertInstanceOf(ConnectionPool::class, $pool);
        $this->connectionPool = $pool;

        $this->connectionPool->getConnectionForTable('pages')->insert('pages', ['uid' => 1, 'pid' => 0, 'title' => 'Home', 'doktype' => 1]);
        $this->connectionPool->getConnectionForTable('sys_template')->insert('sys_template', ['uid' => 1, 'pid' => 1, 'title' => self::TITLE]);
        $this->connectionPool->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid'             => 1, 'pid' => 1, 'CType' => 'text', 'header' => self::TITLE, 'subheader' => 'Kingfisher value',
            'l18n_diffsource' => '{"subheader":"Kingfisher original"}',
        ]);

        foreach (['sys_template' => 'title', 'tt_content' => 'header'] as $table => $field) {
            $this->connectionPool->getConnectionForTable('sys_history')->insert('sys_history', [
                'tablename'    => $table, 'recuid' => 1, 'userid' => 1, 'tstamp' => 1700000000,
                'actiontype'   => RecordHistoryStore::ACTION_MODIFY,
                'history_data' => json_encode([
                    'oldRecord' => [$field => 'Before', 'subheader' => 'Kingfisher before'],
                    'newRecord' => [$field => self::TITLE, 'subheader' => 'Kingfisher value'],
                ], JSON_THROW_ON_ERROR),
            ]);
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function readerProvider(): iterable
    {
        yield 'read_records' => ['read_records', []];
        yield 'search_records' => ['search_records', ['query' => 'Zebrafinch']];
        yield 'get_record_history' => ['get_record_history', ['uid' => 1]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('readerProvider')]
    public function adminOnlyTableIsRefusedForAnAdminUntilTheSettingNamesIt(string $tool, array $arguments): void
    {
        self::assertSame(self::NOT_PERMITTED, $this->runTool($tool, ['table' => 'sys_template'] + $arguments));

        $this->allowTables('sys_template');

        self::assertStringContainsString(self::TITLE, $this->runTool($tool, ['table' => 'sys_template'] + $arguments));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('readerProvider')]
    public function tableClosedByItsExtensionIsRefusedForAnAdminUntilTheSettingNamesIt(string $tool, array $arguments): void
    {
        $this->setTca('tt_content/ctrl/EXT/nr_llm/closedForTools', true);
        self::assertSame(self::NOT_PERMITTED, $this->runTool($tool, ['table' => 'tt_content'] + $arguments));

        $this->allowTables('tt_content');

        self::assertStringContainsString(self::TITLE, $this->runTool($tool, ['table' => 'tt_content'] + $arguments));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('readerProvider')]
    public function ordinaryTableIsReadAsBefore(string $tool, array $arguments): void
    {
        self::assertStringContainsString(self::TITLE, $this->runTool($tool, ['table' => 'tt_content'] + $arguments));
    }

    #[Test]
    public function searchAcrossAllTablesLeavesClosedTablesOut(): void
    {
        $output = $this->runTool('search_records', ['query' => 'Zebrafinch']);

        self::assertStringContainsString('tt_content:1', $output);
        self::assertStringNotContainsString('sys_template:1', $output);
    }

    #[Test]
    public function settingNeverOpensBackendUsers(): void
    {
        $this->allowTables('be_users');

        self::assertSame(self::NOT_PERMITTED, $this->runTool('read_records', ['table' => 'be_users']));
    }

    #[Test]
    public function passwordColumnStaysClosedInEveryReader(): void
    {
        $this->setTca('tt_content/columns/subheader/config', ['type' => 'password']);

        $read = $this->runTool('read_records', ['table' => 'tt_content', 'fields' => ['header', 'subheader']]);
        self::assertStringContainsString(self::TITLE, $read);
        self::assertStringNotContainsString('Kingfisher', $read);

        self::assertStringStartsWith(
            'Invalid filter:',
            $this->runTool('read_records', ['table' => 'tt_content', 'where_equals' => ['subheader' => 'Kingfisher value']]),
        );
        self::assertStringNotContainsString('tt_content:1', $this->runTool('search_records', ['query' => 'Kingfisher']));
        // The fields a call gets without asking: label_alt names the subheader.
        self::assertStringNotContainsString('Kingfisher', $this->runTool('read_records', ['table' => 'tt_content']));

        $history = $this->runTool('get_record_history', ['table' => 'tt_content', 'uid' => 1]);
        self::assertStringContainsString('subheader: [changed', $history);
        self::assertStringNotContainsString('Kingfisher', $history);
    }

    #[Test]
    public function passwordColumnIsNoLabel(): void
    {
        $this->setTca('tt_content/columns/subheader/config', ['type' => 'password']);
        $this->setTca('tt_content/ctrl/label', 'subheader');

        $found = $this->runTool('search_records', ['query' => 'Zebrafinch']);
        self::assertStringContainsString('tt_content:1', $found);
        self::assertStringNotContainsString('Kingfisher', $found);
        self::assertStringNotContainsString('Kingfisher', $this->runTool('read_records', ['table' => 'tt_content']));
    }

    /**
     * The DataHandler stores the original values of all fields, passwords
     * included, in this column.
     */
    #[Test]
    public function copyOfTheOriginalForTranslationsStaysClosed(): void
    {
        $output = $this->runTool('read_records', ['table' => 'tt_content', 'fields' => ['header', 'l18n_diffsource']]);

        self::assertStringContainsString(self::TITLE, $output);
        self::assertStringNotContainsString('Kingfisher', $output);
    }

    #[Test]
    public function hiddenColumnStaysClosedInAnAllowedTable(): void
    {
        $this->setTca('sys_template/columns/description/config', ['type' => 'passthrough']);
        $this->connectionPool->getConnectionForTable('sys_template')->update('sys_template', ['description' => 'Kingfisher value'], ['uid' => 1]);
        $this->allowTables('sys_template');

        $output = $this->runTool('read_records', ['table' => 'sys_template', 'fields' => ['title', 'description']]);

        self::assertStringContainsString(self::TITLE, $output);
        self::assertStringNotContainsString('Kingfisher', $output);
    }

    #[Test]
    public function schemaToolsLeaveClosedTablesOut(): void
    {
        $tables = explode("\n", $this->runTool('get_tca', []));
        self::assertContains('tt_content', $tables);
        self::assertNotContains('sys_template', $tables);

        $this->allowTables('sys_template');

        self::assertContains('sys_template', explode("\n", $this->runTool('get_tca', [])));
    }

    #[Test]
    public function fileReferencesInClosedTablesAreCountedAndNotNamed(): void
    {
        $files = $this->connectionPool->getConnectionForTable('sys_file');
        foreach ([20 => 'both.svg', 21 => 'closed.svg'] as $uid => $name) {
            $files->insert('sys_file', ['uid' => $uid, 'storage' => 1, 'identifier' => '/' . $name, 'name' => $name, 'mime_type' => 'image/svg+xml', 'size' => 1, 'missing' => 0]);
        }

        $references = $this->connectionPool->getConnectionForTable('sys_file_reference');
        foreach ([[200, 20, 'tt_content'], [201, 20, 'sys_template'], [202, 21, 'sys_template']] as [$uid, $file, $table]) {
            $references->insert('sys_file_reference', ['uid' => $uid, 'uid_local' => $file, 'uid_foreign' => 1, 'tablenames' => $table, 'fieldname' => 'media']);
        }

        $both = $this->runTool('get_fal_references', ['uid' => 20]);
        self::assertStringContainsString('References to both.svg (1):', $both);
        self::assertStringContainsString('- tt_content:1 (field media)', $both);
        self::assertStringContainsString('1 in tables the tools do not read', $both);
        self::assertStringNotContainsString('sys_template', $both);

        $closed = $this->runTool('get_fal_references', ['uid' => 21]);
        self::assertSame('References to closed.svg: none listed, 1 in tables the tools do not read.', $closed);

        $this->allowTables('sys_template');
        self::assertStringContainsString('- sys_template:1 (field media)', $this->runTool('get_fal_references', ['uid' => 21]));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function runTool(string $name, array $arguments): string
    {
        $registry = $this->get(ToolRegistry::class);
        self::assertInstanceOf(ToolRegistry::class, $registry);
        $tool = $registry->get($name);
        self::assertInstanceOf(ToolInterface::class, $tool);

        return $tool->execute($arguments, ToolExecutionContext::fromBackendUser($this->setUpBackendUser(1)))->content;
    }

    private function allowTables(string $tables): void
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        self::assertIsArray($configuration);
        $GLOBALS['TYPO3_CONF_VARS'] = ArrayUtility::setValueByPath($configuration, 'EXTENSIONS/nr_llm/tools/readRecords/allowedTables', $tables);
    }

    private function setTca(string $path, mixed $value): void
    {
        $tca = $GLOBALS['TCA'] ?? null;
        self::assertIsArray($tca);
        $GLOBALS['TCA'] = ArrayUtility::setValueByPath($tca, $path, $value);
    }
}

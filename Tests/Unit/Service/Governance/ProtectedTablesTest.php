<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Service\Governance;

use Netresearch\NrLlm\Service\Governance\ProtectedTables;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The fixed list and the password columns that no reader of records serves
 * (ADR-341).
 */
#[CoversClass(ProtectedTables::class)]
final class ProtectedTablesTest extends TestCase
{
    private mixed $tcaBackup = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tcaBackup = $GLOBALS['TCA'] ?? null;
        $GLOBALS['TCA']  = ['tx_ordinary' => ['ctrl' => ['transOrigDiffSourceField' => 'diff'], 'columns' => [
            'name' => ['config' => ['type' => 'input']],
            'pin'  => ['config' => ['type' => 'password']],
            'diff' => ['config' => ['type' => 'passthrough']],
        ]]];
    }

    protected function tearDown(): void
    {
        $GLOBALS['TCA'] = $this->tcaBackup;
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function tableProvider(): iterable
    {
        foreach (['be_users', 'be_groups', 'fe_users', 'fe_groups', 'sys_log', 'sys_history', 'sys_refindex', 'sys_http_report', 'sys_lockedrecords', 'sys_file_storage', 'tx_nrllm_task', 'tx_nrvault_secret'] as $table) {
            yield $table => [$table, true];
        }

        foreach (['pages', 'tt_content', 'sys_template', 'sys_category', 'tx_nr_other'] as $table) {
            yield $table => [$table, false];
        }
    }

    #[Test]
    #[DataProvider('tableProvider')]
    public function fixedListHoldsTheseTables(string $table, bool $expected): void
    {
        self::assertSame($expected, (new ProtectedTables())->isProtected($table));
    }

    #[Test]
    public function passwordColumnsAreFoundByTypeAndByTheCopyForTranslations(): void
    {
        $protectedTables = new ProtectedTables();

        self::assertTrue($protectedTables->holdsPasswords('tx_ordinary', 'pin'));
        // A database does not tell the spellings of a column name apart.
        self::assertTrue($protectedTables->holdsPasswords('tx_ordinary', 'PIN'));
        // The DataHandler stores the original values of all fields here.
        self::assertTrue($protectedTables->holdsPasswords('tx_ordinary', 'diff'));
        self::assertFalse($protectedTables->holdsPasswords('tx_ordinary', 'name'));
        self::assertFalse($protectedTables->holdsPasswords('tx_ordinary', 'unknown'));
        self::assertFalse($protectedTables->holdsPasswords('tx_unknown', 'pin'));
    }
}

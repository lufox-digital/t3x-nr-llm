<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool\Scope;

use Closure;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Netresearch\NrLlm\Exception\AssignmentScopeNotEnforceableException;
use Netresearch\NrLlm\Service\Tool\AgentRunRepositoryInterface;
use Netresearch\NrLlm\Service\Tool\RunContentPrivacyGuard;
use Netresearch\NrLlm\Service\Tool\Scope\AssignmentScopeTransaction;
use Netresearch\NrLlm\Tests\Functional\AbstractFunctionalTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Throwable;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * SQLite ends the open transaction itself when the database is full. The error
 * that says so has to come through, and the process has to go on once there is
 * space again (PDO before PHP 8.4 keeps a flag of its own).
 */
#[CoversClass(AssignmentScopeTransaction::class)]
#[CoversClass(RunContentPrivacyGuard::class)]
final class FullDatabaseTest extends AbstractFunctionalTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->getService(ConnectionPool::class)->getConnectionByName(ConnectionPool::DEFAULT_CONNECTION_NAME);
        if (!$this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite can be told to be full.');
        }
    }

    protected function tearDown(): void
    {
        // The limit belongs to the connection, which the next test class uses too.
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->makeSpace();
        }

        parent::tearDown();
    }

    #[Test]
    public function aCallThatCannotBeginSaysWhyAndTheNextOneBegins(): void
    {
        $this->fill('sys_registry', static fn (int $row): array => ['entry_namespace' => 'nrllm_test_filler', 'entry_key' => 'nrllm_scope_1_' . bin2hex(random_bytes(12)), 'entry_value' => null]);

        try {
            AssignmentScopeTransaction::begin();
            self::fail('The marker was written although the database is full.');
        } catch (Throwable $full) {
            self::assertStringContainsString('database or disk is full', $full->getMessage());
        }

        $this->makeSpace();
        $this->assertACallCanBeStored();
    }

    #[Test]
    #[TestWith([true, 1799990242])]
    #[TestWith([false, 1799990243])]
    public function aCallWhoseWriteFillsTheDatabaseIsTakenBackAndTheNextOneBegins(bool $commits, int $code): void
    {
        $transaction = AssignmentScopeTransaction::begin();
        $this->connection->insert('sys_registry', ['entry_namespace' => 'nrllm_test', 'entry_key' => 'lost']);
        $this->limitToThePresentSize();
        try {
            $this->connection->insert('sys_registry', ['entry_namespace' => 'nrllm_test', 'entry_key' => 'big', 'entry_value' => str_repeat('x', 500000)]);
            self::fail('The write fitted into a full database.');
        } catch (Throwable $full) {
            self::assertStringContainsString('database or disk is full', $full->getMessage());
        }

        try {
            $commits ? $transaction->commit() : $transaction->rollBack();
            self::fail('The lost transaction was not reported.');
        } catch (AssignmentScopeNotEnforceableException $lost) {
            self::assertSame($code, $lost->getCode());
        }

        $this->makeSpace();
        self::assertSame(0, $this->connection->count('*', 'sys_registry', ['entry_namespace' => 'nrllm_test']));
        $this->assertACallCanBeStored();
    }

    #[Test]
    public function aStepThatCannotBeStoredLeavesTheNextStepAndTheNextCallUsable(): void
    {
        $this->connection->insert('tx_nrllm_agentrun', ['uid' => 1, 'pid' => 0, 'uuid' => 'full', 'status' => 'running']);
        $runs = $this->getService(AgentRunRepositoryInterface::class);
        $this->fill('tx_nrllm_agentrun_event', static fn (int $row): array => ['run' => 2, 'sequence' => $row, 'kind' => 'tool', 'round' => 1, 'duration_ms' => 1, 'payload' => '{}', 'crdate' => time()]);
        try {
            $runs->recordEvent(1, 0, 'tool', 1, 1.0, '{}');
            self::fail('The step fitted into a full database.');
        } catch (Throwable $full) {
            $messages = '';
            for ($cause = $full; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                $messages .= $cause->getMessage();
            }

            self::assertStringContainsString('database or disk is full', $messages);
        }

        $this->makeSpace();
        // Other code of the process begins its transaction with DBAL alone.
        self::assertSame(1, $this->connection->transactional(static fn (Connection $connection): int => $connection->getTransactionNestingLevel()));
        $runs->recordEvent(1, 0, 'tool', 1, 1.0, '{}');
        self::assertSame(1, $this->connection->count('*', 'tx_nrllm_agentrun_event', ['run' => 1]));
        $this->assertACallCanBeStored();
    }

    /**
     * Core and other extensions use the connection too, and do not clear the flag.
     */
    #[Test]
    #[TestWith(['call'])]
    #[TestWith(['step'])]
    public function aTransactionThatOtherCodeLostStopsNeitherACallNorAStep(string $next): void
    {
        $this->connection->insert('tx_nrllm_agentrun', ['uid' => 1, 'pid' => 0, 'uuid' => 'full', 'status' => 'running']);
        try {
            $this->connection->transactional(static function (Connection $connection): never {
                $connection->executeStatement('ROLLBACK');

                throw new RuntimeException('lost', 1799990404);
            });
        } catch (Throwable) {
            // What the other code reports is its own matter.
        }

        if ($next === 'step') {
            $this->getService(AgentRunRepositoryInterface::class)->recordEvent(1, 0, 'tool', 1, 1.0, '{}');
            self::assertSame(1, $this->connection->count('*', 'tx_nrllm_agentrun_event', ['run' => 1]));
        }

        $this->assertACallCanBeStored();
    }

    private function assertACallCanBeStored(): void
    {
        self::assertFalse($this->connection->isTransactionActive());
        $transaction = AssignmentScopeTransaction::begin();
        self::assertSame(1, $this->connection->getTransactionNestingLevel());
        $this->connection->insert('sys_registry', ['entry_namespace' => 'nrllm_test', 'entry_key' => 'stored']);
        $transaction->commit();
        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame(1, $this->connection->count('*', 'sys_registry', ['entry_namespace' => 'nrllm_test', 'entry_key' => 'stored']));
    }

    /**
     * Writes rows until none fits any more.
     *
     * @param Closure(int): array<string, mixed> $values
     */
    private function fill(string $table, Closure $values): void
    {
        $this->limitToThePresentSize();
        $refused = 0;
        for ($row = 0; $refused < 20; ++$row) {
            self::assertLessThan(100000, $row, 'the database does not get full');
            try {
                $this->connection->insert($table, $values($row));
                $refused = 0;
            } catch (Throwable) {
                ++$refused;
            }
        }
    }

    private function limitToThePresentSize(): void
    {
        $pages = $this->connection->executeQuery('PRAGMA page_count')->fetchOne();
        self::assertIsNumeric($pages);
        $this->connection->executeQuery('PRAGMA max_page_count = ' . (int) $pages)->fetchOne();
    }

    private function makeSpace(): void
    {
        $this->connection->executeQuery('PRAGMA max_page_count = 1073741823')->fetchOne();
    }
}

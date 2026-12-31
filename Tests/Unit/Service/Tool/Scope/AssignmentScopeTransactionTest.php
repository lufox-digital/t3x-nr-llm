<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Service\Tool\Scope;

use Closure;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Netresearch\NrLlm\Service\Tool\Scope\AssignmentScopeTransaction;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

#[CoversClass(AssignmentScopeTransaction::class)]
final class AssignmentScopeTransactionTest extends TestCase
{
    protected function tearDown(): void
    {
        GeneralUtility::purgeInstances();
        parent::tearDown();
    }

    /**
     * The call is to be taken back, so an open transaction is rolled back and
     * never committed, on every version of PHP.
     */
    #[Test]
    public function aTransactionThatIsStillOpenIsRolledBack(): void
    {
        $native      = $this->database();
        $transaction = $this->begin($this->connection(
            $native,
            rollBack: static fn (): never => throw new RuntimeException('no rollback', 1799990402),
            rollbackSavepoint: static fn (): never => throw new RuntimeException('no savepoint', 1799990401),
        ));
        $native->exec('INSERT INTO written VALUES (1)');

        $this->assertThrows(1799990243, $transaction->rollBack(...));

        self::assertFalse($native->inTransaction());
        self::assertSame(0, $this->rowsOf($native));
    }

    #[Test]
    public function aSavepointThatEndsTheTransactionIsReportedAsItsOwnFailure(): void
    {
        $native     = $this->database();
        $connection = $this->connection($native, createSavepoint: static function () use ($native): never {
            $native->exec('ROLLBACK');

            throw new RuntimeException('the disk is full', 1799990403);
        });

        $this->assertThrows(1799990403, fn (): AssignmentScopeTransaction => $this->begin($connection));

        self::assertFalse($connection->isTransactionActive());
        self::assertTrue($native->beginTransaction(), 'the next transaction begins');
    }

    /**
     * SQLite keeps the transaction open when a commit fails.
     */
    #[Test]
    public function aCommitThatFailsIsTakenBackAndTheNextTransactionBegins(): void
    {
        $native = $this->database();
        $native->exec('PRAGMA foreign_keys = ON');
        $native->exec('CREATE TABLE parent (uid INTEGER PRIMARY KEY)');
        $native->exec('CREATE TABLE child (parent INTEGER REFERENCES parent (uid) DEFERRABLE INITIALLY DEFERRED)');
        $transaction = $this->begin($this->connection($native));
        $native->exec('INSERT INTO written VALUES (1)');
        $native->exec('INSERT INTO child VALUES (7)');

        try {
            $transaction->commit();
            self::fail('The commit did not fail.');
        } catch (Throwable $failure) {
            self::assertStringContainsString('FOREIGN KEY constraint failed', $failure->getMessage());
        }

        self::assertSame(0, $this->rowsOf($native));
        self::assertTrue($native->beginTransaction(), 'the next transaction begins');
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function aTransactionThatOtherCodeOpenedStaysOpen(bool $withAStatement): void
    {
        $native = $this->database();
        $withAStatement ? $native->exec('BEGIN') : $native->beginTransaction();
        $native->exec('INSERT INTO written VALUES (1)');
        $connection = $this->connection($native);

        $refused = false;
        try {
            $this->begin($connection);
        } catch (Throwable) {
            $refused = true;
        }

        self::assertTrue($refused);
        self::assertFalse($connection->isTransactionActive(), 'DBAL does not count a transaction that never began');
        self::assertSame(1, $this->rowsOf($native));
        $native->exec('ROLLBACK');
        self::assertSame(0, $this->rowsOf($native), 'it was still open');
    }

    private function database(): PDO
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE written (uid INTEGER)');

        return $native;
    }

    private function rowsOf(PDO $native): int
    {
        $result = $native->query('SELECT COUNT(*) FROM written');
        self::assertNotFalse($result);

        return (int) $result->fetchColumn();
    }

    /**
     * A connection that counts its transaction as DBAL does: the count is back at
     * zero after a commit or a rollback, also when it failed.
     *
     * @param (Closure(): void)|null $rollBack
     * @param (Closure(): void)|null $createSavepoint
     * @param (Closure(): void)|null $rollbackSavepoint
     */
    private function connection(PDO $native, ?Closure $rollBack = null, ?Closure $createSavepoint = null, ?Closure $rollbackSavepoint = null): Connection
    {
        $active     = false;
        $connection = self::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new SQLitePlatform());
        $connection->method('getNativeConnection')->willReturn($native);
        $connection->method('isTransactionActive')->willReturnCallback(static function () use (&$active): bool {
            return $active;
        });
        $connection->method('beginTransaction')->willReturnCallback(static function () use (&$active, $native): void {
            $active = true;
            $native->beginTransaction();
        });
        $connection->method('commit')->willReturnCallback(static function () use (&$active, $native): void {
            $active = false;
            $native->commit();
        });
        $connection->method('rollBack')->willReturnCallback(static function () use (&$active, $native, $rollBack): void {
            $active = false;
            $rollBack instanceof Closure ? $rollBack() : $native->rollBack();
        });
        $connection->method('createSavepoint')->willReturnCallback($createSavepoint ?? static function (): void {});
        $connection->method('rollbackSavepoint')->willReturnCallback($rollbackSavepoint ?? static function (): void {});

        return $connection;
    }

    private function begin(Connection $connection): AssignmentScopeTransaction
    {
        $pool = self::createStub(ConnectionPool::class);
        $pool->method('getConnectionByName')->willReturn($connection);
        GeneralUtility::addInstance(ConnectionPool::class, $pool);

        return AssignmentScopeTransaction::begin();
    }

    /**
     * @param Closure(): mixed $call
     */
    private function assertThrows(int $code, Closure $call): void
    {
        try {
            $call();
        } catch (Throwable $thrown) {
            self::assertSame($code, $thrown->getCode(), $thrown->getMessage());

            return;
        }

        self::fail('Nothing was thrown.');
    }
}

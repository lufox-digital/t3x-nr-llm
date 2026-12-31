<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Service\Tool\Scope;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Netresearch\NrLlm\Exception\AssignmentScopeNotEnforceableException;
use Netresearch\NrLlm\Service\Tool\Scope\AssignmentScopeTransaction;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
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
     * @return iterable<string, array{string, bool, int}>
     */
    public static function transactionsThatCannotBeRolledBack(): iterable
    {
        yield 'SQLite with a flag that stayed set' => ['sqlite', true, 1];
        yield 'SQLite without one' => ['sqlite', false, 0];
        // There a BEGIN would commit the writes that are to be taken back.
        yield 'MySQL or MariaDB' => ['mysql', true, 0];
        yield 'PostgreSQL' => ['pgsql', true, 0];
    }

    /**
     * No real server rolls neither the savepoint nor the transaction back and
     * still reports it as open, so the connection is a double.
     */
    #[Test]
    #[DataProvider('transactionsThatCannotBeRolledBack')]
    public function onlySqliteGetsAnEmptyTransactionAfterAFailedRollback(string $driver, bool $reportsATransaction, int $begins): void
    {
        $native = $this->createMock(PDO::class);
        $native->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn($driver);
        $native->method('inTransaction')->willReturn($reportsATransaction);
        $native->expects(self::exactly($begins))->method('exec')->with('BEGIN')->willReturn(0);
        $native->expects(self::exactly($begins))->method('rollBack')->willReturn(true);

        $this->failToRollBack($native);
    }

    /**
     * SQLite refuses a BEGIN inside an open transaction, so its writes are
     * neither committed nor rolled back here, on every version of PHP.
     */
    #[Test]
    public function aTransactionOfSqliteThatIsStillOpenIsLeftAsItIs(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE written (uid INTEGER)');
        $native->beginTransaction();
        $native->exec('INSERT INTO written VALUES (1)');

        $this->failToRollBack($native);

        self::assertTrue($native->inTransaction());
        self::assertSame(1, $this->rowsOf($native));
        $native->rollBack();
        self::assertSame(0, $this->rowsOf($native), 'the write was not committed');
    }

    private function rowsOf(PDO $native): int
    {
        $result = $native->query('SELECT COUNT(*) FROM written');
        self::assertNotFalse($result);

        return (int) $result->fetchColumn();
    }

    /**
     * Rolls a call back on a connection that refuses both rollbacks.
     */
    private function failToRollBack(PDO $native): void
    {
        $connection = self::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new SQLitePlatform());
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->method('getNativeConnection')->willReturn($native);
        $connection->method('rollbackSavepoint')->willThrowException(new RuntimeException('no savepoint', 1799990401));
        $connection->method('rollBack')->willThrowException(new RuntimeException('no rollback', 1799990402));

        $pool = self::createStub(ConnectionPool::class);
        $pool->method('getConnectionByName')->willReturn($connection);
        GeneralUtility::addInstance(ConnectionPool::class, $pool);

        $transaction = AssignmentScopeTransaction::begin();
        try {
            $transaction->rollBack();
            self::fail('The lost rollback was not reported.');
        } catch (AssignmentScopeNotEnforceableException $lost) {
            self::assertSame(1799990243, $lost->getCode());
        }
    }
}

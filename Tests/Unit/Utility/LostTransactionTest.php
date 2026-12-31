<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Utility;

use Netresearch\NrLlm\Utility\LostTransaction;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Database\Connection;

/**
 * The real databases are in AssignmentScopeTransactionTest and FullDatabaseTest.
 * No server but SQLite reports a transaction that is gone, so the connection of
 * PDO is a double here.
 */
#[CoversClass(LostTransaction::class)]
final class LostTransactionTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool, list<string>}>
     */
    public static function connections(): iterable
    {
        yield 'SQLite with a flag that stayed set' => ['sqlite', true, ['rollBack', 'BEGIN', 'rollBack']];
        yield 'SQLite without one' => ['sqlite', false, []];
        // There a BEGIN would commit the writes that are to be taken back.
        yield 'MySQL or MariaDB' => ['mysql', true, []];
        yield 'PostgreSQL' => ['pgsql', true, []];
    }

    /**
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('connections')]
    public function onlySqliteGetsAnEmptyTransaction(string $driver, bool $reportsATransaction, array $expected): void
    {
        $calls  = [];
        $native = $this->createMock(PDO::class);
        $native->expects(self::atLeastOnce())->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn($driver);
        $native->method('inTransaction')->willReturn($reportsATransaction);
        $native->method('exec')->willReturnCallback(static function (string $statement) use (&$calls): int {
            $calls[] = $statement;

            return 0;
        });
        $native->method('rollBack')->willReturnCallback(static function () use (&$calls): bool {
            $calls[] = 'rollBack';

            return in_array('BEGIN', $calls, true) ? true : throw new PDOException('no transaction is active', 1799990405);
        });
        $connection = self::createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->method('getNativeConnection')->willReturn($native);

        LostTransaction::end($connection);

        self::assertSame($expected, $calls);
    }

    #[Test]
    public function aConnectionThatIsGoneIsNotReportedHere(): void
    {
        $connection = self::createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->method('getNativeConnection')->willThrowException(new PDOException('the server has gone away', 1799990406));

        LostTransaction::end($connection);
        LostTransaction::forget($connection);

        self::assertFalse($connection->isTransactionActive());
    }

    /**
     * A transaction of a caller is not ended by a call inside it.
     */
    #[Test]
    public function aTransactionThatDbalCountsIsLeftToItsOwner(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::atLeastOnce())->method('isTransactionActive')->willReturn(true);
        $connection->expects(self::never())->method('getNativeConnection');

        LostTransaction::forget($connection);
    }
}

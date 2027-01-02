<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool\Proposal;

use Closure;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use SensitiveParameter;

/**
 * A database that ends a transaction, or fails, at a statement a test names.
 */
final class ProposalStatementHook implements Middleware
{
    /** @var (Closure(string): void)|null called before each statement, and with BEGIN before a transaction */
    public static ?Closure $before = null;

    public function wrap(Driver $driver): Driver
    {
        return new class ($driver) extends AbstractDriverMiddleware {
            public function connect(#[SensitiveParameter] array $params): Connection
            {
                return new class (parent::connect($params)) extends AbstractConnectionMiddleware {
                    public function prepare(string $sql): Statement
                    {
                        ProposalStatementHook::before($sql);

                        return parent::prepare($sql);
                    }

                    /**
                     * DBAL counts the transaction already, so what a test does
                     * here uses savepoints. It gets a transaction of its own,
                     * which is committed before the one that was asked for.
                     */
                    public function beginTransaction(): void
                    {
                        if (ProposalStatementHook::$before instanceof Closure) {
                            parent::beginTransaction();
                            ProposalStatementHook::before('BEGIN');
                            parent::commit();
                        }

                        parent::beginTransaction();
                    }

                    public function query(string $sql): Result
                    {
                        ProposalStatementHook::before($sql);

                        return parent::query($sql);
                    }

                    public function exec(string $sql): int|string
                    {
                        ProposalStatementHook::before($sql);

                        return parent::exec($sql);
                    }
                };
            }
        };
    }

    public static function before(string $sql): void
    {
        if (self::$before instanceof Closure) {
            (self::$before)($sql);
        }
    }

    /**
     * Runs the closure once, before the first statement that starts so.
     *
     * @param Closure(): void $act
     */
    public static function once(string $start, Closure $act): void
    {
        self::$before = static function (string $sql) use ($start, $act): void {
            if (str_starts_with($sql, $start)) {
                self::$before = null;
                $act();
            }
        };
    }
}

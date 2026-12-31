<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Utility;

use PDO;
use Throwable;
use TYPO3\CMS\Core\Database\Connection;

/**
 * Makes a connection usable again after a transaction that failed (ADR-295).
 *
 * SQLite ends a transaction itself, for example when the disk is full. PDO asks
 * SQLite for an open transaction from PHP 8.4 on. Before that it keeps a flag of
 * its own, which stays set, and it refuses the next transaction of this
 * connection. Only a rollback that succeeds clears it.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final class LostTransaction
{
    /**
     * Ends the caller's own outermost transaction after a failure, whether or not
     * the database already did. Never throws: the failure is what to report.
     */
    public static function end(Connection $connection): void
    {
        try {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        } catch (Throwable) {
            // Nothing is left to roll back; DBAL's count is what mattered.
        }

        try {
            // DBAL does not count a transaction whose commit failed; it can be open.
            self::openOnSqlite($connection)?->rollBack();
        } catch (Throwable) {
            self::forget($connection);
        }
    }

    /**
     * Clears a flag that has no transaction behind it. SQLite refuses the BEGIN
     * when there is one, so a transaction that somebody opened stays as it is.
     * SQLite only: MySQL and MariaDB would commit that transaction. Never throws.
     */
    public static function forget(Connection $connection): void
    {
        try {
            $native = self::openOnSqlite($connection);
            $native?->exec('BEGIN');
            $native?->rollBack();
        } catch (Throwable) {
            // Really open, or the connection is gone; the next statement says so.
        }
    }

    /**
     * The connection of PDO when PDO reports a transaction that DBAL does not count.
     */
    private static function openOnSqlite(Connection $connection): ?PDO
    {
        if ($connection->isTransactionActive()) {
            return null;
        }

        $native = $connection->getNativeConnection();

        return $native instanceof PDO && $native->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' && $native->inTransaction() ? $native : null;
    }
}

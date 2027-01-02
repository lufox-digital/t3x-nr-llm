<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool\Proposal;

use Closure;
use TYPO3\CMS\Core\DataHandling\DataHandler;

/**
 * An extension of the installation that acts when a record is saved, or when a
 * version is staged or published.
 */
final class ProposalPublishHook
{
    /** @var (Closure(string, int): void)|null */
    public static ?Closure $published = null;

    /** @var (Closure(): void)|null */
    public static ?Closure $staged = null;

    /** @var (Closure(string, array<mixed>): void)|null */
    public static ?Closure $saved = null;

    /** @var (Closure(): void)|null */
    public static ?Closure $discarding = null;

    public function processCmdmap_preProcess(string $command, string $table, int|string $id, mixed $value): void
    {
        if (self::$discarding instanceof Closure && $command === 'version' && is_array($value) && ($value['action'] ?? '') === 'clearWSID') {
            (self::$discarding)();
        }
    }

    /**
     * @param array<mixed> $fields
     */
    public function processDatamap_afterDatabaseOperations(string $status, string $table, int|string $id, array $fields, DataHandler $dataHandler): void
    {
        if (self::$saved instanceof Closure) {
            (self::$saved)($table, $fields);
        }
    }

    public function processCmdmap_postProcess(string $command, string $table, int|string $id, mixed $value, DataHandler $dataHandler): void
    {
        $action = $command === 'version' && is_array($value) ? ($value['action'] ?? '') : '';
        if (self::$published instanceof Closure && $action === 'swap') {
            (self::$published)($table, (int) $id);
        }

        if (self::$staged instanceof Closure && $action === 'setStage') {
            (self::$staged)();
        }
    }
}

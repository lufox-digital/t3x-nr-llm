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
 * An extension of the installation that acts when a version is published.
 */
final class ProposalPublishHook
{
    /** @var (Closure(string, int): void)|null */
    public static ?Closure $published = null;

    public function processCmdmap_postProcess(string $command, string $table, int|string $id, mixed $value, DataHandler $dataHandler): void
    {
        if (self::$published instanceof Closure && $command === 'version' && is_array($value) && ($value['action'] ?? '') === 'swap') {
            (self::$published)($table, (int) $id);
        }
    }
}

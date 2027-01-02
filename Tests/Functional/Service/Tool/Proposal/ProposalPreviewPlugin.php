<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool\Proposal;

use Closure;
use TYPO3\CMS\Core\Attribute\AsAllowedCallable;

/**
 * A plugin on the page that does what a test sets.
 */
final class ProposalPreviewPlugin
{
    /** @var (Closure(): string)|null */
    public static ?Closure $act = null;

    #[AsAllowedCallable]
    public function render(): string
    {
        return self::$act instanceof Closure ? (self::$act)() : '';
    }
}

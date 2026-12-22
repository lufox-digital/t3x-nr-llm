<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional;

use PHPUnit\Framework\Attributes\Before;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Destroys the services of the previous test before a test starts.
 *
 * Extbase's ReflectionService writes its cache when it is destroyed. Left to
 * PHP's garbage collector, that can happen at almost any point of a later
 * test, also inside another serialize(). Nested calls share their reference
 * table, so the entry written is corrupt, and unserialize() warns about it
 * later.
 *
 * TYPO3 releases with the core fix https://forge.typo3.org/issues/110909 write
 * the entry as soon as it is built. Once 14.3 and 13.4 both require such a
 * release, this trait can go.
 */
trait DestroysServicesOfThePreviousTest
{
    #[Before]
    protected function destroyServicesOfThePreviousTest(): void
    {
        GeneralUtility::purgeInstances();
        gc_collect_cycles();
    }
}

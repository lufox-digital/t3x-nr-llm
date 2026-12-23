<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Fixture;

/**
 * The waits the code under test asked for, in microseconds, instead of the
 * waits themselves. Tests/Unit/bootstrap.php routes them here.
 */
final class RecordedSleep
{
    /** @var list<int> */
    private static array $microseconds = [];

    public static function record(int $microseconds): void
    {
        self::$microseconds[] = $microseconds;
    }

    /**
     * The waits recorded since the last call.
     *
     * @return list<int>
     */
    public static function take(): array
    {
        $recorded           = self::$microseconds;
        self::$microseconds = [];

        return $recorded;
    }
}

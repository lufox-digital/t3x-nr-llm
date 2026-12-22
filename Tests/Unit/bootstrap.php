<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

/*
 * PHP resolves an unqualified usleep() in the calling namespace first, so the
 * retry backoff of the providers and the polling interval of the fal.ai queue
 * are recorded here and take no time. A mutation run repeats a test for each
 * mutant it covers, so a real wait counts thousands of times. The functions
 * hold for these two namespaces only, not for the namespaces below them.
 */

namespace Netresearch\NrLlm\Provider {
    use Netresearch\NrLlm\Tests\Unit\Fixture\RecordedSleep;

    function usleep(int $microseconds): void
    {
        RecordedSleep::record($microseconds);
    }
}

namespace Netresearch\NrLlm\Specialized\Image {
    use Netresearch\NrLlm\Tests\Unit\Fixture\RecordedSleep;

    function usleep(int $microseconds): void
    {
        RecordedSleep::record($microseconds);
    }
}

namespace {
    require_once dirname(__DIR__, 2) . '/.Build/vendor/autoload.php';
}

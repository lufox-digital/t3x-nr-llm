<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Fixtures\Provider;

use Netresearch\NrLlm\Provider\OpenAiProvider;

/**
 * An adapter that declares the identifier of the built-in Claude adapter.
 */
final class FixtureBuiltInNameProvider extends OpenAiProvider
{
    public function getIdentifier(): string
    {
        return 'claude';
    }
}

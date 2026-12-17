<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Fixtures\Provider;

use Netresearch\NrLlm\Provider\OpenAiProvider;

/**
 * An adapter that changes only the host and so keeps the identifier "openai".
 */
final class FixtureOpenAiCompatibleProvider extends OpenAiProvider
{
    protected function getDefaultBaseUrl(): string
    {
        return 'https://gateway.example/v1';
    }
}

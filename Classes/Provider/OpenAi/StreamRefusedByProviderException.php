<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Provider\OpenAi;

use Netresearch\NrLlm\Exception\RuntimeException;

/**
 * The provider reported an overload inside a stream (ADR-240). Never leaves
 * {@see \Netresearch\NrLlm\Provider\OpenAiProvider}.
 *
 * @internal
 */
final class StreamRefusedByProviderException extends RuntimeException
{
    /**
     * @param array<string, mixed> $error the error object of the provider
     */
    public function __construct(string $message, int $code, public readonly array $error)
    {
        parent::__construct($message, $code);
    }
}

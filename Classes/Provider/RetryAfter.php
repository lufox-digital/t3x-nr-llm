<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Provider;

use Psr\Http\Message\ResponseInterface;

/**
 * The time a provider names after which a request may be sent again.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final class RetryAfter
{
    /**
     * Whole seconds, rounded up; null when the answer names no time. The header
     * holds seconds or a date (RFC 9110), `Retry-After-Ms` of OpenAI and Azure
     * milliseconds.
     */
    public static function secondsOf(ResponseInterface $response): ?int
    {
        $milliseconds = trim($response->getHeaderLine('Retry-After-Ms'));
        if (is_numeric($milliseconds) && $milliseconds >= 0) {
            return (int) ceil(min((float) $milliseconds, PHP_INT_MAX / 2) / 1000);
        }

        $value = trim($response->getHeaderLine('Retry-After'));
        if (is_numeric($value)) {
            return $value >= 0 ? (int) ceil(min((float) $value, PHP_INT_MAX / 2)) : null;
        }

        $time = $value === '' ? false : strtotime($value);

        return $time === false ? null : max(0, $time - time());
    }
}

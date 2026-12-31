<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Provider\Exception;

use Throwable;

/**
 * Thrown when a provider throttles the request with HTTP 429 (rate limit).
 *
 * A status-specific subclass of {@see ProviderResponseException} (ADR-080) so a
 * caller can `catch (ProviderRateLimitException)` instead of inspecting the
 * message text or the raw `httpStatus`. All typed fields (`httpStatus`,
 * `responseBody`, `endpoint`) are inherited unchanged, and — critically —
 * `getCode() === 429` is preserved, so the retry/fallback and circuit-breaker
 * middleware that key off code 429 keep firing.
 *
 * Not `final`: {@see ProviderCreditExhaustedException} extends it, so code that
 * catches this class also gets a refusal because of used-up credit (ADR-339).
 * {@see self::reason()} tells the two apart.
 *
 * @api
 */
class ProviderRateLimitException extends ProviderResponseException
{
    public const REASON = 'rate_limit_exceeded';

    /**
     * @param int|null $retryAfter seconds after which the provider takes the request again, null when it names no time
     */
    public function __construct(
        string $message,
        int $httpStatus = 0,
        ?Throwable $previous = null,
        string $responseBody = '',
        string $endpoint = '',
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $httpStatus, $previous, $responseBody, $endpoint);
    }

    /**
     * The code of the reason, as the log and the telemetry name it. It is one of
     * two values, whichever provider refused.
     */
    public function reason(): string
    {
        return self::REASON;
    }
}

<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Provider\Exception;

use Throwable;

/**
 * Thrown when a provider refuses the request because the credit of the account
 * is used up or a spending limit is reached (ADR-339).
 *
 * Waiting does not help, an administrator has to act. The message says so and
 * holds nothing of the provider; its answer is in `responseBody`. The code is
 * the HTTP status of the provider, which is not 429 for each of them.
 *
 * @api
 */
final class ProviderCreditExhaustedException extends ProviderRateLimitException
{
    public const REASON = 'insufficient_quota';

    public const MESSAGE = 'The credit for the AI service is used up, or a spending limit is reached. An administrator has to act.';

    public function __construct(int $httpStatus, string $responseBody = '', string $endpoint = '', ?Throwable $previous = null)
    {
        parent::__construct(self::MESSAGE, $httpStatus, $previous, $responseBody, $endpoint);
    }

    /**
     * The refusal behind a failure, also when it is wrapped or one of several of a
     * fallback chain; null when credit is not the cause.
     */
    public static function causeOf(Throwable $failure): ?self
    {
        if ($failure instanceof self) {
            return $failure;
        }

        foreach ($failure instanceof FallbackChainExhaustedException ? $failure->getAttemptErrors() : [] as $attempt) {
            $cause = self::causeOf($attempt['error']);
            if ($cause instanceof self) {
                return $cause;
            }
        }

        return $failure->getPrevious() instanceof Throwable ? self::causeOf($failure->getPrevious()) : null;
    }

    public function reason(): string
    {
        return self::REASON;
    }
}

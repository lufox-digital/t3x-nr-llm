<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Controller\Backend;

use Netresearch\NrLlm\Provider\Exception\ProviderCreditExhaustedException;
use Throwable;

/**
 * Tells a person that an administrator has to act when credit is used up
 * (ADR-339), and nothing about the account or the answer of the provider.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
trait UsedUpCreditTrait
{
    abstract private function localize(string $key, string $fallback): string;

    /**
     * @param string $otherwise the message for every other failure
     */
    private function describeProviderFailure(Throwable $failure, string $otherwise): string
    {
        return ProviderCreditExhaustedException::causeOf($failure) instanceof ProviderCreditExhaustedException
            ? $this->localize('LLL:EXT:nr_llm/Resources/Private/Language/locallang.xlf:error.provider.creditExhausted', ProviderCreditExhaustedException::MESSAGE)
            : $otherwise;
    }
}

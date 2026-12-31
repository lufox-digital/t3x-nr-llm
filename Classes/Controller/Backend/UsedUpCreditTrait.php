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
 * Tells what to do when credit is used up (ADR-339), and nothing about the
 * account or the answer of the provider.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
trait UsedUpCreditTrait
{
    abstract private function localize(string $key, string $fallback): string;

    /**
     * For a person who works with a text: an administrator has to act.
     *
     * @param string $otherwise the message for every other failure
     */
    private function describeProviderFailure(Throwable $failure, string $otherwise): string
    {
        return ProviderCreditExhaustedException::causeOf($failure) instanceof ProviderCreditExhaustedException
            ? $this->localize('LLL:EXT:nr_llm/Resources/Private/Language/locallang.xlf:error.provider.creditExhausted', ProviderCreditExhaustedException::MESSAGE)
            : $otherwise;
    }

    /**
     * For the administrator who tests a provider, a model or a configuration.
     *
     * @param string $otherwise the message for every other failure
     */
    private function describeProviderFailureToAdministrator(Throwable $failure, string $otherwise): string
    {
        return ProviderCreditExhaustedException::causeOf($failure) instanceof ProviderCreditExhaustedException
            ? $this->whatToDoAboutUsedUpCredit()
            : $otherwise;
    }

    private function whatToDoAboutUsedUpCredit(): string
    {
        return $this->localize('LLL:EXT:nr_llm/Resources/Private/Language/locallang.xlf:error.provider.creditExhausted.todo', 'The credit is used up, or a spending limit is reached. Top up the account or raise the spending limit at the provider.');
    }
}

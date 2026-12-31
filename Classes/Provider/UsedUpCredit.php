<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Provider;

/**
 * Whether a refused request means that the credit of the account is used up, or
 * a spending limit is reached, so that an administrator has to act (ADR-339).
 *
 * This is the one place for the codes of each provider. Only what the provider
 * documents is here: an HTTP status, or a value of a field meant for programs,
 * never the sentence for people. A provider without an entry documents no such
 * sign, and its refusal stays what its status says.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final class UsedUpCredit
{
    /** https://developers.openai.com/api/docs/guides/error-codes */
    private const OPENAI = [429 => [
        'insufficient_quota',
        'credit_balance_exhausted',
        'organization_spend_limit_exceeded',
        'project_spend_limit_exceeded',
        'api_key_spend_limit_exceeded',
        'organization_usage_limit_exceeded',
    ]];

    /**
     * The codes by provider and HTTP status; an empty list where the status
     * alone says it.
     */
    private const SIGNS = [
        'openai'  => self::OPENAI,
        'dall-e'  => self::OPENAI,
        'tts'     => self::OPENAI,
        'whisper' => self::OPENAI,
        // https://platform.claude.com/docs/en/api/errors
        'claude' => [402 => [], 429 => ['enforced_spend_limit_reached']],
        // https://aistudio.google.com/docs/billing and https://aistudio.google.com/docs/api-errors
        'gemini' => [402 => []],
        // https://console.groq.com/docs/spend-limits
        'groq' => [400 => ['blocked_api_access']],
        // https://docs.mistral.ai/resources/error-glossary
        'mistral' => [402 => []],
        // https://docs.ollama.com/api/errors
        'ollama' => [402 => []],
        // https://openrouter.ai/docs/api/reference/errors-and-debugging and
        // https://openrouter.ai/docs/api/reference/limits
        'openrouter' => [402 => [], 403 => ['openrouter_guardrail_budget', 'openrouter_workspace_budget', 'openrouter_key_limit']],
        // https://developers.deepl.com/docs/best-practices/error-handling
        'deepl' => [456 => []],
    ];

    /** Say that the budget is free again as soon as running requests end. */
    private const TEMPORARY = ['openrouter_in_flight_budget'];

    /** The fields that hold a value for programs. */
    private const FIELDS = [
        ['error', 'code'],
        ['error', 'type'],
        ['error', 'details', 'error_code'],
        ['error', 'metadata', 'limit_source'],
        ['code'],
    ];

    public static function isMeant(string $provider, int $status, string $responseBody): bool
    {
        $signs = self::SIGNS[$provider][$status] ?? null;
        if ($signs === null) {
            return false;
        }

        $codes = self::codesIn(json_decode($responseBody, true));

        return array_intersect(self::TEMPORARY, $codes) === [] && ($signs === [] || array_intersect($signs, $codes) !== []);
    }

    /**
     * @return list<string>
     */
    private static function codesIn(mixed $body): array
    {
        $codes = [];
        foreach (self::FIELDS as $path) {
            $value = $body;
            foreach ($path as $key) {
                $value = is_array($value) ? $value[$key] ?? null : null;
            }

            if (is_string($value)) {
                $codes[] = $value;
            }
        }

        return $codes;
    }
}

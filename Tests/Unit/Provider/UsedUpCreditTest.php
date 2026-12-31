<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Provider;

use GuzzleHttp\Psr7\Response;
use Netresearch\NrLlm\Provider\RetryAfter;
use Netresearch\NrLlm\Provider\UsedUpCredit;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(UsedUpCredit::class)]
#[CoversClass(RetryAfter::class)]
final class UsedUpCreditTest extends TestCase
{
    /**
     * @param array<string, mixed> $body
     */
    #[Test]
    #[DataProvider('documentedAnswers')]
    public function onlyADocumentedCodeMeansUsedUpCredit(bool $credit, string $provider, int $status, array $body): void
    {
        self::assertSame($credit, UsedUpCredit::isMeant($provider, $status, json_encode($body, JSON_THROW_ON_ERROR)));
    }

    /**
     * @return iterable<string, array{bool, string, int, array<string, mixed>}>
     */
    public static function documentedAnswers(): iterable
    {
        $error = static fn (array $fields): array => ['error' => $fields + ['message' => 'You exceeded your current quota, please check your plan and billing details.']];

        yield 'OpenAI, the type' => [true, 'openai', 429, $error(['type' => 'insufficient_quota', 'code' => null])];
        foreach (['insufficient_quota', 'credit_balance_exhausted', 'organization_spend_limit_exceeded', 'project_spend_limit_exceeded', 'api_key_spend_limit_exceeded', 'organization_usage_limit_exceeded'] as $code) {
            yield 'OpenAI, ' . $code => [true, 'openai', 429, $error(['type' => 'billing', 'code' => $code])];
        }

        yield 'OpenAI, too many requests' => [false, 'openai', 429, $error(['type' => 'requests', 'code' => 'rate_limit_exceeded'])];
        yield 'OpenAI, slow down' => [false, 'openai', 429, $error(['type' => 'rate_limit_error', 'code' => 'slow_down'])];
        yield 'OpenAI, only the sentence says it' => [false, 'openai', 429, $error([])];
        yield 'OpenAI, another status' => [false, 'openai', 400, $error(['code' => 'insufficient_quota'])];
        foreach (['dall-e', 'tts', 'whisper'] as $service) {
            yield $service => [true, $service, 429, $error(['code' => 'insufficient_quota'])];
            yield $service . ', too many requests' => [false, $service, 429, $error(['code' => 'rate_limit_exceeded'])];
        }

        yield 'Claude, billing' => [true, 'claude', 402, ['type' => 'error'] + $error(['type' => 'billing_error'])];
        yield 'Claude, spending cap' => [true, 'claude', 429, ['type' => 'error'] + $error(['type' => 'rate_limit_error', 'details' => ['error_code' => 'enforced_spend_limit_reached']])];
        yield 'Claude, too many requests' => [false, 'claude', 429, ['type' => 'error'] + $error(['type' => 'rate_limit_error'])];
        yield 'Claude, own spend limit, which only the sentence names' => [false, 'claude', 400, ['type' => 'error'] + $error(['type' => 'invalid_request_error'])];
        yield 'Gemini, credit' => [true, 'gemini', 402, $error(['code' => 402, 'status' => 'FAILED_PRECONDITION'])];
        yield 'Gemini, a quota that comes back' => [false, 'gemini', 429, $error(['code' => 429, 'status' => 'RESOURCE_EXHAUSTED'])];
        yield 'Groq, spend limit' => [true, 'groq', 400, $error(['code' => 'blocked_api_access'])];
        yield 'Groq, a wrong request' => [false, 'groq', 400, $error(['type' => 'invalid_request_error'])];
        yield 'Groq, too many requests' => [false, 'groq', 429, $error(['code' => 'rate_limit_exceeded'])];
        yield 'Mistral, credit' => [true, 'mistral', 402, ['code' => '2308', 'type' => 'billing_wallet_depleted', 'message' => 'Out of credits.']];
        yield 'Mistral, too many requests' => [false, 'mistral', 429, ['code' => '1300', 'type' => 'rate_limited', 'message' => 'Rate limit exceeded']];
        yield 'Ollama, credit' => [true, 'ollama', 402, ['error' => 'usage credits are depleted']];
        yield 'Ollama, too many requests' => [false, 'ollama', 429, ['error' => 'usage limit exceeded']];
        yield 'OpenRouter, credit' => [true, 'openrouter', 402, $error(['code' => 402])];
        foreach (['openrouter_guardrail_budget', 'openrouter_workspace_budget', 'openrouter_key_limit'] as $source) {
            yield 'OpenRouter, ' . $source => [true, 'openrouter', 403, $error(['code' => 403, 'metadata' => ['limit_source' => $source]])];
        }

        yield 'OpenRouter, a budget running requests hold' => [false, 'openrouter', 402, $error(['code' => 402, 'metadata' => ['limit_source' => 'openrouter_in_flight_budget']])];
        yield 'OpenRouter, forbidden' => [false, 'openrouter', 403, $error(['code' => 403])];
        yield 'OpenRouter, too many requests' => [false, 'openrouter', 429, $error(['code' => 429, 'metadata' => ['error_type' => 'rate_limit_exceeded']])];
        yield 'DeepL, quota' => [true, 'deepl', 456, ['message' => 'Quota Exceeded']];
        yield 'DeepL, too many requests' => [false, 'deepl', 429, ['message' => 'Too many requests']];
        yield 'Azure documents no code for it' => [false, 'azure_openai', 429, $error(['code' => '429'])];
        yield 'FAL documents no code for it' => [false, 'fal', 403, ['detail' => 'locked']];
    }

    #[Test]
    public function anAnswerThatIsNoJsonIsReadByItsStatus(): void
    {
        self::assertTrue(UsedUpCredit::isMeant('mistral', 402, '<html>'));
        self::assertFalse(UsedUpCredit::isMeant('openai', 429, '<html>insufficient_quota'));
        self::assertFalse(UsedUpCredit::isMeant('openai', 429, '"insufficient_quota"'));
    }

    /**
     * @param array<string, string> $headers
     */
    #[Test]
    #[DataProvider('times')]
    public function theTimeOfTheProviderIsReadInWholeSeconds(?int $seconds, array $headers): void
    {
        self::assertSame($seconds, RetryAfter::secondsOf(new Response(429, $headers)));
    }

    /**
     * @return iterable<string, array{?int, array<string, string>}>
     */
    public static function times(): iterable
    {
        yield 'none' => [null, []];
        yield 'seconds' => [7, ['Retry-After' => '7']];
        yield 'zero' => [0, ['Retry-After' => '0']];
        yield 'a part of a second' => [1, ['Retry-After' => '0.2']];
        yield 'milliseconds come first' => [2, ['Retry-After-Ms' => '1200', 'Retry-After' => '9']];
        yield 'milliseconds that are none' => [9, ['Retry-After-Ms' => 'soon', 'Retry-After' => '9']];
        yield 'negative' => [null, ['Retry-After' => '-5']];
        yield 'no time at all' => [null, ['Retry-After' => 'later on']];
        yield 'a date in the past' => [0, ['Retry-After' => 'Wed, 21 Oct 2015 07:28:00 GMT']];
    }

    #[Test]
    public function aDateIsCountedFromNow(): void
    {
        $seconds = RetryAfter::secondsOf(new Response(429, ['Retry-After' => gmdate('D, d M Y H:i:s', time() + 90) . ' GMT']));

        self::assertGreaterThanOrEqual(88, $seconds);
        self::assertLessThanOrEqual(90, $seconds);
    }
}

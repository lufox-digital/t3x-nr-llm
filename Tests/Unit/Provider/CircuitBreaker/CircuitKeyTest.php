<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Provider\CircuitBreaker;

use Netresearch\NrLlm\Domain\Model\Provider;
use Netresearch\NrLlm\Provider\CircuitBreaker\CircuitKey;
use Netresearch\NrLlm\Tests\Unit\AbstractUnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

#[CoversClass(CircuitKey::class)]
final class CircuitKeyTest extends AbstractUnitTestCase
{
    #[Test]
    #[DataProvider('recordsOnTheDefaultEndpoint')]
    public function aRecordOnTheDefaultEndpointIsKeyedByItsType(string $type, string $endpoint): void
    {
        self::assertSame($type, CircuitKey::of($this->record($type, $endpoint)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function recordsOnTheDefaultEndpoint(): iterable
    {
        yield 'endpoint left empty' => ['openai', ''];
        yield 'default endpoint written out' => ['openai', 'https://api.openai.com/v1'];
        yield 'default endpoint with a slash at the end' => ['openai', 'https://api.openai.com/v1/'];
        yield 'a type without a default, left empty' => ['acme_decisions', ''];
    }

    #[Test]
    public function twoEndpointsOfOneTypeHaveTwoKeys(): void
    {
        $keys = [
            CircuitKey::of($this->record('custom', 'https://one.example/v1')),
            CircuitKey::of($this->record('custom', 'https://two.example/v1')),
            CircuitKey::of($this->record('openai', 'https://one.example/v1')),
        ];

        self::assertCount(3, array_unique($keys));
    }

    #[Test]
    public function twoRecordsOnOneEndpointShareAKey(): void
    {
        self::assertSame(
            CircuitKey::of($this->record('custom', 'https://one.example/v1')),
            CircuitKey::of($this->record('custom', 'https://one.example/v1/')),
        );
    }

    #[Test]
    public function aBaseUrlInTheOptionsDecides(): void
    {
        self::assertSame(
            CircuitKey::of($this->record('custom', 'https://two.example/v1')),
            CircuitKey::of($this->record('custom', 'https://one.example/v1', '{"baseUrl": "https://two.example/v1"}')),
        );
    }

    #[Test]
    public function theKeyDoesNotHoldTheEndpoint(): void
    {
        $key = CircuitKey::of($this->record('custom', 'https://user:secret@one.example/v1'));

        self::assertMatchesRegularExpression('/^custom@[0-9a-f]{12}$/', $key);
    }

    private function record(string $type, string $endpoint, string $options = ''): Provider
    {
        $provider = new Provider();
        $provider->setAdapterType($type);
        $provider->setEndpointUrl($endpoint);
        $provider->setOptions($options);

        return $provider;
    }
}

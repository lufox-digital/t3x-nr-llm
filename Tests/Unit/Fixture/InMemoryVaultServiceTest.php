<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Fixture;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The double stands in for nr-vault's VaultServiceInterface, so its create()
 * has to keep the contract of the real one: a taken identifier is refused and
 * its value stays as it was.
 */
#[CoversNothing]
final class InMemoryVaultServiceTest extends TestCase
{
    #[Test]
    public function createStoresAnIdentifierThatIsFree(): void
    {
        $vault = new InMemoryVaultService();

        $vault->create('nrllm/key', 'first', ['metadata' => ['source' => 'console']]);

        self::assertSame('first', $vault->retrieve('nrllm/key'));
        self::assertSame(['metadata' => ['source' => 'console']], $vault->storeOptions['nrllm/key']);
        self::assertSame(['nrllm/key'], $vault->createCalls);
        self::assertSame([], $vault->storeCalls, 'a create is not a store');
    }

    #[Test]
    public function createRefusesATakenIdentifierAndKeepsItsValue(): void
    {
        $vault = new InMemoryVaultService();
        $vault->store('nrllm/key', 'first', ['metadata' => ['source' => 'form']]);

        try {
            $vault->create('nrllm/key', 'second');
            self::fail('create() must refuse an identifier that is taken');
        } catch (RuntimeException) {
            // expected: nr-vault throws SecretAlreadyExistsException here
        }

        self::assertSame('first', $vault->retrieve('nrllm/key'));
        self::assertSame(['metadata' => ['source' => 'form']], $vault->storeOptions['nrllm/key']);
        self::assertSame([], $vault->createCalls, 'a refused create is not recorded as made');
    }

    #[Test]
    public function createRefusesAnIdentifierThatAnEarlierCreateTook(): void
    {
        $vault = new InMemoryVaultService();
        $vault->create('nrllm/key', 'first');

        $this->expectException(RuntimeException::class);

        $vault->create('nrllm/key', 'second');
    }

    #[Test]
    public function createFailsWhenTheTestAsksForIt(): void
    {
        $vault          = new InMemoryVaultService();
        $vault->throwOn = 'create';

        try {
            $vault->create('nrllm/key', 'first');
            self::fail('create() must fail when throwOn is create');
        } catch (RuntimeException) {
            // expected
        }

        self::assertFalse($vault->exists('nrllm/key'));
    }
}

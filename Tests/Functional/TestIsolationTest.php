<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional;

use Netresearch\NrLlm\Domain\Model\LlmConfiguration;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Extbase\Reflection\ReflectionService;
use WeakReference;

/**
 * What a functional test leaves to the next one.
 *
 * PHP's own garbage collection is off here: it could destroy the services
 * between the two tests by chance.
 */
#[CoversNothing]
final class TestIsolationTest extends AbstractFunctionalTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        gc_disable();
    }

    public static function tearDownAfterClass(): void
    {
        gc_enable();
        parent::tearDownAfterClass();
    }

    /**
     * @return WeakReference<ReflectionService>
     */
    #[Test]
    public function aTestUsesTheReflectionServiceOfItsContainer(): WeakReference
    {
        $service = $this->getService(ReflectionService::class);
        self::assertTrue($service->getClassSchema(LlmConfiguration::class)->hasProperty('identifier'));

        return WeakReference::create($service);
    }

    /**
     * @see DestroysServicesOfThePreviousTest
     *
     * @param WeakReference<ReflectionService> $previous
     */
    #[Test]
    #[Depends('aTestUsesTheReflectionServiceOfItsContainer')]
    public function theServicesOfAFinishedTestAreGoneWhenTheNextOneStarts(WeakReference $previous): void
    {
        self::assertNull($previous->get());
    }
}

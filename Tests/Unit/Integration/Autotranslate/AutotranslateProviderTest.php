<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Integration\Autotranslate;

use Netresearch\NrLlm\Exception\RuntimeException;
use Netresearch\NrLlm\Integration\Autotranslate\AutotranslateProvider;
use Netresearch\NrLlm\Integration\Autotranslate\AutotranslateSettings;
use Netresearch\NrLlm\Integration\Autotranslate\AutotranslateTranslator;
use Netresearch\NrLlm\Service\Feature\TranslationServiceInterface;
use Netresearch\NrLlm\Service\Option\TranslationOptions;
use Netresearch\NrLlm\Specialized\Translation\TranslatorResult;
use Netresearch\NrLlm\Tests\Unit\AbstractUnitTestCase;
use Netresearch\NrVault\Security\TechnicalActorContextInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use ThieleUndKlose\Autotranslate\Translation\TranslatedText;
use ThieleUndKlose\Autotranslate\Translation\TranslationProviderInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

use function array_map;
use function is_string;

#[CoversClass(AutotranslateProvider::class)]
final class AutotranslateProviderTest extends AbstractUnitTestCase
{
    /** @var list<array{texts: array<mixed>, target: string, source: ?string, tagHandling: ?string}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        // autotranslate caps at PHP <= 8.5.99 and is removed from the PHP 8.6
        // matrix cells (remove-dev-deps in ci.yml); the other cells carry this
        // proof.
        if (!interface_exists(TranslationProviderInterface::class)) {
            self::markTestSkipped('thieleundklose/autotranslate is not installed in this environment (PHP 8.6 cell).');
        }
    }

    #[Test]
    public function answersEachTextInItsPlace(): void
    {
        $results = $this->provider()->translate(['Hello', '', 'World'], 'EN', 'DE');

        self::assertSame(['de:Hello', '', 'de:World'], array_map(static fn (TranslatedText $result): string => $result->text, $results));
        self::assertSame('en', $results[0]->detectedSourceLang);
        self::assertSame(5, $results[0]->billedCharacters);
        self::assertSame(
            [['texts' => ['Hello', 'World'], 'target' => 'de', 'source' => 'en', 'tagHandling' => null]],
            $this->calls,
        );
    }

    #[Test]
    public function richTextKeepsItsMarkup(): void
    {
        $this->provider()->translate(['<p>Hello</p>'], null, 'EN-GB', true);

        self::assertSame([['texts' => ['<p>Hello</p>'], 'target' => 'en-GB', 'source' => null, 'tagHandling' => 'html']], $this->calls);
    }

    #[Test]
    public function aBlankAnswerStoresNothing(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(1798100002);

        $this->provider(answer: ' ')->translate(['Hello'], 'EN', 'DE');
    }

    #[Test]
    public function offersNameAndCodeOfEachLanguage(): void
    {
        self::assertContains(['English', 'EN'], $this->provider()->getLanguages('source'));
        self::assertContains(['English (British)', 'EN-GB'], $this->provider()->getLanguages('target'));
        self::assertNotContains(['English', 'EN'], $this->provider()->getLanguages('target'));
    }

    #[Test]
    public function theCacheIsSeparatePerTranslator(): void
    {
        self::assertSame('nr-llm:llm', $this->provider()->getCacheIdentifier());
        self::assertSame('nr-llm:deepl', $this->provider('deepl')->getCacheIdentifier());
    }

    private function provider(string $translator = '', ?string $answer = null): AutotranslateProvider
    {
        $service = self::createStub(TranslationServiceInterface::class);
        $service->method('translateBatchWithTranslator')->willReturnCallback(
            function (array $texts, string $target, ?string $source = null, ?TranslationOptions $options = null) use ($answer): array {
                $this->calls[] = ['texts' => $texts, 'target' => $target, 'source' => $source, 'tagHandling' => $options?->getTagHandling()];

                return array_map(
                    static fn (mixed $text): TranslatorResult => new TranslatorResult($answer ?? $target . ':' . (is_string($text) ? $text : ''), $source ?? 'en', $target, 'llm'),
                    $texts,
                );
            },
        );

        $configuration = self::createStub(ExtensionConfiguration::class);
        $configuration->method('get')->willReturnCallback(
            static fn (string $extension, string $path = ''): mixed => $extension . '/' . $path === 'nr_llm/autotranslate' ? ['translator' => $translator] : null,
        );
        $settings = new AutotranslateSettings($configuration);

        return new AutotranslateProvider(
            new AutotranslateTranslator($service, $settings, self::createStub(TechnicalActorContextInterface::class), false),
            $settings,
        );
    }
}

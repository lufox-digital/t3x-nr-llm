<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Integration\Autotranslate;

use DeepL\Language;
use DeepL\TextResult;
use DeepL\TranslateTextOptions;
use ThieleUndKlose\Autotranslate\Translation\TranslatedText;
use ThieleUndKlose\Autotranslate\Translation\TranslationProviderInterface;

use function array_map;
use function array_values;

/**
 * Translates for EXT:autotranslate 3.7 and later through nr-llm (ADR-289).
 *
 * autotranslate uses it when its setting `translationProviderClass` names it.
 * The texts take the path of {@see AutotranslateTranslator}, with the same
 * checks on the answers.
 *
 * @api The class name is a configuration value: autotranslate's `translationProviderClass` names it.
 */
final readonly class AutotranslateProvider implements TranslationProviderInterface
{
    public function __construct(
        private AutotranslateTranslator $translator,
        private AutotranslateSettings $settings,
    ) {}

    /**
     * @param list<string> $texts
     *
     * @return list<TranslatedText>
     */
    public function translate(array $texts, ?string $sourceLanguage, string $targetLanguage, bool $html = false): array
    {
        $results = $this->translator->translateText(
            $texts,
            $sourceLanguage,
            $targetLanguage,
            $html ? [TranslateTextOptions::TAG_HANDLING => 'html'] : [],
        );

        return array_values(array_map(
            static fn (TextResult $result): TranslatedText => new TranslatedText($result->text, $result->detectedSourceLang, $result->billedCharacters),
            $results,
        ));
    }

    /**
     * @return list<array{string, string}>
     */
    public function getLanguages(string $type): array
    {
        $languages = $type === 'source' ? $this->translator->getSourceLanguages() : $this->translator->getTargetLanguages();

        return array_values(array_map(static fn (Language $language): array => [$language->name, $language->code], $languages));
    }

    /**
     * autotranslate caches translations per identifier, so a change of
     * `autotranslate.translator` does not answer from the previous translator.
     */
    public function getCacheIdentifier(): string
    {
        $translator = $this->settings->translator();

        return 'nr-llm:' . ($translator !== '' ? $translator : 'llm');
    }
}

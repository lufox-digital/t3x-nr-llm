<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Proposal;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Localization\Locales;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

/**
 * The page for everybody who may not see a stored proposal now (ADR-327): what
 * to do, and never why. It depends on the language alone, so it is the same for
 * every reason.
 *
 * @internal
 */
final readonly class ProposalPreviewRefusal
{
    private const LABELS = 'LLL:EXT:nr_llm/Resources/Private/Language/locallang.xlf:proposalPreview.refused.';

    public function __construct(
        private LanguageServiceFactory $languages,
        private Locales $locales,
    ) {}

    public function answer(ServerRequestInterface $request): ResponseInterface
    {
        $language = $this->languageOf($request);
        $labels   = $this->languages->create($language === 'de' ? 'de' : 'default');
        $title    = htmlspecialchars($labels->sL(self::LABELS . 'title'));
        $text     = htmlspecialchars($labels->sL(self::LABELS . 'text'));

        return new HtmlResponse(<<<HTML
            <!doctype html>
            <html lang="{$language}">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="robots" content="noindex">
            <title>{$title}</title>
            <style>:root{color-scheme:light dark}body{font:1rem/1.5 system-ui,sans-serif;max-width:40rem;margin:4rem auto;padding:0 1rem}</style>
            </head>
            <body>
            <main>
            <h1>{$title}</h1>
            <p>{$text}</p>
            </main>
            </body>
            </html>
            HTML, 403);
    }

    /**
     * The language of the site if there is a text in it, else of the browser.
     */
    private function languageOf(ServerRequestInterface $request): string
    {
        $site     = $request->getAttribute('site');
        $language = $request->getAttribute('language') ?? ($site instanceof Site ? $site->getDefaultLanguage() : null);
        $code     = $language instanceof SiteLanguage ? $language->getLocale()->getLanguageCode() : '';
        if (in_array($code, ['de', 'en'], true)) {
            return $code;
        }

        $known = array_filter(explode(',', strtolower($request->getHeaderLine('Accept-Language'))), static fn (string $range): bool => preg_match('/^\s*(?:de|en)\b/', $range) === 1);

        return preg_match('/^de(?:-|$)/', $this->locales->getPreferredClientLanguage(implode(',', $known))) === 1 ? 'de' : 'en';
    }
}

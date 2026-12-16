<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Integration\Autotranslate;

use ThieleUndKlose\Autotranslate\Translation\TranslationProviderInterface;
use Throwable;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

use function interface_exists;
use function is_array;
use function is_numeric;
use function is_string;
use function ltrim;
use function trim;

/**
 * The settings the EXT:autotranslate integration reads (ADR-289).
 *
 * Whether autotranslate translates through nr-llm is autotranslate's own
 * setting: from 3.7 on `translationProviderClass`, naming
 * {@see AutotranslateProvider}; in a 3.6 that carries the change of its pull
 * request 175, `translatorClass`, naming {@see AutotranslateTranslator}. Which
 * nr-llm translator does the work is nr-llm's setting `autotranslate.translator`.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class AutotranslateSettings
{
    public function __construct(
        private ExtensionConfiguration $extensionConfiguration,
        private ?bool $readsProviderClass = null,
    ) {}

    /**
     * Whether the setting the installed autotranslate reads names nr-llm's
     * class. 3.7 ignores `translatorClass` and translates with DeepL when only
     * that one is set, so it does not count there.
     */
    public function routesThroughNrLlm(): bool
    {
        [$setting, $expected] = ($this->readsProviderClass ?? interface_exists(TranslationProviderInterface::class))
            ? ['translationProviderClass', AutotranslateProvider::class]
            : ['translatorClass', AutotranslateTranslator::class];
        $class = $this->read('autotranslate', $setting);

        return is_string($class) && ltrim(trim($class), '\\') === $expected;
    }

    /**
     * The identifier of the nr-llm translator autotranslate's texts go to.
     * Empty leaves the choice to TranslationService, which uses the language
     * model.
     */
    public function translator(): string
    {
        $autotranslate = $this->read('nr_llm', 'autotranslate');
        $translator    = is_array($autotranslate) ? ($autotranslate['translator'] ?? null) : null;

        return is_string($translator) ? trim($translator) : '';
    }

    /**
     * The backend user whose grants on a vault secret count on the command
     * line: `worker.technicalBeUserUid`, the worker identity of ADR-234.
     * autotranslate's batch command is such a worker. 0 when unset.
     */
    public function workerBeUserUid(): int
    {
        $worker = $this->read('nr_llm', 'worker');
        $uid    = is_array($worker) ? ($worker['technicalBeUserUid'] ?? null) : null;

        return is_numeric($uid) ? (int) $uid : 0;
    }

    private function read(string $extension, string $path): mixed
    {
        try {
            return $this->extensionConfiguration->get($extension, $path);
        } catch (Throwable) {
            return null;
        }
    }
}

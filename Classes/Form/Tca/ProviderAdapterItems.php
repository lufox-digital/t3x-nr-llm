<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Form\Tca;

use Netresearch\NrLlm\Domain\Model\AdapterType;
use Netresearch\NrLlm\Provider\ProviderAdapterRegistry;
use TYPO3\CMS\Core\Schema\Struct\SelectItem;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * TCA itemsProcFunc adding the adapter types extensions register by tag to the
 * `adapter_type` select on tx_nrllm_provider (ADR-335).
 *
 * A type the TCA already lists is skipped, so an extension that wants a
 * readable label adds its own item through a TCA override. Without one the
 * type itself is the label, as it is for {@see \Netresearch\NrLlm\Domain\Model\Provider::getAdapterName()}.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final class ProviderAdapterItems
{
    /**
     * @param array{items: array<int, SelectItem|array{label: string, value: string}>} $params
     */
    public function addItems(array &$params): void
    {
        $known = [];
        foreach ($params['items'] as $item) {
            if (is_string($item['value'])) {
                $known[$item['value']] = true;
            }
        }

        // makeInstance like the sibling item providers: FormEngine creates
        // this class through GeneralUtility::callUserFunction(), not through
        // the container.
        $registry = GeneralUtility::makeInstance(ProviderAdapterRegistry::class);
        foreach (array_keys($registry->getRegisteredAdapters()) as $type) {
            // A built-in type missing here was removed by a TCA override.
            if (!isset($known[$type]) && !AdapterType::tryFrom($type) instanceof AdapterType) {
                $params['items'][] = ['label' => $type, 'value' => $type];
            }
        }
    }
}

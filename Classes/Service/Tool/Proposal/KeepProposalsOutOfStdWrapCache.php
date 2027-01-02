<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Proposal;

use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Frontend\ContentObject\Event\BeforeStdWrapContentStoredInCacheEvent;

/**
 * Keeps a proposal out of the parts of a page that visitors read from
 * `stdWrap.cache` (ADR-327). TYPO3 13.4 stores such a part under the key of the
 * live page although it was rendered in a workspace. 14.3 does not store it.
 *
 * @internal
 */
final readonly class KeepProposalsOutOfStdWrapCache
{
    public function __construct(
        private ProposalWorkspace $workspace,
    ) {}

    #[AsEventListener(identifier: 'nr-llm/keep-proposals-out-of-std-wrap-cache')]
    public function __invoke(BeforeStdWrapContentStoredInCacheEvent $event): void
    {
        if ($this->workspace->isShown()) {
            $event->setKey($event->getKey() . '_nrllm_proposal');
            // Nobody reads this entry, and the text of a refused proposal goes.
            $event->setLifetime(1);
        }
    }
}

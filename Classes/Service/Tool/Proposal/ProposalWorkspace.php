<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Proposal;

use Netresearch\NrLlm\Utility\SafeCastTrait;
use Throwable;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Context\Context;

/**
 * The workspace an administrator named for proposals (ADR-327), and whether
 * the current request shows a workspace that holds one.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class ProposalWorkspace
{
    use SafeCastTrait;

    /** The aspect of a request that the preview address opened. */
    public const ASPECT = 'nr_llm.proposal';

    public function __construct(
        private ExtensionConfiguration $configuration,
        private Context $context,
    ) {}

    /**
     * Its uid, 0 for none.
     */
    public function uid(): int
    {
        try {
            $tools = $this->configuration->get('nr_llm', 'tools');
        } catch (Throwable) {
            return 0;
        }

        return is_array($tools) ? self::toInt($tools['proposalWorkspace'] ?? 0) : 0;
    }

    /**
     * True for the preview address, for a member who works in the workspace
     * and for a preview link of TYPO3.
     */
    public function isShown(): bool
    {
        $workspace = self::toInt($this->context->getPropertyFromAspect('workspace', 'id', 0));

        return $workspace > 0 && ($this->context->hasAspect(self::ASPECT) || $workspace === $this->uid());
    }
}

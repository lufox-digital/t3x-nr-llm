<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Proposal;

use Netresearch\NrLlm\Domain\ValueObject\StoredProposal;
use Netresearch\NrLlm\Utility\SafeCastTrait;
use Throwable;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * The workspace an administrator named for proposals (ADR-327), and whether
 * the current request shows a workspace that holds one.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final class ProposalWorkspace
{
    use SafeCastTrait;

    /** The aspect of a request that the preview address opened. */
    public const ASPECT = 'nr_llm.proposal';

    /** @var array<int, bool> whether a proposal is stored in the workspace, asked once per request */
    private array $holding = [];

    /**
     * @param ConnectionPool|null $connectionPool without it only the named workspace counts
     */
    public function __construct(
        private readonly ExtensionConfiguration $configuration,
        private readonly Context $context,
        private readonly ?ConnectionPool $connectionPool = null,
    ) {}

    /**
     * Its uid, 0 for none.
     */
    public function uid(): int
    {
        $value = $this->value();

        return ctype_digit($value) ? (int) $value : 0;
    }

    /**
     * What the setting holds, also when it names no workspace.
     */
    public function value(): string
    {
        try {
            $tools = $this->configuration->get('nr_llm', 'tools');
        } catch (Throwable) {
            return '';
        }

        return is_array($tools) ? trim(self::toStr($tools['proposalWorkspace'] ?? '')) : '';
    }

    /**
     * True for the preview address, for a member who works in the workspace
     * and for a preview link of TYPO3. A workspace that is not named any more
     * counts as long as a proposal is stored in it.
     */
    public function isShown(): bool
    {
        $workspace = self::toInt($this->context->getPropertyFromAspect('workspace', 'id', 0));

        return $workspace > 0 && ($this->context->hasAspect(self::ASPECT) || $workspace === $this->uid() || ($this->holding[$workspace] ??= $this->holdsAProposal($workspace)));
    }

    private function holdsAProposal(int $workspace): bool
    {
        if (!$this->connectionPool instanceof ConnectionPool) {
            return false;
        }

        try {
            $query = $this->connectionPool->getQueryBuilderForTable('tx_nrllm_agentrun');
            $notes = $query->select('proposal')
                ->from('tx_nrllm_agentrun')
                ->where($query->expr()->neq('proposal', $query->createNamedParameter('')))
                ->executeQuery()
                ->fetchFirstColumn();
        } catch (Throwable) {
            // Before the database update there is no such column and no proposal.
            return false;
        }

        foreach ($notes as $note) {
            if (StoredProposal::fromJson(self::toStr($note))?->workspace === $workspace) {
                return true;
            }
        }

        return false;
    }
}

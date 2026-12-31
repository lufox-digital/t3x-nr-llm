<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Proposal;

use Closure;
use Netresearch\NrLlm\Domain\Enum\ProposalRefusal;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Domain\ValueObject\AssignmentScope;
use Netresearch\NrLlm\Domain\ValueObject\SuspendedRunState;
use Netresearch\NrLlm\Domain\ValueObject\ToolCall;
use Netresearch\NrLlm\Service\Tool\AgentRunHandle;
use Netresearch\NrLlm\Service\Tool\ToolApprovalRule;
use Netresearch\NrLlm\Service\Tool\ToolInterface;
use Netresearch\NrLlm\Service\Tool\ToolRegistry;
use Netresearch\NrLlm\Utility\SafeCastTrait;
use Psr\Log\LoggerInterface;
use Throwable;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

/**
 * Decides whether the proposal of a run that is about to wait is stored
 * (ADR-327): the caller asks for it, an administrator named a workspace, the
 * run works in live and no assignment binds it, the turn holds one call that
 * waits for the approval, and that call would run if it was approved now.
 * Otherwise the run waits without a preview.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class RunProposals
{
    use SafeCastTrait;

    public function __construct(
        private ProposalStoreInterface $store,
        private ToolRegistry $tools,
        private ExtensionConfiguration $configuration,
        private LoggerInterface $logger,
    ) {}

    /**
     * The state the run waits with. It keeps why there is no preview, and as
     * long as no workspace is named it is the state as it came. A question to
     * the user proposes nothing.
     *
     * @param (Closure(int): bool)|null $gate whether the pending call at an index would run now, asked of the gates
     *                                        a decided call passes; without it nothing is stored
     */
    public function stateToWaitWith(AgentRunHandle $run, SuspendedRunState $state, bool $forApproval, ?Closure $gate): SuspendedRunState
    {
        $workspace = $run->storesProposal ? $this->workspace() : 0;
        if ($workspace <= 0) {
            return $state;
        }

        if (!$forApproval) {
            return $state->withProposal();
        }

        $refusal = $this->store($run, $state, $workspace, $gate);
        if (!$refusal instanceof ProposalRefusal) {
            $run->holdsProposal = true;
        }

        return $state->withProposal($refusal->value ?? '');
    }

    /**
     * Storing runs the call before anybody decided, so it needs what a decided
     * call needs: a tool the run was offered, a card that shows what the call
     * does, and the gates.
     *
     * @param (Closure(int): bool)|null $gate
     */
    private function store(AgentRunHandle $run, SuspendedRunState $state, int $workspace, ?Closure $gate): ?ProposalRefusal
    {
        $actor = $state->initiatingActor;
        if (!$actor instanceof AiActorContext || $actor->workspaceId !== 0) {
            return ProposalRefusal::NOT_LIVE;
        }

        if ($actor->assignmentScope instanceof AssignmentScope) {
            return ProposalRefusal::ASSIGNMENT_SCOPE;
        }

        $waiting = array_filter($state->toolCalls(), fn (ToolCall $call): bool => ToolApprovalRule::requiresApproval($this->tools->get($call->name)));
        if (count($waiting) !== 1) {
            return ProposalRefusal::SEVERAL_CALLS;
        }

        $index = array_key_first($waiting);
        $shown = array_filter($state->callPreviews, static fn (array $preview): bool => $preview['index'] === $index && !$preview['failed'] && !($preview['refused'] ?? false) && !($preview['refusedByTool'] ?? false));
        if ($shown === [] || in_array($index, $state->unofferedCallIndexes, true)) {
            return ProposalRefusal::CALL_REFUSED;
        }

        $call = $waiting[$index];
        $tool = $this->tools->get($call->name);

        try {
            if (!$gate instanceof Closure || !$gate($index)) {
                return ProposalRefusal::CALL_REFUSED;
            }
        } catch (Throwable $refused) {
            $this->logger->notice('A gate stopped a proposal from being stored.', ['run' => $run->uuid, 'exceptionClass' => $refused::class]);

            return ProposalRefusal::CALL_REFUSED;
        }

        try {
            return $tool instanceof ToolInterface ? $this->store->store($run->runUid, $call, $tool, $actor, $workspace) : ProposalRefusal::TOOL;
        } catch (Throwable $failure) {
            $this->logger->error('A proposal could not be stored.', ['run' => $run->uuid, 'exceptionClass' => $failure::class]);

            return ProposalRefusal::FAILED;
        }
    }

    /**
     * The workspace an administrator named, 0 for none.
     */
    private function workspace(): int
    {
        try {
            $tools = $this->configuration->get('nr_llm', 'tools');
        } catch (Throwable) {
            return 0;
        }

        return is_array($tools) ? self::toInt($tools['proposalWorkspace'] ?? 0) : 0;
    }
}

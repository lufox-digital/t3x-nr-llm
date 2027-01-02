<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Proposal;

use Netresearch\NrLlm\Domain\Enum\AgentRunStatus;
use Netresearch\NrLlm\Domain\Enum\ProposalRefusal;
use Netresearch\NrLlm\Domain\Enum\ServiceAccountScope;
use Netresearch\NrLlm\Domain\ValueObject\AgentRun;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Domain\ValueObject\StoredProposal;
use Netresearch\NrLlm\Domain\ValueObject\SuspendedRunState;
use Netresearch\NrLlm\Service\Tool\AgentRunPersister;
use Netresearch\NrLlm\Service\Tool\ApprovalPreviewLabel;
use Netresearch\NrLlm\Service\Tool\ApprovalPreviewTranslator;
use Netresearch\NrLlm\Service\Tool\ToolApprovalRule;
use Netresearch\NrLlm\Service\Tool\ToolPreviewInterface;
use Netresearch\NrLlm\Service\Tool\ToolRegistry;
use Netresearch\NrLlm\Utility\SafeCastTrait;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Who may open the preview of a stored proposal, and what the card says about
 * it (ADR-327). The card and the address ask the same questions.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class ProposalPreview
{
    use SafeCastTrait;

    /** The query parameter of the address; its value is the uuid of the run. */
    public const PARAMETER = 'tx_nrllm_proposal';

    /** From this type on a page has no content of its own to show. */
    private const FIRST_DOKTYPE_WITHOUT_CONTENT = PageRepository::DOKTYPE_SPACER;

    public function __construct(
        private AgentRunPersister $persister,
        private ToolRegistry $registry,
        private ProposalPublisherInterface $publisher,
        private ProposalRows $rows,
        private SiteFinder $sites,
        private ApprovalPreviewTranslator $translator,
        private LoggerInterface $logger,
    ) {}

    /**
     * The workspace this person may see the proposal of the run in now, 0 for
     * nobody else and for every other moment. Asked on each request.
     */
    public function workspaceFor(string $runUuid, BackendUserAuthentication $viewer): int
    {
        try {
            $run   = $this->persister->findRun($runUuid);
            $state = $run instanceof AgentRun ? $this->stateOf($run) : null;
            if (!$run instanceof AgentRun || !$state instanceof SuspendedRunState) {
                return 0;
            }

            $proposal = $this->proposalOf($run);

            return $proposal instanceof StoredProposal && !$this->obstacle($run, $state, $proposal, $viewer) instanceof ApprovalPreviewLabel ? $proposal->workspace : 0;
        } catch (Throwable $failure) {
            $this->logger->error('The preview of a proposal could not be decided.', ['exceptionClass' => $failure::class]);

            return 0;
        }
    }

    /**
     * @return array{address: string, linkText: string, notices: list<string>} complete sentences in the language of the viewer; nothing for a run that never asked to store
     */
    public function onCard(AgentRun $run, SuspendedRunState $state, BackendUserAuthentication $viewer): array
    {
        $notices = [];
        if ($state->proposalLost !== '') {
            $notices[] = $this->translator->text($viewer, $this->whyLost($state->proposalLost));
        }

        if (!$state->hasStoredProposal()) {
            // The old proposal itself occupies the page then, and the first notice says so.
            $sameCause = $state->proposalRefusal === ProposalRefusal::PAGE_OCCUPIED->value && in_array(ProposalRefusal::tryFrom($state->proposalLost), [ProposalRefusal::VERSION_CHANGED, ProposalRefusal::NOT_COMPARABLE], true);
            if ($state->storesProposal && $state->proposalRefusal !== '' && !$sameCause) {
                $notices[] = $this->translator->text($viewer, $this->whyNotStored($state->proposalRefusal));
            }

            return ['address' => '', 'linkText' => '', 'notices' => $notices];
        }

        try {
            $proposal = $this->proposalOf($run);
            $obstacle = $this->obstacle($run, $state, $proposal, $viewer);
            $address  = $proposal instanceof StoredProposal && !$obstacle instanceof ApprovalPreviewLabel ? $this->address($proposal, $run->uuid) : null;
        } catch (Throwable $failure) {
            $this->logger->error('The preview of a proposal could not be offered.', ['run' => $run->uuid, 'exceptionClass' => $failure::class]);
            $proposal = null;
            $obstacle = null;
            $address  = null;
        }

        if (!$proposal instanceof StoredProposal || !$address instanceof UriInterface) {
            $obstacle ??= ApprovalPreviewLabel::ProposalNoAddress;
            // The card itself says when a text is withheld from the viewer.
            if ($obstacle !== ApprovalPreviewLabel::CardWithheld) {
                $notices[] = $this->translator->text($viewer, $obstacle);
            }

            return ['address' => '', 'linkText' => '', 'notices' => $notices];
        }

        if (!$this->sharesTheSession($address->getHost())) {
            $notices[] = $this->translator->text($viewer, ApprovalPreviewLabel::ProposalOtherHost, $address->getHost());
        }

        $title = trim(self::toStr($this->rows->rows('pages', [$proposal->page])[$proposal->page]['title'] ?? ''));

        return [
            'address'  => (string) $address,
            'linkText' => $this->translator->text($viewer, ApprovalPreviewLabel::ProposalLink, $title !== '' ? $title : '#' . $proposal->page),
            'notices'  => $notices,
        ];
    }

    /**
     * What keeps this person from the preview, or null.
     */
    private function obstacle(AgentRun $run, SuspendedRunState $state, ?StoredProposal $proposal, BackendUserAuthentication $viewer): ?ApprovalPreviewLabel
    {
        return match (true) {
            !AiActorContext::fromBackendUser($viewer)->mayActOnRun($run, ServiceAccountScope::AGENT_APPROVE),
            !$this->mayRead($state, $viewer) => ApprovalPreviewLabel::CardWithheld,
            $run->statusEnum() !== AgentRunStatus::WAITING_FOR_APPROVAL,
            !$state->hasStoredProposal(),
            !$proposal instanceof StoredProposal,
            $this->publisher->lost($run->uid) instanceof ProposalRefusal => ApprovalPreviewLabel::ProposalChanged,
            $viewer->checkWorkspace($proposal->workspace) === false      => ApprovalPreviewLabel::ProposalNoMember,
            default                                                      => null,
        };
    }

    /**
     * The question of the card (ADR-136), asked for the one call that waits.
     */
    private function mayRead(SuspendedRunState $state, BackendUserAuthentication $viewer): bool
    {
        foreach ($state->toolCalls() as $call) {
            $tool = $this->registry->get($call->name);
            if (ToolApprovalRule::requiresApproval($tool)) {
                return $tool instanceof ToolPreviewInterface && $tool->mayViewerReadPreview($call->arguments, $viewer);
            }
        }

        return false;
    }

    /**
     * The address of the page in the language of the record, or null when the
     * page shows no content of its own.
     */
    private function address(StoredProposal $proposal, string $runUuid): ?UriInterface
    {
        $doktype = self::toInt($this->rows->rows('pages', [$proposal->page])[$proposal->page]['doktype'] ?? 0);
        if ($doktype >= self::FIRST_DOKTYPE_WITHOUT_CONTENT || in_array($doktype, [PageRepository::DOKTYPE_LINK, PageRepository::DOKTYPE_SHORTCUT], true)) {
            return null;
        }

        $language = max(0, self::toInt($this->rows->rows($proposal->table, [$proposal->uid])[$proposal->uid]['sys_language_uid'] ?? 0));
        $address  = $this->sites->getSiteByPageId($proposal->page)->getRouter()->generateUri($proposal->page, ['_language' => $language]);

        return $address->withQuery(ltrim($address->getQuery() . '&' . http_build_query([self::PARAMETER => $runUuid]), '&'));
    }

    /**
     * Whether the browser sends the session of this backend to the host of the
     * site. Without a host the address is on the host of the backend.
     */
    private function sharesTheSession(string $host): bool
    {
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $params  = $request instanceof ServerRequestInterface ? $request->getAttribute('normalizedParams') : null;
        $backend = $params instanceof NormalizedParams ? $params->getRequestHostOnly() : '';
        if ($host === '' || $backend === '' || $host === $backend) {
            return true;
        }

        $domain = $this->cookieDomain('BE') ?: $this->cookieDomain('SYS');

        return $domain !== '' && str_ends_with('.' . $host, '.' . $domain) && str_ends_with('.' . $backend, '.' . $domain);
    }

    private function cookieDomain(string $section): string
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $settings      = is_array($configuration) ? $configuration[$section] ?? null : null;

        return is_array($settings) ? ltrim(self::toStr($settings['cookieDomain'] ?? ''), '.') : '';
    }

    private function proposalOf(AgentRun $run): ?StoredProposal
    {
        return StoredProposal::fromJson(self::toStr($this->rows->rows('tx_nrllm_agentrun', [$run->uid])[$run->uid]['proposal'] ?? ''));
    }

    private function stateOf(AgentRun $run): ?SuspendedRunState
    {
        $state = json_decode($run->suspendedState ?? '', true);
        if (!is_array($state)) {
            return null;
        }

        /** @var array<string, mixed> $state */
        return SuspendedRunState::fromArray($state);
    }

    private function whyLost(string $reason): ApprovalPreviewLabel
    {
        return match (ProposalRefusal::tryFrom($reason)) {
            ProposalRefusal::VERSION_CHANGED => ApprovalPreviewLabel::ProposalVersionEdited,
            ProposalRefusal::NOT_COMPARABLE  => ApprovalPreviewLabel::ProposalNotComparable,
            ProposalRefusal::REPLACED        => ApprovalPreviewLabel::ProposalReplaced,
            default                          => ApprovalPreviewLabel::ProposalLiveEdited,
        };
    }

    private function whyNotStored(string $reason): ApprovalPreviewLabel
    {
        return match (ProposalRefusal::tryFrom($reason)) {
            ProposalRefusal::COLUMN,
            ProposalRefusal::WORKSPACE,
            ProposalRefusal::PUBLISH_STAGE,
            ProposalRefusal::DATABASE => ApprovalPreviewLabel::ProposalNoSetup,
            ProposalRefusal::MEMBER,
            ProposalRefusal::CUSTOM_STAGES,
            ProposalRefusal::PUBLISH_RIGHT,
            ProposalRefusal::FILE_REFERENCES => ApprovalPreviewLabel::ProposalNoRight,
            ProposalRefusal::TOOL,
            ProposalRefusal::NOT_LIVE,
            ProposalRefusal::ASSIGNMENT_SCOPE => ApprovalPreviewLabel::ProposalNoKind,
            ProposalRefusal::SEVERAL_CALLS    => ApprovalPreviewLabel::ProposalSeveralChanges,
            ProposalRefusal::CALL_REFUSED     => ApprovalPreviewLabel::ProposalCallRefused,
            ProposalRefusal::RECORD           => ApprovalPreviewLabel::ProposalNoRecord,
            ProposalRefusal::PAGE_OCCUPIED    => ApprovalPreviewLabel::ProposalPageOccupied,
            default                           => ApprovalPreviewLabel::ProposalNotStored,
        };
    }
}

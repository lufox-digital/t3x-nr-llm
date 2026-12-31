<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Proposal;

use Netresearch\NrLlm\Domain\Enum\AgentRunStatus;
use Netresearch\NrLlm\Domain\Enum\ProposalRefusal;
use Netresearch\NrLlm\Domain\Enum\WriteCompleteness;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Domain\ValueObject\StoredProposal;
use Netresearch\NrLlm\Domain\ValueObject\ToolCall;
use Netresearch\NrLlm\Exception\RuntimeException;
use Netresearch\NrLlm\Service\Tool\ActingBackendUserResolverInterface;
use Netresearch\NrLlm\Service\Tool\Builtin\ToolDataHandler;
use Netresearch\NrLlm\Service\Tool\Scope\AssignmentScopeTransaction;
use Netresearch\NrLlm\Service\Tool\ToolExecutionContext;
use Netresearch\NrLlm\Service\Tool\ToolInterface;
use Netresearch\NrLlm\Service\Tool\WorkerWriteEnvironment;
use Netresearch\NrLlm\Utility\SafeCastTrait;
use Psr\Log\LoggerInterface;
use Throwable;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Workspaces\Authorization\WorkspacePublishGate;

/**
 * Stores the proposal of a waiting run as versions in the proposal workspace,
 * and discards it (ADR-327).
 *
 * A proposal is the version of the record and the versions core makes of its
 * file references. The versions core makes of the translations are copies
 * without a change and are discarded at once. Any other version means that
 * nothing is stored.
 *
 * The `proposal` column of the run says what is stored. It decides what is
 * discarded, never a setting. Nothing here logs a text of the proposal.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class ProposalStore implements ProposalStoreInterface
{
    use SafeCastTrait;

    private const RUNS = 'tx_nrllm_agentrun';

    private const REFERENCES = 'sys_file_reference';

    /** The table each tool with stored proposals writes. */
    private const TABLES = ['update_content_element' => 'tt_content', 'update_page_metadata' => 'pages'];

    /** Bit of `sys_workspace.publish_access`: publish from the publish stage only. */
    private const ONLY_FROM_THE_PUBLISH_STAGE = 1;

    public function __construct(
        private ConnectionPool $connectionPool,
        private ActingBackendUserResolverInterface $users,
        private WorkerWriteEnvironment $environment,
        private ProposalRows $proposals,
        private LoggerInterface $logger,
        private ProposalDiscard $discard,
    ) {}

    /**
     * Whether the database update that adds the column has run.
     */
    public static function hasColumn(Connection $connection): bool
    {
        return isset($connection->createSchemaManager()->listTableColumns(self::RUNS)['proposal']);
    }

    /**
     * What an administrator has not set up yet, whoever starts a run; null when
     * the workspace can take proposals.
     */
    public function missingSetup(int $workspace): ?ProposalRefusal
    {
        if (!self::hasColumn($this->connectionPool->getConnectionForTable(self::RUNS))) {
            return ProposalRefusal::COLUMN;
        }

        $record = $workspace > 0 && class_exists(WorkspacePublishGate::class) && $this->proposals->isVersioned('tt_content') && isset($this->proposals->tca()['sys_workspace'])
            ? ($this->proposals->rows('sys_workspace', [$workspace])[$workspace] ?? null)
            : null;
        if ($record === null || self::toInt($record['deleted'] ?? 0) !== 0) {
            return ProposalRefusal::WORKSPACE;
        }

        return (self::toInt($record['publish_access'] ?? 0) & self::ONLY_FROM_THE_PUBLISH_STAGE) === 0 ? ProposalRefusal::PUBLISH_STAGE : null;
    }

    public function store(int $runUid, ToolCall $call, ToolInterface $tool, AiActorContext $actor, int $workspace): ?ProposalRefusal
    {
        $table = self::TABLES[$call->name] ?? null;
        if ($table === null) {
            return ProposalRefusal::TOOL;
        }

        $missing = $this->missingSetup($workspace);
        if ($missing instanceof ProposalRefusal) {
            return $missing;
        }

        $user = $this->memberWhoMayPublish($actor, $workspace);
        if ($user instanceof ProposalRefusal) {
            return $user;
        }

        $uid    = self::toInt($call->arguments['uid'] ?? 0);
        $record = $this->proposals->rows($table, [$uid])[$uid] ?? null;
        if ($record === null || self::toInt($record['t3ver_wsid'] ?? 0) !== 0 || self::toInt($record['deleted'] ?? 0) !== 0) {
            return ProposalRefusal::RECORD;
        }

        $page = self::toInt($record['pid'] ?? 0);
        if ($table === 'pages') {
            $page = self::toInt($record['l10n_parent'] ?? 0) ?: $uid;
        }

        // The column names one proposal: one an earlier discard left comes first.
        if (!$this->discard($runUid) || !$this->makeRoom($workspace, $page, $actor->backendUserUid)) {
            return ProposalRefusal::PAGE_OCCUPIED;
        }

        try {
            $transaction = AssignmentScopeTransaction::begin();
        } catch (Throwable) {
            return ProposalRefusal::DATABASE;
        }

        $proposal = new StoredProposal($workspace, $table, $uid, $page);

        try {
            $this->note($runUid, $proposal);
            $before = $this->proposals->versionsIn($workspace);
            $stored = $this->environment->around($user, fn (): StoredProposal|ProposalRefusal => $this->write($proposal, $before, $call, $tool, $user));
            if ($stored instanceof StoredProposal) {
                $this->note($runUid, $stored);
                $transaction->commit();
            }
        } catch (Throwable $failure) {
            $this->logger->error('A proposal could not be stored.', ['run' => $runUid, 'exceptionClass' => $failure::class]);
            $stored = ProposalRefusal::FAILED;
        } finally {
            // A failure of a hook belongs to this call, not to the next one.
            ToolDataHandler::takeFailures();
        }

        if ($stored instanceof ProposalRefusal) {
            $this->takeBack($runUid, $transaction);

            return $stored;
        }

        $this->proposals->flush($stored, $transaction->deferred());

        // Another run may have stored on the page at the same moment.
        if (count($this->proposals->versionsOnPage($workspace, $page)) !== count($stored->versions)) {
            $this->discard($runUid);

            return ProposalRefusal::PAGE_OCCUPIED;
        }

        return null;
    }

    public function discard(int $runUid, bool $asAdministrator = false): bool
    {
        return $this->discard->discard($runUid, $asAdministrator);
    }

    /**
     * One proposal waits per page. An older one of the same user makes room,
     * because a person who writes on instead of deciding wants the new one.
     * Anything else on the page stays, and then the older one stays as well.
     */
    private function makeRoom(int $workspace, int $page, int $backendUser): bool
    {
        $onPage = $this->proposals->versionsOnPage($workspace, $page);
        if ($onPage === []) {
            return true;
        }

        $older  = [];
        $theirs = [];
        foreach ($this->connectionPool->getConnectionForTable(self::RUNS)->select(['uid', 'proposal'], self::RUNS, ['status' => AgentRunStatus::WAITING_FOR_APPROVAL->value, 'be_user' => $backendUser])->fetchAllKeyValue() as $run => $json) {
            $proposal = StoredProposal::fromJson(self::toStr($json));
            if ($proposal instanceof StoredProposal && $proposal->workspace === $workspace && $proposal->page === $page) {
                $older[] = self::toInt($run);
                $theirs  = [...$theirs, ...$this->proposals->stillThere($proposal)];
            }
        }

        // Every version counted here lies on the page, so equal numbers mean that
        // nobody else has one there.
        if (count($theirs) !== count($onPage)) {
            return false;
        }

        foreach ($older as $run) {
            $this->discard($run);
        }

        return $this->proposals->versionsOnPage($workspace, $page) === [];
    }

    /**
     * The run's user in the proposal workspace, or why they cannot take a
     * proposal from the store to the publication.
     */
    private function memberWhoMayPublish(AiActorContext $actor, int $workspace): BackendUserAuthentication|ProposalRefusal
    {
        $user = $this->users->resolve(AiActorContext::backendUser($actor->backendUserUid, workspaceId: $workspace));
        if (!$user instanceof BackendUserAuthentication) {
            return ProposalRefusal::MEMBER;
        }

        $record = $this->proposals->rows('sys_workspace', [$workspace])[$workspace] ?? [];
        $access = $user->checkWorkspace($workspace);
        if (self::toInt($record['custom_stages'] ?? 0) > 0 && !$user->isAdmin() && (!is_array($access) || ($access['_ACCESS'] ?? '') !== 'owner')) {
            return ProposalRefusal::CUSTOM_STAGES;
        }

        return GeneralUtility::makeInstance(WorkspacePublishGate::class)->isGranted($user, $workspace) ? $user : ProposalRefusal::PUBLISH_RIGHT;
    }

    /**
     * @param array<string, array{string, int, int, int}> $before
     */
    private function write(StoredProposal $proposal, array $before, ToolCall $call, ToolInterface $tool, BackendUserAuthentication $user): StoredProposal|ProposalRefusal
    {
        $result = $tool->execute($call->arguments, ToolExecutionContext::fromBackendUser($user));
        if ($result->isError || $result->writeCompleteness !== WriteCompleteness::COMPLETE) {
            return ProposalRefusal::NOT_TAKEN;
        }

        $made = array_diff_key($this->proposals->versionsIn($proposal->workspace), $before);
        if (array_filter($made, static fn (array $row): bool => $row[3] !== 0) !== []) {
            return ProposalRefusal::UNEXPECTED_VERSION;
        }

        $fields = $call->arguments['fields'] ?? array_diff_key($call->arguments, ['uid' => true]);
        $copies = $this->unchangedTranslations($proposal, $made, is_array($fields) ? array_map(strval(...), array_keys($fields)) : []);
        if ($copies !== []) {
            $this->discard->discardVersions($copies, $user);
            $made = array_diff_key($this->proposals->versionsIn($proposal->workspace), $before);
        }

        $versions = [];
        foreach ($made as [$table, $version, $live]) {
            if (!$this->belongs($proposal, $table, $live)) {
                return ProposalRefusal::UNEXPECTED_VERSION;
            }

            // The record's own first: discarding it takes its references along.
            $table === $proposal->table ? array_unshift($versions, [$table, $version, $live]) : $versions[] = [$table, $version, $live];
        }

        if ($versions === [] || $versions[0][0] !== $proposal->table) {
            return ProposalRefusal::UNEXPECTED_VERSION;
        }

        if (count($versions) > 1 && !$user->check('tables_modify', self::REFERENCES)) {
            return ProposalRefusal::FILE_REFERENCES;
        }

        $rows    = $this->proposals->under($versions, 1);
        $columns = $this->proposals->columnsOf($versions, $rows);
        $noted   = array_map(fn (array $version, array $row): array => [...$version, (string) $this->proposals->digestOf($version[0], $row, $columns)], $versions, $rows);

        // No encryption key, no digest: nothing could be compared later.
        $liveDigest = $this->proposals->liveDigest($versions, $this->proposals->under($versions, 2), $columns);
        if ($liveDigest === null) {
            return ProposalRefusal::FAILED;
        }

        return new StoredProposal($proposal->workspace, $proposal->table, $proposal->uid, $proposal->page, $noted, $liveDigest, $columns, $this->proposals->key());
    }

    private function belongs(StoredProposal $proposal, string $table, int $live): bool
    {
        if ($table === $proposal->table) {
            return $live === $proposal->uid;
        }

        $reference = $table === self::REFERENCES ? ($this->proposals->rows($table, [$live])[$live] ?? []) : [];

        return self::toStr($reference['tablenames'] ?? '') === $proposal->table && self::toInt($reference['uid_foreign'] ?? 0) === $proposal->uid;
    }

    /**
     * The versions of the record's translations that hold the live value in
     * every proposed column. One that took a proposed value over is left out,
     * and is an unexpected version then.
     *
     * @param array<string, array{string, int, int, int}> $made
     * @param list<string>                                $columns
     *
     * @return list<array{string, int, int}>
     */
    private function unchangedTranslations(StoredProposal $proposal, array $made, array $columns): array
    {
        $pointer = $this->proposals->translationPointer($proposal->table);
        $copies  = [];
        foreach ($made as [$table, $version, $live]) {
            if ($table !== $proposal->table || $live === $proposal->uid || $pointer === '') {
                continue;
            }

            $rows = $this->proposals->rows($table, [$version, $live]);
            $same = array_filter($columns, static fn (string $column): bool => self::toStr($rows[$version][$column] ?? '') !== self::toStr($rows[$live][$column] ?? '')) === [];
            if ($same && self::toInt($rows[$live][$pointer] ?? 0) === $proposal->uid) {
                $copies[] = [$table, $version, $live];
            }
        }

        return $copies;
    }

    /**
     * Undo a store that ended without a proposal. On MySQL and MariaDB a hook
     * can commit in the middle; what is there then is discarded by the note.
     */
    private function takeBack(int $runUid, AssignmentScopeTransaction $transaction): void
    {
        try {
            if (!$transaction->isEnded()) {
                $transaction->rollBack();
            }
        } catch (Throwable $failure) {
            $this->logger->error('A proposal could not be rolled back.', ['run' => $runUid, 'exceptionClass' => $failure::class]);
        }

        $this->discard->discard($runUid, justStored: true);
    }

    private function note(int $runUid, StoredProposal $proposal): void
    {
        // Without a run nothing would ever name the versions.
        if ($this->connectionPool->getConnectionForTable(self::RUNS)->update(self::RUNS, ['proposal' => $proposal->toJson()], ['uid' => $runUid]) !== 1) {
            throw new RuntimeException('The run of a proposal is gone.', 1799990244);
        }
    }
}

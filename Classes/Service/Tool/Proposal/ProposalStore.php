<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Proposal;

use Closure;
use Netresearch\NrLlm\Domain\Enum\AgentRunStatus;
use Netresearch\NrLlm\Domain\Enum\ProposalRefusal;
use Netresearch\NrLlm\Domain\Enum\WriteCompleteness;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Domain\ValueObject\StoredProposal;
use Netresearch\NrLlm\Domain\ValueObject\ToolCall;
use Netresearch\NrLlm\Service\KeyedDigest;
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
use TYPO3\CMS\Core\Authentication\CommandLineUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\Environment;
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

    private const DIGEST = 'nr_llm.proposal';

    /** Columns that change without an edit, or that publishing keeps. */
    private const NOT_COMPARED = ['tstamp', 'SYS_LASTCHANGED', 'sorting', 't3ver_stage'];

    public function __construct(
        private ConnectionPool $connectionPool,
        private ActingBackendUserResolverInterface $users,
        private WorkerWriteEnvironment $environment,
        private CacheManager $caches,
        private LoggerInterface $logger,
    ) {}

    /**
     * Whether the database update that adds the column has run.
     */
    public static function hasColumn(Connection $connection): bool
    {
        return isset($connection->createSchemaManager()->listTableColumns(self::RUNS)['proposal']);
    }

    public function store(int $runUid, ToolCall $call, ToolInterface $tool, AiActorContext $actor, int $workspace): ?ProposalRefusal
    {
        $table = self::TABLES[$call->name] ?? null;
        if ($table === null) {
            return ProposalRefusal::TOOL;
        }

        if (!self::hasColumn($this->connectionPool->getConnectionForTable(self::RUNS))) {
            return ProposalRefusal::COLUMN;
        }

        $user = $this->memberWhoMayPublish($actor, $workspace);
        if ($user instanceof ProposalRefusal) {
            return $user;
        }

        $uid    = self::toInt($call->arguments['uid'] ?? 0);
        $record = $this->rows($table, [$uid])[$uid] ?? null;
        if ($record === null || self::toInt($record['t3ver_wsid'] ?? 0) !== 0 || self::toInt($record['deleted'] ?? 0) !== 0) {
            return ProposalRefusal::RECORD;
        }

        $page = $table === 'pages' ? (self::toInt($record['l10n_parent'] ?? 0) ?: $uid) : self::toInt($record['pid'] ?? 0);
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
            $before = $this->versionsIn($workspace);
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

        $this->flush($stored, $transaction->deferred());

        // Another run may have stored on the page at the same moment.
        if (count($this->versionsOnPage($workspace, $page)) !== count($stored->versions)) {
            $this->discard($runUid);

            return ProposalRefusal::PAGE_OCCUPIED;
        }

        return null;
    }

    public function discard(int $runUid, bool $asAdministrator = false): bool
    {
        try {
            return $this->discardNoted($runUid, $asAdministrator);
        } catch (Throwable $failure) {
            $this->logger->error('Discarding a proposal failed.', ['run' => $runUid, 'exceptionClass' => $failure::class]);

            return false;
        }
    }

    private function discardNoted(int $runUid, bool $asAdministrator): bool
    {
        $connection = $this->connectionPool->getConnectionForTable(self::RUNS);
        if (!self::hasColumn($connection)) {
            return true;
        }

        $run  = $connection->select(['be_user', 'proposal'], self::RUNS, ['uid' => $runUid])->fetchAssociative();
        $json = is_array($run) ? self::toStr($run['proposal'] ?? '') : '';
        if (!is_array($run) || $json === '') {
            return true;
        }

        $proposal = StoredProposal::fromJson($json);
        if (!$proposal instanceof StoredProposal) {
            $this->logger->error('The stored proposal of a run cannot be read; its versions stay.', ['run' => $runUid]);

            return false;
        }

        $versions = $proposal->versions === [] ? $this->ofACutOffStore($proposal, $runUid) : $this->stillThere($proposal);
        if (array_filter($versions, fn (array $version): bool => isset($version[3]) && $this->digest($version[0], $version[1]) !== $version[3]) !== []) {
            $this->logger->notice('The versions of a proposal were changed by a person and stay.', ['run' => $runUid]);
            $versions = [];
        }

        foreach ([$this->owner(self::toInt($run['be_user'] ?? 0), $proposal->workspace), $asAdministrator ? $this->administrator($proposal->workspace) : null] as $user) {
            if ($versions === [] || !$user instanceof BackendUserAuthentication) {
                continue;
            }

            try {
                $this->environment->around($user, fn () => $this->discardVersions($versions, $user));
            } catch (Throwable $failure) {
                $this->logger->error('Discarding a proposal failed.', ['run' => $runUid, 'exceptionClass' => $failure::class]);
            } finally {
                ToolDataHandler::takeFailures();
            }

            $versions = array_values(array_filter($versions, fn (array $version): bool => $this->rows($version[0], [$version[1]]) !== []));
        }

        if ($versions !== []) {
            $this->logger->warning('The versions of a proposal could not be discarded.', ['run' => $runUid, 'workspace' => $proposal->workspace, 'versions' => $versions]);

            return false;
        }

        $connection->update(self::RUNS, ['proposal' => ''], ['uid' => $runUid]);
        $this->flush($proposal);

        return true;
    }

    /**
     * Discard the proposals of the runs in these states, for the clean-up
     * command and the privacy purge.
     *
     * @param list<string> $statuses
     *
     * @return array{int, int} runs whose proposal is gone, runs whose proposal stayed
     */
    public function discardOfRuns(array $statuses, ?int $createdBefore = null): array
    {
        $connection = $this->connectionPool->getConnectionForTable(self::RUNS);
        if ($statuses === [] || !self::hasColumn($connection)) {
            return [0, 0];
        }

        $query = $connection->createQueryBuilder();
        $query->select('uid')->from(self::RUNS)->where(
            $query->expr()->in('status', $query->createNamedParameter($statuses, Connection::PARAM_STR_ARRAY)),
            $query->expr()->neq('proposal', $query->createNamedParameter('')),
        )->orderBy('uid');
        if ($createdBefore !== null) {
            $query->andWhere($query->expr()->lt('crdate', $query->createNamedParameter($createdBefore, Connection::PARAM_INT)));
        }

        $gone   = 0;
        $stayed = 0;
        foreach ($query->executeQuery()->fetchFirstColumn() as $uid) {
            $this->discard(self::toInt($uid), true) ? ++$gone : ++$stayed;
        }

        return [$gone, $stayed];
    }

    /**
     * One proposal waits per page. An older one of the same user makes room,
     * because a person who writes on instead of deciding wants the new one.
     * Anything else on the page stays, and then the older one stays as well.
     */
    private function makeRoom(int $workspace, int $page, int $backendUser): bool
    {
        $onPage = $this->versionsOnPage($workspace, $page);
        if ($onPage === []) {
            return true;
        }

        $older  = [];
        $theirs = [];
        foreach ($this->connectionPool->getConnectionForTable(self::RUNS)->select(['uid', 'proposal'], self::RUNS, ['status' => AgentRunStatus::WAITING_FOR_APPROVAL->value, 'be_user' => $backendUser])->fetchAllKeyValue() as $run => $json) {
            $proposal = StoredProposal::fromJson(self::toStr($json));
            if ($proposal instanceof StoredProposal && $proposal->workspace === $workspace && $proposal->page === $page) {
                $older[] = self::toInt($run);
                $theirs  = [...$theirs, ...$this->stillThere($proposal)];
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

        return $this->versionsOnPage($workspace, $page) === [];
    }

    /**
     * The run's user in the proposal workspace, or why they cannot take a
     * proposal from the store to the publication.
     */
    private function memberWhoMayPublish(AiActorContext $actor, int $workspace): BackendUserAuthentication|ProposalRefusal
    {
        $record = $workspace > 0 && class_exists(WorkspacePublishGate::class) && $this->isVersioned('tt_content') && isset($this->tca()['sys_workspace'])
            ? ($this->rows('sys_workspace', [$workspace])[$workspace] ?? null)
            : null;
        if ($record === null || self::toInt($record['deleted'] ?? 0) !== 0) {
            return ProposalRefusal::WORKSPACE;
        }

        if ((self::toInt($record['publish_access'] ?? 0) & self::ONLY_FROM_THE_PUBLISH_STAGE) === 0) {
            return ProposalRefusal::PUBLISH_STAGE;
        }

        $user = $this->owner($actor->backendUserUid, $workspace);
        if (!$user instanceof BackendUserAuthentication) {
            return ProposalRefusal::MEMBER;
        }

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

        $made = array_diff_key($this->versionsIn($proposal->workspace), $before);
        if (array_filter($made, static fn (array $row): bool => $row[3] !== 0) !== []) {
            return ProposalRefusal::UNEXPECTED_VERSION;
        }

        $fields = $call->arguments['fields'] ?? array_diff_key($call->arguments, ['uid' => true]);
        $copies = $this->unchangedTranslations($proposal, $made, is_array($fields) ? array_map(strval(...), array_keys($fields)) : []);
        if ($copies !== []) {
            $this->discardVersions($copies, $user);
            $made = array_diff_key($this->versionsIn($proposal->workspace), $before);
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

        $noted = [];
        $live  = [];
        foreach ($versions as [$table, $version, $liveUid]) {
            $noted[] = [$table, $version, $liveUid, (string) $this->digest($table, $version)];
            $live[]  = $this->digest($table, $liveUid);
        }

        // No encryption key, no digest: nothing could be compared later.
        $liveDigest = KeyedDigest::of(self::DIGEST, $live);
        if ($liveDigest === null) {
            return ProposalRefusal::FAILED;
        }

        return new StoredProposal($proposal->workspace, $proposal->table, $proposal->uid, $proposal->page, $noted, $liveDigest);
    }

    private function belongs(StoredProposal $proposal, string $table, int $live): bool
    {
        if ($table === $proposal->table) {
            return $live === $proposal->uid;
        }

        $reference = $table === self::REFERENCES ? ($this->rows($table, [$live])[$live] ?? []) : [];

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
        $pointer = $this->translationPointer($proposal->table);
        $copies  = [];
        foreach ($made as [$table, $version, $live]) {
            if ($table !== $proposal->table || $live === $proposal->uid || $pointer === '') {
                continue;
            }

            $rows = $this->rows($table, [$version, $live]);
            $same = array_filter($columns, static fn (string $column): bool => self::toStr($rows[$version][$column] ?? '') !== self::toStr($rows[$live][$column] ?? '')) === [];
            if ($same && self::toInt($rows[$live][$pointer] ?? 0) === $proposal->uid) {
                $copies[] = [$table, $version, $live];
            }
        }

        return $copies;
    }

    /**
     * `clearWSID` discards on TYPO3 13.4 and 14.3 alike. One command per
     * version: a reference is gone once its record is discarded.
     *
     * @param list<array{string, int, int}> $versions
     */
    private function discardVersions(array $versions, BackendUserAuthentication $user): void
    {
        foreach ($versions as [$table, $version]) {
            if ($this->rows($table, [$version]) === []) {
                continue;
            }

            $dataHandler = GeneralUtility::makeInstance(ToolDataHandler::class);
            $dataHandler->start([], [$table => [$version => ['version' => ['action' => 'clearWSID']]]], $user);
            $dataHandler->process_cmdmap();
        }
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

        $this->discard($runUid);
    }

    private function owner(int $userUid, int $workspace): ?BackendUserAuthentication
    {
        return $this->users->resolve(AiActorContext::backendUser($userUid, workspaceId: $workspace));
    }

    /**
     * Core's command line administrator, as `workspace:autopublish` uses it;
     * null outside the command line.
     */
    private function administrator(int $workspace): ?BackendUserAuthentication
    {
        if (!Environment::isCli()) {
            return null;
        }

        $user = GeneralUtility::makeInstance(CommandLineUserAuthentication::class);
        $user->authenticate();

        return $user->setTemporaryWorkspace($workspace) ? $user : null;
    }

    private function note(int $runUid, StoredProposal $proposal): void
    {
        $this->connectionPool->getConnectionForTable(self::RUNS)->update(self::RUNS, ['proposal' => $proposal->toJson()], ['uid' => $runUid]);
    }

    /**
     * Every row of a versioned table in the workspace, by `table:uid`: the
     * table, its uid, the uid of its live row and its state.
     *
     * @param (Closure(string, int, int): bool)|null $filter table, live uid, page
     *
     * @return array<string, array{string, int, int, int}>
     */
    private function versionsIn(int $workspace, ?Closure $filter = null): array
    {
        $versions = [];
        foreach (array_keys($this->tca()) as $table) {
            if (!$this->isVersioned($table)) {
                continue;
            }

            $query = $this->connectionPool->getQueryBuilderForTable($table);
            $query->getRestrictions()->removeAll();
            $query->select('uid', 'pid', 't3ver_oid', 't3ver_state')->from($table)->where(
                $query->expr()->eq('t3ver_wsid', $query->createNamedParameter($workspace, Connection::PARAM_INT)),
            )->orderBy('uid');
            foreach ($query->executeQuery()->fetchAllAssociative() as $row) {
                $uid  = self::toInt($row['uid']);
                $live = self::toInt($row['t3ver_oid']);
                if (!$filter instanceof Closure || $filter($table, $live ?: $uid, self::toInt($row['pid'])) === true) {
                    $versions[$table . ':' . $uid] = [$table, $uid, $live, self::toInt($row['t3ver_state'])];
                }
            }
        }

        return $versions;
    }

    /**
     * What the workspace holds of the page, its translations and the records
     * on it.
     *
     * @return list<array{string, int, int}>
     */
    private function versionsOnPage(int $workspace, int $page): array
    {
        $isPage = fn (int $uid): bool => $uid === $page || self::toInt($this->rows('pages', [$uid])[$uid]['l10n_parent'] ?? 0) === $page;

        return array_map(
            static fn (array $version): array => [$version[0], $version[1], $version[2]],
            array_values($this->versionsIn($workspace, static fn (string $table, int $uid, int $pid): bool => $table === 'pages' ? $isPage($uid) : $pid === $page)),
        );
    }

    /**
     * What a store can have made that was cut off before it noted its
     * versions: of the record, of its translations and of the file references
     * of both. Whatever else the page holds is of a person and stays.
     *
     * @return list<array{string, int, int}>
     */
    private function ofACutOffStore(StoredProposal $proposal, int $runUid): array
    {
        $records  = [$proposal->uid, ...$this->translationsOf($proposal)];
        $onPage   = $this->versionsOnPage($proposal->workspace, $proposal->page);
        $versions = array_values(array_filter($onPage, static fn (array $version): bool => $version[0] === $proposal->table && in_array($version[2], $records, true)));
        // A reference that is new in the workspace can point at the version.
        $owners = [...$records, ...array_column($versions, 1)];
        foreach ($onPage as $version) {
            $uid       = $version[2] ?: $version[1];
            $reference = $version[0] === self::REFERENCES ? ($this->rows(self::REFERENCES, [$uid])[$uid] ?? []) : [];
            if (self::toStr($reference['tablenames'] ?? '') === $proposal->table && in_array(self::toInt($reference['uid_foreign'] ?? 0), $owners, true)) {
                $versions[] = $version;
            }
        }

        if (count($versions) < count($onPage)) {
            $this->logger->notice('The page of a proposal that was cut off holds versions of somebody else; they stay.', ['run' => $runUid]);
        }

        return $versions;
    }

    /**
     * @return list<int>
     */
    private function translationsOf(StoredProposal $proposal): array
    {
        $pointer = $this->translationPointer($proposal->table);
        if ($pointer === '') {
            return [];
        }

        $query = $this->connectionPool->getQueryBuilderForTable($proposal->table);
        $query->getRestrictions()->removeAll();
        $query->select('uid')->from($proposal->table)->where($query->expr()->eq($pointer, $query->createNamedParameter($proposal->uid, Connection::PARAM_INT)));

        return array_map(self::toInt(...), $query->executeQuery()->fetchFirstColumn());
    }

    /**
     * @return list<array{string, int, int, string}>
     */
    private function stillThere(StoredProposal $proposal): array
    {
        return array_values(array_filter($proposal->versions, function (array $version) use ($proposal): bool {
            $row = $this->rows($version[0], [$version[1]])[$version[1]] ?? [];

            return self::toInt($row['t3ver_wsid'] ?? 0) === $proposal->workspace && self::toInt($row['t3ver_oid'] ?? 0) === $version[2];
        }));
    }

    /**
     * The keyed digest of a whole row, so any edit of it shows.
     */
    private function digest(string $table, int $uid): ?string
    {
        return KeyedDigest::of(self::DIGEST, [$table, array_diff_key($this->rows($table, [$uid])[$uid] ?? [], array_flip(self::NOT_COMPARED))]);
    }

    /**
     * @param list<int> $uids
     *
     * @return array<int, array<string, mixed>>
     */
    private function rows(string $table, array $uids): array
    {
        $query = $this->connectionPool->getQueryBuilderForTable($table);
        $query->getRestrictions()->removeAll();
        $query->select('*')->from($table)->where($query->expr()->in('uid', $query->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)));

        $rows = [];
        foreach ($query->executeQuery()->fetchAllAssociative() as $row) {
            $rows[self::toInt($row['uid'] ?? 0)] = $row;
        }

        return $rows;
    }

    /**
     * The entries tagged with a page of the proposal: core's own flush leaves
     * the workspace's root line of the pages below it.
     *
     * @param list<Closure(): void> $deferred
     */
    private function flush(StoredProposal $proposal, array $deferred = []): void
    {
        $tags = $proposal->table === 'pages'
            ? array_map(static fn (int $uid): string => 'pageId_' . $uid, [$proposal->uid, ...array_column($proposal->versions, 1)])
            : [];
        try {
            foreach ($deferred as $flush) {
                $flush();
            }

            if ($tags !== []) {
                $this->caches->flushCachesInGroupByTags('pages', $tags);
            }
        } catch (Throwable $failure) {
            $this->logger->warning('A cache flush after a proposal failed.', ['exceptionClass' => $failure::class]);
        }
    }

    private function isVersioned(string $table): bool
    {
        $definition = $this->tca()[$table] ?? null;
        $control    = is_array($definition) ? ($definition['ctrl'] ?? null) : null;

        return is_array($control) && (bool) ($control['versioningWS'] ?? false);
    }

    private function translationPointer(string $table): string
    {
        $definition = $this->tca()[$table] ?? null;
        $control    = is_array($definition) ? ($definition['ctrl'] ?? null) : null;

        return is_array($control) ? self::toStr($control['transOrigPointerField'] ?? '') : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function tca(): array
    {
        $tca = $GLOBALS['TCA'] ?? null;

        return is_array($tca) ? array_filter($tca, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }
}

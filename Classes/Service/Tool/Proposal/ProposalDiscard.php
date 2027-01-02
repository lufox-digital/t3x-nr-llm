<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Proposal;

use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Domain\ValueObject\StoredProposal;
use Netresearch\NrLlm\Service\Tool\ActingBackendUserResolverInterface;
use Netresearch\NrLlm\Service\Tool\Builtin\ToolDataHandler;
use Netresearch\NrLlm\Service\Tool\Scope\AssignmentScopeTransaction;
use Netresearch\NrLlm\Service\Tool\WorkerWriteEnvironment;
use Netresearch\NrLlm\Utility\SafeCastTrait;
use Psr\Log\LoggerInterface;
use Throwable;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Authentication\CommandLineUserAuthentication;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Removes the versions of a stored proposal and clears the note about them
 * (ADR-327).
 *
 * One transaction locks the note and the versions, compares them and removes
 * them, so what goes is what was compared. A version that a person changed
 * stays, and the run lets go of it. Where nobody can say whether a person
 * changed it, it stays together with the note that names it.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class ProposalDiscard
{
    use SafeCastTrait;

    private const RUNS = 'tx_nrllm_agentrun';

    private const REFERENCES = 'sys_file_reference';

    public function __construct(
        private ConnectionPool $connectionPool,
        private ActingBackendUserResolverInterface $users,
        private WorkerWriteEnvironment $environment,
        private ProposalRows $proposals,
        private LoggerInterface $logger,
    ) {}

    /**
     * True when nothing of this run is left to do. Never throws.
     *
     * @param bool $asAdministrator whether core's command line user may do it when the run's own user cannot
     * @param bool $justStored      the versions were made by this very call, so nobody has edited them
     */
    public function discard(int $runUid, bool $asAdministrator = false, bool $justStored = false): bool
    {
        try {
            if (!ProposalStore::hasColumn($this->connectionPool->getConnectionForTable(self::RUNS))) {
                return true;
            }

            $run  = $this->proposals->rows(self::RUNS, [$runUid])[$runUid] ?? [];
            $note = self::toStr($run['proposal'] ?? '');
            if ($note === '') {
                return true;
            }

            $workspace = StoredProposal::fromJson($note)->workspace ?? 0;
            $done      = $this->discardAs($runUid, $workspace > 0 ? $this->owner(self::toInt($run['be_user'] ?? 0), $workspace) : null, $justStored)
                ?? ($asAdministrator ? $this->discardAs($runUid, $this->administrator($workspace), $justStored) : null);
            if ($done === null) {
                $this->logger->warning('The versions of a proposal could not be discarded.', ['run' => $runUid, 'workspace' => $workspace]);
            }

            return $done === true;
        } catch (Throwable $failure) {
            $this->logger->error('Discarding a proposal failed.', ['run' => $runUid, 'exceptionClass' => $failure::class]);

            return false;
        }
    }

    /**
     * Discard the proposals of the runs in these states, for the clean-up
     * command and the privacy purge.
     *
     * @param list<string> $statuses
     *
     * @return array{int, list<string>} runs whose proposal is gone, and each run whose proposal stayed with what it left where
     */
    public function discardOfRuns(array $statuses, ?int $createdBefore = null): array
    {
        $connection = $this->connectionPool->getConnectionForTable(self::RUNS);
        if ($statuses === [] || !ProposalStore::hasColumn($connection)) {
            return [0, []];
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
        $stayed = [];
        foreach ($query->executeQuery()->fetchFirstColumn() as $uid) {
            if ($this->discard(self::toInt($uid), true)) {
                ++$gone;
            } else {
                $stayed[] = $this->whatStays(self::toInt($uid));
            }
        }

        return [$gone, $stayed];
    }

    private function whatStays(int $runUid): string
    {
        $note     = $this->connectionPool->getConnectionForTable(self::RUNS)->select(['proposal'], self::RUNS, ['uid' => $runUid])->fetchOne();
        $proposal = StoredProposal::fromJson(self::toStr($note));

        if (!$proposal instanceof StoredProposal) {
            return sprintf('run %d: its note cannot be read, so its versions are not known', $runUid);
        }

        $versions = $proposal->versions !== [] ? $proposal->versions : $this->ofACutOffStore($proposal, $runUid);
        $names    = array_map(static fn (array $version): string => $version[0] . ':' . $version[1], $versions);

        return sprintf('run %d: workspace %d, record %s:%d, versions %s', $runUid, $proposal->workspace, $proposal->table, $proposal->uid, implode(', ', $names));
    }

    /**
     * One attempt as one user, all of it or nothing.
     *
     * @return bool|null true when nothing is left to do, false when nobody may remove the versions, null when this user cannot
     */
    private function discardAs(int $runUid, ?BackendUserAuthentication $user, bool $justStored): ?bool
    {
        $transaction = AssignmentScopeTransaction::begin();
        try {
            $note     = self::toStr($this->proposals->rows(self::RUNS, [$runUid], true)[$runUid]['proposal'] ?? '');
            $proposal = StoredProposal::fromJson($note);
            $done     = $note === '' ? true : $this->remove($proposal, $runUid, $user, $justStored);
            if ($done === true) {
                $this->connectionPool->getConnectionForTable(self::RUNS)->update(self::RUNS, ['proposal' => ''], ['uid' => $runUid]);
                $transaction->commit();
                if ($proposal instanceof StoredProposal) {
                    $this->proposals->flush($proposal, $transaction->deferred());
                }
            }

            return $done;
        } finally {
            if (!$transaction->isEnded()) {
                $transaction->rollBack();
            }
        }
    }

    /**
     * @return bool|null as {@see self::discardAs()}
     */
    private function remove(?StoredProposal $proposal, int $runUid, ?BackendUserAuthentication $user, bool $justStored): ?bool
    {
        if (!$proposal instanceof StoredProposal) {
            $this->logger->error('The stored proposal of a run cannot be read; its versions stay.', ['run' => $runUid]);

            return false;
        }

        $versions = $proposal->versions === [] ? $this->ofACutOffStore($proposal, $runUid) : $this->proposals->stillThere($proposal);
        $rows     = $this->proposals->under($versions, 1, true);
        if ($versions === []) {
            return true;
        }

        if ($proposal->versions === [] && !$justStored) {
            $this->logger->warning('A store was cut off before it noted its versions. Nobody can say whether a person edited them since, so they stay.', ['run' => $runUid, 'workspace' => $proposal->workspace, 'versions' => $versions]);

            return false;
        }

        if ($proposal->versions !== [] && !$this->proposals->isComparable($proposal, $versions, $rows)) {
            $this->logger->warning('The versions of a proposal cannot be compared any more and stay, for example because the encryption key changed.', ['run' => $runUid, 'workspace' => $proposal->workspace]);

            return false;
        }

        if ($proposal->versions !== [] && $this->wasEdited($proposal, $versions, $rows)) {
            $this->logger->notice('The versions of a proposal were changed by a person and stay.', ['run' => $runUid]);

            return true;
        }

        return $user instanceof BackendUserAuthentication && $this->removeVersions($versions, $user, $runUid) ? true : null;
    }

    /**
     * Whether all of them are gone, also when an extension broke afterwards.
     *
     * @param list<array{0: string, 1: int, 2: int, 3?: string}> $versions
     */
    private function removeVersions(array $versions, BackendUserAuthentication $user, int $runUid): bool
    {
        try {
            $this->environment->around($user, fn () => $this->discardVersions($versions, $user));
        } catch (Throwable $failure) {
            $this->logger->error('Discarding a proposal failed.', ['run' => $runUid, 'exceptionClass' => $failure::class]);
        } finally {
            ToolDataHandler::takeFailures();
        }

        return array_filter($this->proposals->under($versions, 1)) === [];
    }

    /**
     * `clearWSID` discards on TYPO3 13.4 and 14.3 alike. One command per
     * version: a reference is gone once its record is discarded.
     *
     * @param list<array{0: string, 1: int, 2: int, 3?: string}> $versions
     */
    public function discardVersions(array $versions, BackendUserAuthentication $user): void
    {
        foreach ($versions as [$table, $version]) {
            if ($this->proposals->rows($table, [$version]) === []) {
                continue;
            }

            $dataHandler = GeneralUtility::makeInstance(ToolDataHandler::class);
            $dataHandler->start([], [$table => [$version => ['version' => ['action' => 'clearWSID']]]], $user);
            $dataHandler->process_cmdmap();
        }
    }

    /**
     * @param list<array{0: string, 1: int, 2: int, 3?: string}> $versions
     * @param list<array<string, mixed>>                         $rows
     */
    private function wasEdited(StoredProposal $proposal, array $versions, array $rows): bool
    {
        $live = $this->proposals->under($versions, 2);
        foreach ($versions as $position => $version) {
            if ($this->proposals->wasEdited($proposal, $version, $rows[$position], $live[$position])) {
                return true;
            }
        }

        return false;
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

    /**
     * What a store can have made that was cut off before it noted its
     * versions: of the record, of its translations and of the file references
     * of both. Whatever else the page holds is of a person and stays.
     *
     * @return list<array{0: string, 1: int, 2: int, 3?: string}>
     */
    private function ofACutOffStore(StoredProposal $proposal, int $runUid): array
    {
        $records  = [$proposal->uid, ...$this->translationsOf($proposal)];
        $onPage   = $this->proposals->versionsOnPage($proposal->workspace, $proposal->page);
        $versions = array_values(array_filter($onPage, static fn (array $version): bool => $version[0] === $proposal->table && in_array($version[2], $records, true)));
        // A reference that is new in the workspace can point at the version.
        $owners = [...$records, ...array_column($versions, 1)];
        foreach ($onPage as $version) {
            $uid       = $version[2] ?: $version[1];
            $reference = $version[0] === self::REFERENCES ? ($this->proposals->rows(self::REFERENCES, [$uid])[$uid] ?? []) : [];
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
        $pointer = $this->proposals->translationPointer($proposal->table);
        if ($pointer === '') {
            return [];
        }

        $query = $this->connectionPool->getQueryBuilderForTable($proposal->table);
        $query->getRestrictions()->removeAll();
        $query->select('uid')->from($proposal->table)->where($query->expr()->eq($pointer, $query->createNamedParameter($proposal->uid, Connection::PARAM_INT)));

        return array_map(self::toInt(...), $query->executeQuery()->fetchFirstColumn());
    }
}

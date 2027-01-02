<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Proposal;

use Netresearch\NrLlm\Domain\Enum\ProposalRefusal;
use Netresearch\NrLlm\Domain\Enum\WriteCompleteness;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Domain\ValueObject\RecordReference;
use Netresearch\NrLlm\Domain\ValueObject\StoredProposal;
use Netresearch\NrLlm\Domain\ValueObject\ToolCall;
use Netresearch\NrLlm\Domain\ValueObject\ToolResult;
use Netresearch\NrLlm\Service\Tool\ActingBackendUserResolverInterface;
use Netresearch\NrLlm\Service\Tool\Builtin\ToolDataHandler;
use Netresearch\NrLlm\Service\Tool\Builtin\WrittenText;
use Netresearch\NrLlm\Service\Tool\Change\ToolChangeCollector;
use Netresearch\NrLlm\Service\Tool\Scope\AssignmentScopeTransaction;
use Netresearch\NrLlm\Service\Tool\WorkerWriteEnvironment;
use Netresearch\NrLlm\Utility\SafeCastTrait;
use Psr\Log\LoggerInterface;
use Throwable;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Publishes the versions of a stored proposal as the run's user (ADR-327).
 *
 * Publishing writes the whole version over the live row. So one transaction
 * holds the comparison with what was shown, the publication and the comparison
 * of every live row with its version, and any difference takes all of it back.
 * The rows that were compared are the ones the result is held against, and
 * they stay locked until the transaction ends.
 * No answer and no log entry holds a text of the proposal.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class ProposalPublisher implements ProposalPublisherInterface
{
    use SafeCastTrait;

    private const RUNS = 'tx_nrllm_agentrun';

    /** Core's stage "ready to publish". */
    private const PUBLISH_STAGE = -10;

    /** What a live row keeps when a version is published, or what no edit changes. */
    private const KEPT = ['uid', 'pid', 'crdate', 'tstamp', 'SYS_LASTCHANGED', 'sorting', 't3ver_oid', 't3ver_wsid', 't3ver_state', 't3ver_stage'];

    public function __construct(
        private ConnectionPool $connectionPool,
        private ActingBackendUserResolverInterface $users,
        private WorkerWriteEnvironment $environment,
        private ProposalRows $proposals,
        private LoggerInterface $logger,
    ) {}

    public function lost(int $runUid): ?ProposalRefusal
    {
        $proposal = $this->proposalOf($runUid)[1];

        return $this->changed($proposal, ...$this->rowsOf($proposal));
    }

    public function publish(int $runUid, ToolCall $call): ToolResult
    {
        try {
            $transaction = AssignmentScopeTransaction::begin();
        } catch (Throwable) {
            return $this->nothing('no transaction covers the tables of the change');
        }

        ToolChangeCollector::arm();
        $begun = null;

        try {
            [$owner, $proposal] = $this->proposalOf($runUid, true);
            [$versions, $live]  = $this->rowsOf($proposal, true);
            $cause              = $this->changed($proposal, $versions, $live);
            if ($proposal instanceof StoredProposal && !$cause instanceof ProposalRefusal) {
                $begun   = $proposal;
                $outcome = $this->publishInside($owner, $proposal, $versions, $live);
            } else {
                $outcome = $this->named($cause);
            }

            if ($proposal instanceof StoredProposal && is_array($outcome)) {
                $this->connectionPool->getConnectionForTable(self::RUNS)->update(self::RUNS, ['proposal' => ''], ['uid' => $runUid]);
                $transaction->commit();
                ToolChangeCollector::take(new RecordReference($proposal->table, $proposal->uid));
                $this->proposals->flush($proposal, $transaction->deferred());

                return ToolResult::text(sprintf('Published the approved change of %s [%d]: %s.', $proposal->table, $proposal->uid, implode(', ', $this->columnsOf($call))))
                    ->withWriteTarget(new RecordReference($proposal->table, $proposal->uid), WrittenText::kindOf($proposal->table, $outcome), WriteCompleteness::COMPLETE);
            }
        } catch (Throwable $failure) {
            $this->logger->error('Publishing a proposal failed.', ['run' => $runUid, 'exceptionClass' => $failure::class]);
            $outcome = 'publishing failed';
        }

        return $this->takeBack($runUid, $transaction, $begun, is_string($outcome) ? $outcome : 'publishing failed');
    }

    /**
     * @param list<array<string, mixed>> $wanted the rows of the versions, as they were compared
     * @param list<array<string, mixed>> $before the live rows under them, as they were compared
     *
     * @return list<string>|string the columns of the record that changed, or why nothing may stay
     */
    private function publishInside(int $owner, StoredProposal $proposal, array $wanted, array $before): array|string
    {
        $user = $this->users->resolve(AiActorContext::backendUser($owner, workspaceId: $proposal->workspace));
        if (!$user instanceof BackendUserAuthentication) {
            return 'TYPO3 refused to publish it for the user of this run';
        }

        [$table, $version, $live] = $proposal->versions[0];
        $cause                    = $this->environment->around($user, function () use ($proposal, $table, $version, $live, $user): ?ProposalRefusal {
            // The version is gone once it is live, so its stage is no change
            // the run lists.
            ToolChangeCollector::arm();
            try {
                $this->command([$table => [$version => ['version' => ['action' => 'setStage', 'stageId' => self::PUBLISH_STAGE]]]], $user);
            } finally {
                ToolChangeCollector::take(null, false);
            }

            // The rows are locked, but an extension in this process may have
            // edited them while the user was resolved or the stage was set.
            $cause = $this->changed($proposal, ...$this->rowsOf($proposal));
            if (!$cause instanceof ProposalRefusal) {
                // The file references of the record go live with it.
                $this->command([$table => [$live => ['version' => ['action' => 'swap', 'swapWith' => $version]]]], $user);
            }

            return $cause;
        });
        if ($cause instanceof ProposalRefusal) {
            return $this->named($cause);
        }

        if ($this->proposals->stillThere($proposal) !== []) {
            return 'TYPO3 refused to publish it for the user of this run';
        }

        $after   = $this->proposals->under($proposal->versions, 2);
        $differs = [];
        foreach ($wanted as $position => $row) {
            // A published reference points at the live record, as before.
            $expected = $position === 0 ? $row : ['uid_foreign' => $before[$position]['uid_foreign'] ?? null] + $row;
            $differs  = [...$differs, ...$this->columnsThatDiffer($expected, $after[$position])];
        }

        return $differs === []
            ? $this->columnsThatDiffer($before[0], $after[0])
            : sprintf('what became live differs from the approved change in %s, for example because of an extension', implode(', ', array_unique($differs)));
    }

    /**
     * What publishing did is undone. An extension or the database can end the
     * transaction before; then the rows say what happened, never the
     * transaction.
     *
     * @param StoredProposal|null $begun null as long as nothing was written
     */
    private function takeBack(int $runUid, AssignmentScopeTransaction $transaction, ?StoredProposal $begun, string $cause): ToolResult
    {
        $takenBack = false;
        if (!$transaction->isEnded()) {
            try {
                $transaction->rollBack();
                $takenBack = true;
            } catch (Throwable $failure) {
                $this->logger->error('A published proposal could not be taken back.', ['run' => $runUid, 'exceptionClass' => $failure::class]);
            }
        }

        $isLive = $takenBack || !$begun instanceof StoredProposal ? false : $this->isLive($begun);
        if (!$begun instanceof StoredProposal || $isLive === false) {
            // What was taken back is no change of this call.
            ToolChangeCollector::take(null, false);

            return $this->nothing($cause);
        }

        $target = new RecordReference($begun->table, $begun->uid);
        ToolChangeCollector::take($target);
        $this->proposals->flush($begun, $transaction->deferred());

        // Nobody can say that all of it is live, so the record is one to check.
        return $isLive === true
            ? ToolResult::text(sprintf('The change of %s is live, at least in part, or its record changed otherwise: %s. TYPO3 could not take it back, so what is live may differ from what was approved. Tell the user to check the record.', $target, $cause))
                ->withWriteTarget($target, WrittenText::kindOf($begun->table, []), WriteCompleteness::PARTIAL)
            : ToolResult::text(sprintf('It is unknown whether the change of %s is live: %s, and the record could not be read afterwards. Tell the user to check the record.', $target, $cause))
                ->withWriteTarget($target, WrittenText::kindOf($begun->table, []), WriteCompleteness::PARTIAL);
    }

    /**
     * False when every version still waits and every live row is as it was
     * compared; null when that cannot be read.
     */
    private function isLive(StoredProposal $proposal): ?bool
    {
        try {
            return count($this->proposals->stillThere($proposal)) !== count($proposal->versions)
                || $this->proposals->liveDigest($proposal->versions, $this->proposals->under($proposal->versions, 2), $proposal->columns) !== $proposal->liveDigest;
        } catch (Throwable) {
            return null;
        }
    }

    private function nothing(string $cause): ToolResult
    {
        return ToolResult::error(sprintf('Error: nothing was published and the live record is as it was, because %s.', $cause));
    }

    /**
     * @param list<array<string, mixed>> $versions
     * @param list<array<string, mixed>> $live
     */
    private function changed(?StoredProposal $proposal, array $versions, array $live): ?ProposalRefusal
    {
        // Without versions it is the note of a store that was cut off.
        if (!$proposal instanceof StoredProposal || $proposal->versions === []) {
            return ProposalRefusal::REPLACED;
        }

        if (!$this->proposals->isComparable($proposal, $proposal->versions, $versions) || !$this->proposals->isComparable($proposal, $proposal->versions, $live)) {
            return ProposalRefusal::NOT_COMPARABLE;
        }

        // Publishing writes the whole version, so a column that an update added
        // since has to hold the same in both rows, or the live value is lost.
        $sameAdded = true;
        foreach ($proposal->versions as $position => $version) {
            if ($this->proposals->wasEdited($proposal, $version, $versions[$position], $live[$position])) {
                return ProposalRefusal::VERSION_CHANGED;
            }

            $sameAdded = $sameAdded && $this->proposals->added($proposal, $version[0], $versions[$position]) === $this->proposals->added($proposal, $version[0], $live[$position]);
        }

        return $sameAdded && $this->proposals->liveDigest($proposal->versions, $live, $proposal->columns) === $proposal->liveDigest ? null : ProposalRefusal::LIVE_CHANGED;
    }

    private function named(?ProposalRefusal $cause): string
    {
        return match ($cause) {
            ProposalRefusal::LIVE_CHANGED   => 'the live record changed since the approval',
            ProposalRefusal::REPLACED       => 'the stored proposal was replaced',
            ProposalRefusal::NOT_COMPARABLE => 'the stored proposal cannot be compared any more, for example because the encryption key changed',
            default                         => 'the stored version changed since the approval',
        };
    }

    /**
     * @return array{int, ?StoredProposal} the run's user and its proposal
     */
    private function proposalOf(int $runUid, bool $lock = false): array
    {
        $run = $this->proposals->rows(self::RUNS, [$runUid], $lock)[$runUid] ?? [];

        return [self::toInt($run['be_user'] ?? 0), StoredProposal::fromJson(self::toStr($run['proposal'] ?? ''))];
    }

    /**
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>} the rows of the versions and the live rows under them
     */
    private function rowsOf(?StoredProposal $proposal, bool $lock = false): array
    {
        $versions = $proposal instanceof StoredProposal ? $proposal->versions : [];

        return [$this->proposals->under($versions, 1, $lock), $this->proposals->under($versions, 2, $lock)];
    }

    /**
     * @param array<string, array<int, array<string, mixed>>> $commands
     */
    private function command(array $commands, BackendUserAuthentication $user): void
    {
        $dataHandler = GeneralUtility::makeInstance(ToolDataHandler::class);
        $dataHandler->start([], $commands, $user);
        $dataHandler->process_cmdmap();
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $row
     *
     * @return list<string>
     */
    private function columnsThatDiffer(array $expected, array $row): array
    {
        return array_values(array_filter(
            array_keys(array_diff_key($expected, array_flip(self::KEPT))),
            static fn (string $column): bool => self::toStr($expected[$column] ?? '') !== self::toStr($row[$column] ?? ''),
        ));
    }

    /**
     * @return list<string>
     */
    private function columnsOf(ToolCall $call): array
    {
        $fields = $call->arguments['fields'] ?? array_diff_key($call->arguments, ['uid' => true]);

        return is_array($fields) ? array_values(array_map(strval(...), array_keys($fields))) : [];
    }
}

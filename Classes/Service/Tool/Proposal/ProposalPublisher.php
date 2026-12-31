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

        return $proposal instanceof StoredProposal ? $this->changed($proposal) : ProposalRefusal::REPLACED;
    }

    public function publish(int $runUid, ToolCall $call): ToolResult
    {
        try {
            $transaction = AssignmentScopeTransaction::begin();
        } catch (Throwable) {
            return $this->nothing('no transaction covers the tables of the change');
        }

        ToolChangeCollector::arm();

        try {
            $outcome = $this->publishInside($runUid);
            if (is_array($outcome)) {
                [$proposal, $changed] = $outcome;
                $this->connectionPool->getConnectionForTable(self::RUNS)->update(self::RUNS, ['proposal' => ''], ['uid' => $runUid]);
                $transaction->commit();
                ToolChangeCollector::take(new RecordReference($proposal->table, $proposal->uid));
                $this->proposals->flush($proposal, $transaction->deferred());

                return ToolResult::text(sprintf('Published the approved change of %s [%d]: %s.', $proposal->table, $proposal->uid, implode(', ', $this->columnsOf($call))))
                    ->withWriteTarget(new RecordReference($proposal->table, $proposal->uid), WrittenText::kindOf($proposal->table, $changed), WriteCompleteness::COMPLETE);
            }
        } catch (Throwable $failure) {
            $this->logger->error('Publishing a proposal failed.', ['run' => $runUid, 'exceptionClass' => $failure::class]);
            $outcome = 'publishing failed';
        }

        return $this->takeBack($runUid, $transaction, $outcome);
    }

    /**
     * @return array{StoredProposal, list<string>}|string the proposal and the columns of its record that changed, or why nothing may stay
     */
    private function publishInside(int $runUid): array|string
    {
        [$owner, $proposal] = $this->proposalOf($runUid);
        $cause              = $proposal instanceof StoredProposal ? $this->changed($proposal) : ProposalRefusal::REPLACED;
        if (!$proposal instanceof StoredProposal || $cause instanceof ProposalRefusal) {
            return match ($cause) {
                ProposalRefusal::LIVE_CHANGED => 'the live record changed since the approval',
                ProposalRefusal::REPLACED     => 'the stored proposal was replaced',
                default                       => 'the stored version changed since the approval',
            };
        }

        $user = $this->users->resolve(AiActorContext::backendUser($owner, workspaceId: $proposal->workspace));
        if (!$user instanceof BackendUserAuthentication) {
            return 'TYPO3 refused to publish it for the user of this run';
        }

        [$table, $version, $live] = $proposal->versions[0];
        $before                   = $this->rowsUnder($proposal->versions, 2);
        $wanted                   = $this->rowsUnder($proposal->versions, 1);
        $this->environment->around($user, function () use ($table, $version, $live, $user): void {
            // The version is gone once it is live, so its stage is no change
            // the run lists.
            ToolChangeCollector::arm();
            try {
                $this->command([$table => [$version => ['version' => ['action' => 'setStage', 'stageId' => self::PUBLISH_STAGE]]]], $user);
            } finally {
                ToolChangeCollector::take(null, false);
            }

            // The file references of the record go live with it.
            $this->command([$table => [$live => ['version' => ['action' => 'swap', 'swapWith' => $version]]]], $user);
        });

        if ($this->proposals->stillThere($proposal) !== []) {
            return 'TYPO3 refused to publish it for the user of this run';
        }

        $after   = $this->rowsUnder($proposal->versions, 2);
        $differs = [];
        foreach ($wanted as $position => $row) {
            // A published reference points at the live record, as before.
            $expected = $position === 0 ? $row : ['uid_foreign' => $before[$position]['uid_foreign'] ?? null] + $row;
            $differs  = [...$differs, ...$this->columnsThatDiffer($expected, $after[$position])];
        }

        return $differs === []
            ? [$proposal, $this->columnsThatDiffer($before[0], $after[0])]
            : sprintf('what became live differs from the approved change in %s, for example because of an extension', implode(', ', array_unique($differs)));
    }

    /**
     * What publishing did is undone. On MySQL and MariaDB an extension can end
     * the transaction; then the change is live, and the answer says so.
     */
    private function takeBack(int $runUid, AssignmentScopeTransaction $transaction, string $cause): ToolResult
    {
        try {
            if (!$transaction->isEnded()) {
                $transaction->rollBack();
            }
        } catch (Throwable $failure) {
            $this->logger->error('A published proposal could not be taken back.', ['run' => $runUid, 'exceptionClass' => $failure::class]);
            $proposal = $this->proposalOf($runUid)[1];
            if ($proposal instanceof StoredProposal && $this->proposals->stillThere($proposal) === []) {
                $target = new RecordReference($proposal->table, $proposal->uid);
                ToolChangeCollector::take($target);
                $this->proposals->flush($proposal);

                return ToolResult::text(sprintf('The change of %s is live and differs from what was approved, and TYPO3 could not take it back: %s. Tell the user to check the record.', $target, $cause))
                    ->withWriteTarget($target, WrittenText::kindOf($proposal->table, []), WriteCompleteness::PARTIAL);
            }
        }

        // What was taken back is no change of this call.
        ToolChangeCollector::take(null, false);

        return $this->nothing($cause);
    }

    private function nothing(string $cause): ToolResult
    {
        return ToolResult::error(sprintf('Error: nothing was published and the live record is as it was, because %s.', $cause));
    }

    private function changed(StoredProposal $proposal): ?ProposalRefusal
    {
        $versions = $this->proposals->stillThere($proposal);
        if ($versions === [] || count($versions) !== count($proposal->versions)
            || array_filter($versions, fn (array $version): bool => $this->proposals->digest($version[0], $version[1]) !== $version[3]) !== []) {
            return ProposalRefusal::VERSION_CHANGED;
        }

        return $this->proposals->liveDigest($versions) === $proposal->liveDigest ? null : ProposalRefusal::LIVE_CHANGED;
    }

    /**
     * @return array{int, ?StoredProposal} the run's user and its proposal
     */
    private function proposalOf(int $runUid): array
    {
        $connection = $this->connectionPool->getConnectionForTable(self::RUNS);
        $run        = ProposalStore::hasColumn($connection) ? $connection->select(['be_user', 'proposal'], self::RUNS, ['uid' => $runUid])->fetchAssociative() : false;

        return is_array($run) ? [self::toInt($run['be_user'] ?? 0), StoredProposal::fromJson(self::toStr($run['proposal'] ?? ''))] : [0, null];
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
     * The rows of the versions, or of the live rows under them, in their order.
     *
     * @param list<array{string, int, int, string}> $versions
     *
     * @return list<array<string, mixed>>
     */
    private function rowsUnder(array $versions, int $position): array
    {
        return array_map(function (array $version) use ($position): array {
            $uid = $position === 1 ? $version[1] : $version[2];

            return $this->proposals->rows($version[0], [$uid])[$uid] ?? [];
        }, $versions);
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

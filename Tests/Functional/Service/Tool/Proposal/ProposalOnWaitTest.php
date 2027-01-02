<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool\Proposal;

use Closure;
use Netresearch\NrLlm\Controller\Backend\ToolPlaygroundController;
use Netresearch\NrLlm\Domain\Enum\AgentRunOutcome;
use Netresearch\NrLlm\Domain\Enum\AgentRunStatus;
use Netresearch\NrLlm\Domain\Enum\AgentRunTerminationReason;
use Netresearch\NrLlm\Domain\Enum\PrivacyLevel;
use Netresearch\NrLlm\Domain\Enum\ProposalRefusal;
use Netresearch\NrLlm\Domain\Enum\ServiceAccountScope;
use Netresearch\NrLlm\Domain\Enum\SkillTrustLevel;
use Netresearch\NrLlm\Domain\Enum\ToolDataClass;
use Netresearch\NrLlm\Domain\Enum\TrustZone;
use Netresearch\NrLlm\Domain\Model\CompletionResponse;
use Netresearch\NrLlm\Domain\Model\LlmConfiguration;
use Netresearch\NrLlm\Domain\Model\Skill;
use Netresearch\NrLlm\Domain\Model\Task;
use Netresearch\NrLlm\Domain\Model\UsageStatistics;
use Netresearch\NrLlm\Domain\Repository\LlmConfigurationRepository;
use Netresearch\NrLlm\Domain\ValueObject\AgentRun;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Domain\ValueObject\AssignmentScope;
use Netresearch\NrLlm\Domain\ValueObject\ChatMessage;
use Netresearch\NrLlm\Domain\ValueObject\EditorAction;
use Netresearch\NrLlm\Domain\ValueObject\ScopedPage;
use Netresearch\NrLlm\Domain\ValueObject\SkillPin;
use Netresearch\NrLlm\Domain\ValueObject\SkillToolAllowList;
use Netresearch\NrLlm\Domain\ValueObject\StoredProposal;
use Netresearch\NrLlm\Domain\ValueObject\SuspendedRunState;
use Netresearch\NrLlm\Domain\ValueObject\ToolCall;
use Netresearch\NrLlm\Domain\ValueObject\ToolInvocationDecision;
use Netresearch\NrLlm\Domain\ValueObject\ToolPolicyDecision;
use Netresearch\NrLlm\Exception\RuntimeException;
use Netresearch\NrLlm\Service\Agent\A2a\Protocol\A2aMessage;
use Netresearch\NrLlm\Service\Agent\A2a\Protocol\A2aPart;
use Netresearch\NrLlm\Service\Agent\A2a\Protocol\A2aRole;
use Netresearch\NrLlm\Service\Agent\A2a\Server\A2aSkillProfile;
use Netresearch\NrLlm\Service\Agent\A2a\Server\Handler\A2aRunContext;
use Netresearch\NrLlm\Service\Agent\A2a\Server\Handler\A2aTextDomainHandler;
use Netresearch\NrLlm\Service\Agent\AgentRunExecutor;
use Netresearch\NrLlm\Service\Agent\AgentRunRequest;
use Netresearch\NrLlm\Service\Agent\AgentRunResult;
use Netresearch\NrLlm\Service\Agent\AgentRuntime;
use Netresearch\NrLlm\Service\Agent\AgentRuntimeInterface;
use Netresearch\NrLlm\Service\Agent\ApprovalDecision;
use Netresearch\NrLlm\Service\Agent\DependencyResumeCoordinator;
use Netresearch\NrLlm\Service\Agent\Exception\ProcessRunNeedsSecondApproverException;
use Netresearch\NrLlm\Service\Agent\InputSubmission;
use Netresearch\NrLlm\Service\Agent\PendingPause;
use Netresearch\NrLlm\Service\Agent\Process\ProcessPinProbe;
use Netresearch\NrLlm\Service\Agent\ResumeCoordinator;
use Netresearch\NrLlm\Service\Agent\RunResumeGuardInterface;
use Netresearch\NrLlm\Service\Agent\TaskRunRequestFactory;
use Netresearch\NrLlm\Service\Governance\GovernanceEventRepositoryInterface;
use Netresearch\NrLlm\Service\LlmConfigurationServiceInterface;
use Netresearch\NrLlm\Service\LlmServiceManagerInterface;
use Netresearch\NrLlm\Service\Skill\SkillComposerFactory;
use Netresearch\NrLlm\Service\Skill\SkillPinCheck;
use Netresearch\NrLlm\Service\Skill\SkillVersionDigest;
use Netresearch\NrLlm\Service\Tool\ActingBackendUserResolver;
use Netresearch\NrLlm\Service\Tool\AgentRunHandle;
use Netresearch\NrLlm\Service\Tool\AgentRunPersister;
use Netresearch\NrLlm\Service\Tool\AgentStateCodec;
use Netresearch\NrLlm\Service\Tool\ApprovalPreviewTranslator;
use Netresearch\NrLlm\Service\Tool\Builtin\AskChoiceTool;
use Netresearch\NrLlm\Service\Tool\Builtin\UpdateContentElementTool;
use Netresearch\NrLlm\Service\Tool\Builtin\UpdatePageMetadataTool;
use Netresearch\NrLlm\Service\Tool\EditorActionCatalogue;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalDiscard;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalPublisher;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalRows;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalStore;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalWorkspace;
use Netresearch\NrLlm\Service\Tool\Proposal\RunProposals;
use Netresearch\NrLlm\Service\Tool\ToolAvailabilityServiceInterface;
use Netresearch\NrLlm\Service\Tool\ToolCallPolicyInterface;
use Netresearch\NrLlm\Service\Tool\ToolEffectResolver;
use Netresearch\NrLlm\Service\Tool\ToolInvocationPolicyInterface;
use Netresearch\NrLlm\Service\Tool\ToolLoopService;
use Netresearch\NrLlm\Service\Tool\ToolRegistry;
use Netresearch\NrLlm\Service\Tool\Vision\VisionActionBuilder;
use Netresearch\NrLlm\Service\Tool\WorkerWriteEnvironment;
use Netresearch\NrLlm\Tests\Fixture\AgentRunRepositoryFactory;
use Netresearch\NrLlm\Tests\Fixture\FixedPrivacyPolicy;
use Netresearch\NrLlm\Tests\Functional\AbstractFunctionalTestCase;
use Netresearch\NrLlm\Tests\Unit\Service\Skill\Fixture\FixedSkillRecordLookup;
use Netresearch\NrLlm\Tests\Unit\Service\Skill\Fixture\FixedSkillSourceLookup;
use Netresearch\NrLlm\Tests\Unit\Service\Skill\Fixture\InMemorySkillApprovalRepository;
use Netresearch\NrLlm\Tests\Unit\Service\Tool\Fixtures\FakeTool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\DataHandling\History\RecordHistoryStore;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;

/**
 * A live chat's proposal is stored while its run waits and discarded when the
 * run is decided or ends (ADR-327). A scripted model, the real loop, the real
 * tools and the real store; "nothing left" reads every versioned table.
 */
#[CoversClass(RunProposals::class)]
#[CoversClass(ProposalStore::class)]
#[CoversClass(AgentRunExecutor::class)]
#[CoversClass(AgentRunPersister::class)]
#[CoversClass(ResumeCoordinator::class)]
#[CoversClass(SuspendedRunState::class)]
final class ProposalOnWaitTest extends AbstractFunctionalTestCase
{
    use ProposalFixtureTrait;

    /** @var non-empty-string[] */
    protected array $coreExtensionsToLoad = ['extbase', 'fluid', 'frontend', 'seo', 'workspaces'];

    private const ADMIN = 1;

    private const COLLEAGUE = 3;

    private RecordingProposalStore $store;

    private ProposalPublisher $publisher;

    private AgentRunPersister $persister;

    private LlmConfiguration $configuration;

    private AgentRuntime $runtime;

    private ResumeCoordinator $coordinator;

    private RunProposals $proposals;

    /** @var list<CompletionResponse> */
    private array $responses = [];

    private int $announced = 0;

    /** The transcript of the latest model call. */
    private string $sent = '';

    private bool $processRun = false;

    private ?string $resumeRefusal = null;

    /** Whether the installation has taken the tools away. */
    private bool $withdrawn = false;

    /** @var (Closure(): ToolInvocationDecision)|null what the installation's invocation rules answer */
    private ?Closure $rule = null;

    /** @var (Closure(): void)|null what happens while the model answers */
    private ?Closure $beforeAnswer = null;

    private int $governed = 0;

    private InMemorySkillApprovalRepository $approvals;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importProposalFixture();
        $this->pool->getConnectionForTable('be_users')->insert('be_users', ['uid' => self::COLLEAGUE, 'username' => 'colleague', 'usergroup' => '1', 'db_mountpoints' => '1', 'options' => 3]);
        $this->change('sys_workspace', ['members' => 'be_users_2,be_users_3'], ['uid' => self::WORKSPACE]);
        $this->nameTheWorkspace(self::WORKSPACE);

        $rows            = new ProposalRows($this->pool, $this->getService(CacheManager::class), new NullLogger());
        $environment     = new WorkerWriteEnvironment($this->getService(LanguageServiceFactory::class));
        $this->store     = new RecordingProposalStore(new ProposalStore($this->pool, new ActingBackendUserResolver(), $environment, $rows, new NullLogger(), new ProposalDiscard($this->pool, new ActingBackendUserResolver(), $environment, $rows, new NullLogger())));
        $this->publisher = new ProposalPublisher($this->pool, new ActingBackendUserResolver(), $environment, $rows, new NullLogger());
        $this->persister = new AgentRunPersister(
            AgentRunRepositoryFactory::create($this->pool, $this->getService(AgentStateCodec::class)),
            FixedPrivacyPolicy::filterAt(PrivacyLevel::FULL),
            new NullLogger(),
            proposals: $this->store,
        );
        $this->configuration = new LlmConfiguration();
        $this->configuration->_setProperty('uid', 1);
        $this->configuration->setIsActive(true);
        $this->approvals = new InMemorySkillApprovalRepository();
        $this->wireRuntime();
    }

    protected function tearDown(): void
    {
        ProposalPublishHook::$published = null;
        unset($GLOBALS['LANG'], $GLOBALS['BE_USER']);
        parent::tearDown();
    }

    #[Test]
    public function aLiveChatStoresItsProposalWhenItsRunWaits(): void
    {
        $run = $this->waiting(self::IMAGE);

        self::assertSame(['store'], $this->store->calls);
        self::assertSame(['sys_file_reference:51', 'tt_content:31'], $this->sorted(array_values($this->versions())));
        self::assertTrue($run->holdsProposal);
        self::assertTrue($run->withProcessState(false, '')->withoutSuspendedState()->holdsProposal);
        self::assertTrue($this->stateOf($run)->storesProposal);
        self::assertSame('', $this->stateOf($run)->proposalRefusal);
        self::assertSame('Old 31', $this->header(self::IMAGE));
        self::assertSame(0, $this->announced, 'storing announced a write');
    }

    /**
     * Without a workspace the store is never called, and the stored state is
     * the one a run always had.
     */
    #[Test]
    #[DataProvider('settingsWithoutAWorkspace')]
    public function withoutANamedWorkspaceNothingChanges(int|string|null $setting): void
    {
        $this->nameTheWorkspace($setting);

        $denied = $this->waiting(self::TEXT);
        self::assertSame([], array_intersect(['storesProposal', 'proposalRefusal'], array_keys($this->stateOf($denied)->toArray())));
        $this->responses = [$this->proposal(self::TEXT)];
        self::assertSame(AgentRunOutcome::AWAITING_APPROVAL, $this->decide($denied, false)->outcome);
        self::assertSame(AgentRunOutcome::COMPLETED, $this->decide($denied, true)->outcome);
        self::assertTrue($this->runtime->cancel($this->actor(), $this->waiting(self::IMAGE)->uuid));
        $this->assertDecisionQueueRuns($this->waiting(self::IMAGE), false);

        self::assertSame([], $this->store->calls);
        self::assertSame(self::SECRET, $this->header(self::TEXT));
    }

    /**
     * @return iterable<string, array{int|string|null}>
     */
    public static function settingsWithoutAWorkspace(): iterable
    {
        yield 'not set' => [null];
        yield 'the default' => [0];
        yield 'empty' => [''];
        yield 'no number' => ['x'];
    }

    /**
     * Every caller's own request, made to propose: with the one tool whose
     * proposal is stored, and without the origin that keeps a background run
     * from writing. The live chats are the control.
     *
     * @param Closure(self): AgentRunRequest $request
     */
    #[Test]
    #[DataProvider('callers')]
    public function onlyALiveChatAsksForStoring(Closure $request, int $attempts = 0, bool $queued = false): void
    {
        $made            = $request($this);
        $proposing       = new AgentRunRequest(...array_merge(get_object_vars($made), ['configuration' => $this->configuration, 'allowedToolNames' => ['update_content_element'], 'origin' => '']));
        $this->responses = [$this->proposal(self::TEXT)];
        $result          = $queued ? $this->runtime->runQueued($this->runtime->enqueue($proposing)) : $this->runtime->run($proposing);

        self::assertSame(AgentRunOutcome::AWAITING_APPROVAL, $result?->outcome);
        self::assertCount($attempts, $this->store->calls);
    }

    /**
     * @return iterable<string, array{0: Closure(self): AgentRunRequest, 1?: int, 2?: bool}>
     */
    public static function callers(): iterable
    {
        yield 'playground' => [static fn (self $test): AgentRunRequest => $test->playgroundRequest()];
        yield 'editor action' => [static fn (self $test): AgentRunRequest => $test->editorActionRequest(false)];
        yield 'editor action in the background' => [static fn (self $test): AgentRunRequest => $test->editorActionRequest(true)];
        yield 'task' => [static fn (self $test): AgentRunRequest => $test->taskRequest()];
        yield 'agent-to-agent request' => [static fn (self $test): AgentRunRequest => $test->a2aRequest()];
        yield 'automation without a backend user' => [static fn (self $test): AgentRunRequest => $test->chat(AiActorContext::serviceAccount('automation', [ServiceAccountScope::AGENT_APPROVE]))];
        yield 'run with an assignment scope' => [static fn (self $test): AgentRunRequest => $test->chat($test->actor()->withAssignmentScope(new AssignmentScope([new ScopedPage(2, 0)])))];
        yield 'chat that a worker runs' => [static fn (self $test): AgentRunRequest => $test->chat(), 0, true];
        yield 'live chat' => [static fn (self $test): AgentRunRequest => $test->chat(), 1];
        yield 'live chat with one more message' => [static fn (self $test): AgentRunRequest => $test->chat()->withMessage(ChatMessage::user('and now')), 1];
    }

    /**
     * @param Closure(self): void $arrange
     * @param list<ToolCall>      $calls
     */
    #[Test]
    #[DataProvider('reasonsForNoPreview')]
    public function theWaitingRunKeepsWhyItHasNoPreview(ProposalRefusal $refusal, Closure $arrange, array $calls, int $attempts = 0, ?AiActorContext $actor = null): void
    {
        $arrange($this);
        $before             = $this->versions();
        $this->store->calls = [];
        $this->responses    = [$this->turn($calls)];
        $result             = $this->runtime->run($this->chat($actor));

        self::assertSame(AgentRunOutcome::AWAITING_APPROVAL, $result->outcome);
        self::assertCount($attempts, $this->store->calls);
        self::assertSame($before, $this->versions());
        $run = $this->runOf($result);
        self::assertFalse($run->holdsProposal);
        self::assertSame($refusal->value, $this->stateOf($run)->proposalRefusal);
        self::assertSame($refusal->value, $result->suspendedState?->proposalRefusal);

        // Without a preview the approval runs the tool, without asking again.
        self::assertSame(AgentRunOutcome::COMPLETED, $this->decide($run, true)->outcome);
    }

    /**
     * @return iterable<string, array{0: ProposalRefusal, 1: Closure(self): void, 2: list<ToolCall>, 3?: int, 4?: AiActorContext}>
     */
    public static function reasonsForNoPreview(): iterable
    {
        $nothing = static fn (): null => null;
        $text    = self::change30();

        yield 'a chat in a workspace' => [ProposalRefusal::NOT_LIVE, $nothing, [$text], 0, AiActorContext::backendUser(self::EDITOR, workspaceId: self::WORKSPACE)];
        yield 'a workspace nobody recorded' => [ProposalRefusal::NOT_LIVE, $nothing, [$text], 0, AiActorContext::backendUser(self::EDITOR)];
        yield 'a run bound to an assignment' => [ProposalRefusal::ASSIGNMENT_SCOPE, $nothing, [$text], 0, AiActorContext::backendUser(self::EDITOR, workspaceId: 0)->withAssignmentScope(new AssignmentScope([new ScopedPage(2, 0)]))];
        yield 'two writes in one turn' => [ProposalRefusal::SEVERAL_CALLS, $nothing, [$text, new ToolCall('c2', 'update_page_metadata', ['uid' => 1, 'title' => self::SECRET])]];
        yield 'a record that is not there' => [ProposalRefusal::RECORD, $nothing, [new ToolCall('c1', 'update_content_element', ['uid' => 999, 'fields' => ['header' => self::SECRET]])], 1];
        yield 'the page holds the proposal of a colleague' => [ProposalRefusal::PAGE_OCCUPIED, static function (self $test): void {
            $test->waiting(self::IMAGE, $test->actor(self::COLLEAGUE));
        }, [$text], 1];
        yield 'the page holds an own proposal whose decision a worker has' => [ProposalRefusal::PAGE_OCCUPIED, static function (self $test): void {
            $test->storeDecision($test->waiting(self::IMAGE), true);
        }, [$text], 1];
        yield 'the workspace is gone' => [ProposalRefusal::WORKSPACE, static function (self $test): void {
            $test->change('sys_workspace', ['deleted' => 1], ['uid' => self::WORKSPACE]);
        }, [$text], 1];
    }

    /**
     * Storing runs the call before anybody decided, so every gate that a
     * decided call passes is asked first, and nothing of it is recorded.
     *
     * @param Closure(self): void $arrange
     */
    #[Test]
    #[DataProvider('gates')]
    public function aCallThatAResumeWouldRefuseIsNeverStored(Closure $arrange): void
    {
        $arrange($this);
        $run = $this->waiting(self::IMAGE);

        self::assertSame(ProposalRefusal::CALL_REFUSED->value, $this->stateOf($run)->proposalRefusal);
        self::assertSame([], $this->store->calls);
        self::assertSame(0, $this->governed, 'the question was recorded as a refused call');
        self::assertSame([], $this->versions());
    }

    /**
     * @return iterable<string, array{Closure(self): void}>
     */
    public static function gates(): iterable
    {
        yield 'the tool is taken away' => [static function (self $test): void {
            $test->beforeAnswer = static function () use ($test): void {
                $test->withdrawn = true;
            };
        }];
        yield 'an invocation rule refuses' => [static function (self $test): void {
            $test->rule = static fn (): ToolInvocationDecision => ToolInvocationDecision::deny('not_now');
        }];
        yield 'an invocation rule breaks' => [static function (self $test): void {
            $test->rule = static fn (): never => throw new RuntimeException('broken', 1799990003);
        }];
        yield 'the configuration requires an assignment' => [static function (self $test): void {
            $test->configuration->setRequireAssignmentScope(true);
        }];
        yield 'the segment lost its claim' => [static function (self $test): void {
            $test->rule = static function () use ($test): ToolInvocationDecision {
                $test->change('tx_nrllm_agentrun', ['claimed_by' => 'another worker'], ['status' => 'running']);

                return ToolInvocationDecision::allow();
            };
        }];
    }

    /**
     * What the run knows is part of the gate: a history with a hole in it and
     * an instruction that was withdrawn while the model answered.
     *
     * @param Closure(self): array<string, mixed> $stored what the stored state holds
     */
    #[Test]
    #[DataProvider('statesThatDoNotStore')]
    public function aResumedRunWhoseStateFailsAGateStoresNothing(Closure $stored): void
    {
        $this->nameTheWorkspace(0);
        $run = $this->waiting(self::TEXT);
        $this->nameTheWorkspace(self::WORKSPACE);
        $this->changeState($run, ['storesProposal' => true, 'proposalRefusal' => ProposalRefusal::WORKSPACE->value] + $stored($this));

        $this->responses = [$this->proposal(self::IMAGE)];
        self::assertSame(AgentRunOutcome::AWAITING_APPROVAL, $this->decide($run, false)->outcome);
        self::assertSame(ProposalRefusal::CALL_REFUSED->value, $this->stateOf($this->reread($run))->proposalRefusal);
        self::assertSame([], $this->store->calls);
    }

    /**
     * @return iterable<string, array{Closure(self): array<string, mixed>}>
     */
    public static function statesThatDoNotStore(): iterable
    {
        yield 'the history is incomplete' => [static fn (): array => ['invocationHistory' => ['entries' => [], 'complete' => false]]];
        yield 'an instruction is withdrawn' => [static function (self $test): array {
            $pin                = $test->approvedPin();
            $test->beforeAnswer = static function () use ($test, $pin): void {
                $test->approvals->revoke($pin->skillUid, $pin->versionDigest, 1);
            };

            return ['skillPins' => [$pin->toArray()]];
        }];
    }

    /**
     * @param array<string, mixed>      $changes to the state of a turn that is stored
     * @param (Closure(int): bool)|null $gate
     */
    #[Test]
    #[DataProvider('marksOfARefusedCall')]
    public function aCallTheRunMarkedIsNotStored(array $changes, ?Closure $gate, ?ProposalRefusal $refusal): void
    {
        $preview = ['index' => 0, 'tool' => 'update_content_element', 'lines' => ['x'], 'failed' => false];
        $state   = SuspendedRunState::fromArray($changes + [
            'pendingCalls'      => [self::change30()->toArray()],
            'callPreviews'      => [$preview],
            'initiatingActor'   => $this->actor()->toArray(),
            'initiatingRunUuid' => 'run',
        ]);
        $this->pool->getConnectionForTable('tx_nrllm_agentrun')->insert('tx_nrllm_agentrun', ['uid' => 7, 'uuid' => 'run', 'status' => 'running', 'be_user' => self::EDITOR]);
        $handle                 = new AgentRunHandle(7, 'run');
        $handle->storesProposal = true;

        self::assertSame($refusal->value ?? '', $this->proposals->stateToWaitWith($handle, $state, true, $gate)->proposalRefusal);
        self::assertCount($refusal instanceof ProposalRefusal ? 0 : 1, $this->store->calls);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, (Closure(int): bool)|null, ?ProposalRefusal}>
     */
    public static function marksOfARefusedCall(): iterable
    {
        $open    = static fn (int $index): bool => true;
        $preview = ['index' => 0, 'tool' => 'update_content_element', 'lines' => ['x'], 'failed' => false];

        yield 'nothing speaks against it' => [[], $open, null];
        yield 'the run was not offered the tool' => [['unofferedCallIndexes' => [0]], $open, ProposalRefusal::CALL_REFUSED];
        yield 'a rule refused it on the card' => [['callPreviews' => [['refused' => true] + $preview]], $open, ProposalRefusal::CALL_REFUSED];
        yield 'its tool refused it on the card' => [['callPreviews' => [['refusedByTool' => true] + $preview]], $open, ProposalRefusal::CALL_REFUSED];
        yield 'its preview failed' => [['callPreviews' => [['failed' => true] + $preview]], $open, ProposalRefusal::CALL_REFUSED];
        yield 'it has no preview' => [['callPreviews' => []], $open, ProposalRefusal::CALL_REFUSED];
        yield 'nobody can ask the gates' => [[], null, ProposalRefusal::CALL_REFUSED];
        yield 'the gates say no' => [[], static fn (int $index): bool => false, ProposalRefusal::CALL_REFUSED];
        yield 'the gates break' => [[], static fn (int $index): never => throw new RuntimeException('broken', 1799990004), ProposalRefusal::CALL_REFUSED];
    }

    /**
     * Storing is a write of this segment, fenced like every other: a run that
     * is reaped in the middle is not started again.
     */
    #[Test]
    public function storingIsFencedAndTheWaitingRunIsNot(): void
    {
        $fence                     = '';
        $this->store->afterStoring = function (int $uid) use (&$fence): void {
            $fence = $this->value('tx_nrllm_agentrun', 'pending_effect', ['uid' => $uid]);
        };
        $run = $this->waiting(self::TEXT);

        self::assertNotSame('', $fence);
        self::assertSame('', $run->pendingEffect);
    }

    /**
     * One waiting proposal per page. The older card asks again instead of
     * writing, because the proposal behind it is gone.
     */
    #[Test]
    public function anOlderProposalOfTheSameUserOnThePageIsReplacedAndItsCardAsksAgain(): void
    {
        $older = $this->waiting(self::TEXT);
        $newer = $this->waiting(self::IMAGE);

        self::assertSame(['sys_file_reference:51', 'tt_content:31'], $this->sorted(array_values($this->versions())));
        self::assertFalse($this->reread($older)->holdsProposal);
        self::assertTrue($this->reread($newer)->holdsProposal);

        $again = $this->decide($older, true);
        self::assertSame(AgentRunOutcome::AWAITING_APPROVAL, $again->outcome);
        self::assertSame('Old 30', $this->header(self::TEXT));
        self::assertSame([0], $this->stateOf($this->reread($older))->staleCallIndexes);
        self::assertSame(ProposalRefusal::REPLACED->value, $this->stateOf($this->reread($older))->proposalLost);
        self::assertSame(['tt_content:30'], array_values($this->versions()));

        self::assertSame(AgentRunOutcome::COMPLETED, $this->decide($older, true)->outcome);
        self::assertSame(self::SECRET, $this->header(self::TEXT));
        self::assertSame([], $this->versions());
    }

    #[Test]
    public function aReplacedProposalAsksAgainOnceWhenTheSettingIsSwitchedOff(): void
    {
        $older = $this->waiting(self::TEXT);
        $this->waiting(self::IMAGE);
        $this->nameTheWorkspace(0);

        self::assertSame(AgentRunOutcome::AWAITING_APPROVAL, $this->decide($older, true)->outcome);
        self::assertSame(AgentRunOutcome::COMPLETED, $this->decide($older, true)->outcome);
    }

    /**
     * A replaced proposal is no way around the checks of a resume: what ends
     * or refuses a run today does so before its card is shown again.
     *
     * @param Closure(self, AgentRun): void $arrange
     */
    #[Test]
    #[DataProvider('reasonsNotToAskAgain')]
    public function aReplacedProposalAsksAgainOnlyWhenTheCallCouldStillRun(Closure $arrange, AgentRunOutcome $outcome): void
    {
        $older = $this->waiting(self::TEXT);
        $this->waiting(self::IMAGE);
        $arrange($this, $older);

        self::assertSame($outcome, $this->decide($older, true)->outcome);
        self::assertNotSame(AgentRunStatus::WAITING_FOR_APPROVAL, $this->reread($older)->statusEnum());
        self::assertSame('Old 30', $this->header(self::TEXT));
    }

    /**
     * @return iterable<string, array{Closure(self, AgentRun): void, AgentRunOutcome}>
     */
    public static function reasonsNotToAskAgain(): iterable
    {
        yield 'its process pin is lost' => [static function (self $test, AgentRun $older): void {
            $pin = $test->approvedPin();
            $test->changeState($older, ['skillPins' => [$pin->toArray()]]);
            $test->approvals->revoke($pin->skillUid, $pin->versionDigest, 1);
        }, AgentRunOutcome::FAILED];
        yield 'its tool is taken away' => [static function (self $test): void {
            $test->withdrawn = true;
        }, AgentRunOutcome::COMPLETED];
        yield 'an invocation rule refuses by now' => [static function (self $test): void {
            $test->rule = static fn (): ToolInvocationDecision => ToolInvocationDecision::deny('not_now');
        }, AgentRunOutcome::COMPLETED];
    }

    #[Test]
    public function aReplacedProposalCanBeRefusedAtOnce(): void
    {
        $older = $this->waiting(self::TEXT);
        $this->waiting(self::IMAGE);

        self::assertSame(AgentRunOutcome::COMPLETED, $this->decide($older, false)->outcome);
        self::assertSame('Old 30', $this->header(self::TEXT));
    }

    #[Test]
    public function anOwnProposalOnAnotherPageStays(): void
    {
        $this->responses = [$this->turn([new ToolCall('c1', 'update_page_metadata', ['uid' => 1, 'title' => self::SECRET])])];
        $this->runtime->run($this->chat());
        $this->waiting(self::TEXT);
        $this->waiting(self::TRANSLATION);

        self::assertSame(['pages:1', 'tt_content:33'], $this->sorted(array_values($this->versions())));
    }

    /**
     * A person's version beside the older proposal keeps the page occupied, so
     * the older proposal is not given up for nothing.
     */
    #[Test]
    public function anOlderProposalStaysWhenThePageIsOccupiedAnyway(): void
    {
        $older = $this->waiting(self::TEXT);
        $this->writeInTheWorkspace(self::TRANSLATION);

        $newer = $this->waiting(self::IMAGE);

        self::assertSame(ProposalRefusal::PAGE_OCCUPIED->value, $this->stateOf($newer)->proposalRefusal);
        self::assertTrue($this->reread($older)->holdsProposal);
        self::assertContains('tt_content:30', $this->versions());
    }

    /**
     * @param Closure(self, AgentRun): void $end
     */
    #[Test]
    #[DataProvider('ends')]
    public function everyEndOfARunDiscards(Closure $end, AgentRunStatus $status): void
    {
        $run  = $this->waiting(self::IMAGE_AND_TRANSLATION);
        $live = $this->header(self::IMAGE_AND_TRANSLATION);
        self::assertNotSame([], $this->versions());

        $end($this, $run);

        self::assertSame($status, $this->reread($run)->statusEnum());
        self::assertSame([], $this->versions());
        self::assertSame('', $this->value('tx_nrllm_agentrun', 'proposal', ['uid' => $run->uid]));
        self::assertSame($live, $this->header(self::IMAGE_AND_TRANSLATION));
    }

    /**
     * @return iterable<string, array{Closure(self, AgentRun): void, AgentRunStatus}>
     */
    public static function ends(): iterable
    {
        yield 'the user refuses' => [static function (self $test, AgentRun $run): void {
            $test->decide($run, false);
        }, AgentRunStatus::COMPLETED];
        yield 'the second approver refuses' => [static function (self $test, AgentRun $run): void {
            $test->configuration->setRequireSecondApprover(true);
            $test->decide($run, false, AiActorContext::backendUser(self::ADMIN, true, workspaceId: 0));
        }, AgentRunStatus::COMPLETED];
        yield 'a decision queue carries the refusal out' => [static fn (self $test, AgentRun $run) => $test->assertDecisionQueueRuns($run, false), AgentRunStatus::COMPLETED];
        yield 'a decision queue gives the run up' => [static function (self $test, AgentRun $run): void {
            $test->storeDecision($run, true);
            self::assertSame(AgentRunOutcome::FAILED, $test->coordinator->failStored($run->uuid, 'worker', new RuntimeException('no identity', 1799990001))?->outcome);
        }, AgentRunStatus::FAILED];
        yield 'the run is cancelled' => [static fn (self $test, AgentRun $run) => self::assertTrue($test->runtime->cancel($test->actor(), $run->uuid)), AgentRunStatus::CANCELLED];
        yield 'the user writes on' => [static fn (self $test, AgentRun $run) => self::assertTrue($test->runtime->cancelIfWaiting($test->actor(), $run->uuid)->cancelled), AgentRunStatus::CANCELLED];
        yield 'a process that needs a second approver stops' => [static function (self $test, AgentRun $run): void {
            $test->processRun = true;
            $test->configuration->setRequireSecondApprover(true);
            try {
                $test->decide($run, true);
                self::fail('The process went on.');
            } catch (ProcessRunNeedsSecondApproverException) {
                // Expected: the caller reads the status and the versions.
            }
        }, AgentRunStatus::FAILED];
        yield 'the run fails when it resumes' => [static function (self $test, AgentRun $run): void {
            $test->resumeRefusal = 'not now';
            self::assertSame(AgentRunOutcome::FAILED, $test->decide($run, true)->outcome);
        }, AgentRunStatus::FAILED];
        yield 'the lease runs out' => [static function (self $test, AgentRun $run): void {
            $test->change('tx_nrllm_agentrun', ['status' => 'running', 'claimed_by' => 'gone', 'lease_expires' => 1], ['uid' => $run->uid]);
            self::assertTrue($test->persister->settleDeadLetteredStale($test->reread($run), time(), AgentRunTerminationReason::RETRIES_EXHAUSTED));
        }, AgentRunStatus::FAILED];
        // An earlier discard failed, so the run still has its versions when it waits for a remote agent.
        yield 'it is cancelled while it waits for a remote agent' => [static function (self $test, AgentRun $run): void {
            $test->change('tx_nrllm_agentrun', ['status' => 'waiting_for_dependency'], ['uid' => $run->uid]);
            self::assertTrue($test->persister->cancelWaitingForDependency($test->reread($run)));
        }, AgentRunStatus::CANCELLED];
        yield 'its wait for a remote agent cannot be read' => [static function (self $test, AgentRun $run): void {
            $test->change('tx_nrllm_agentrun', ['status' => 'waiting_for_dependency'], ['uid' => $run->uid]);
            self::assertTrue($test->getService(DependencyResumeCoordinator::class)->failUnreadable($test->reread($run), 'unreadable'));
        }, AgentRunStatus::FAILED];
    }

    /**
     * The retention ends a waiting run and a finished one whose proposal an
     * earlier discard left behind.
     */
    #[Test]
    #[DataProvider('expiries')]
    public function theRetentionDiscardsBeforeItDeletes(bool $refusedBefore): void
    {
        $run = $this->waiting(self::IMAGE_AND_TRANSLATION);
        if ($refusedBefore) {
            $this->store->cannotDiscard = true;
            $this->decide($run, false);
        }

        self::assertTrue($this->reread($run)->holdsProposal);
        $this->change('tx_nrllm_agentrun', ['crdate' => 1], ['uid' => $run->uid]);
        $this->purge();

        self::assertNull($this->persister->findRun($run->uuid));
        self::assertSame([], $this->versions());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function expiries(): iterable
    {
        yield 'a waiting run' => [false];
        yield 'a finished run' => [true];
    }

    /**
     * The run ends once more after the refusal, and the clean-up command comes
     * after that: a discard that fails is tried again, and the refusal stands.
     */
    #[Test]
    public function aRefusalStandsWhenDiscardingFails(): void
    {
        $run                        = $this->waiting(self::IMAGE);
        $this->store->calls         = [];
        $this->store->cannotDiscard = true;

        self::assertSame(AgentRunOutcome::COMPLETED, $this->decide($run, false)->outcome);
        self::assertSame(['discard', 'discard'], $this->store->calls);
        self::assertSame('Old 31', $this->header(self::IMAGE));
        self::assertTrue($this->reread($run)->holdsProposal);

        $this->reap();
        self::assertSame([], $this->versions());
        self::assertFalse($this->reread($run)->holdsProposal);
    }

    /**
     * The approval makes the stored version live. The tool does not run again,
     * the run's user is the one who publishes, and the write is announced and
     * recorded as before.
     *
     * @param Closure(self, AgentRun): ?AgentRunResult $approve
     */
    #[Test]
    #[DataProvider('approvals')]
    public function anApprovalPublishesTheStoredVersion(Closure $approve): void
    {
        $run                = $this->waiting(self::IMAGE);
        $this->store->calls = [];

        self::assertSame(AgentRunOutcome::COMPLETED, $approve($this, $run)?->outcome);
        self::assertSame(self::SECRET, $this->header(self::IMAGE));
        self::assertSame([], $this->versions());
        self::assertFalse($this->reread($run)->holdsProposal);
        self::assertNotContains('store', $this->store->calls);
        self::assertSame([[RecordHistoryStore::ACTION_PUBLISH, self::EDITOR]], $this->liveHistoryOf(self::IMAGE));
        self::assertGreaterThan(0, $this->announced, 'the write is announced as before');
    }

    /**
     * @return iterable<string, array{Closure(self, AgentRun): ?AgentRunResult}>
     */
    public static function approvals(): iterable
    {
        yield 'by the user' => [static fn (self $test, AgentRun $run): AgentRunResult => $test->decide($run, true)];
        yield 'by a second approver' => [static function (self $test, AgentRun $run): AgentRunResult {
            $test->configuration->setRequireSecondApprover(true);

            return $test->decide($run, true, AiActorContext::backendUser(self::ADMIN, true, workspaceId: 0));
        }];
        yield 'through the decision queue' => [static function (self $test, AgentRun $run): ?AgentRunResult {
            $test->storeDecision($run, true);

            return $test->runtime->runQueued($run->uuid);
        }];
        yield 'after the setting was switched off' => [static function (self $test, AgentRun $run): AgentRunResult {
            $test->nameTheWorkspace(0);

            return $test->decide($run, true);
        }];
        yield 'after another workspace was named' => [static function (self $test, AgentRun $run): AgentRunResult {
            $test->nameTheWorkspace(99);

            return $test->decide($run, true);
        }];
    }

    /**
     * An editor changed the live record in a column nobody proposed. The card
     * comes back with a proposal that holds the edit.
     */
    #[Test]
    public function aLiveEditShowsTheCardAgainWithANewProposal(): void
    {
        $run = $this->waiting(self::IMAGE);
        $this->change('tt_content', ['imagewidth' => 77], ['uid' => self::IMAGE]);

        self::assertSame(AgentRunOutcome::AWAITING_APPROVAL, $this->decide($run, true)->outcome);
        $again = $this->stateOf($this->reread($run));
        self::assertSame(ProposalRefusal::LIVE_CHANGED->value, $again->proposalLost);
        self::assertSame('', $again->proposalRefusal);
        self::assertSame([0], $again->staleCallIndexes);
        self::assertSame('Old 31', $this->header(self::IMAGE));
        self::assertSame(['sys_file_reference:51', 'tt_content:31'], $this->sorted(array_values($this->versions())));

        self::assertSame(AgentRunOutcome::COMPLETED, $this->decide($run, true)->outcome);
        self::assertSame(self::SECRET, $this->header(self::IMAGE));
        self::assertSame('77', $this->value('tt_content', 'imagewidth', ['uid' => self::IMAGE]));
    }

    /**
     * A member of the workspace changed the stored version. It is theirs now:
     * it stays, the card comes back without a preview, and approving that card
     * runs the tool.
     */
    #[Test]
    public function aVersionAPersonChangedStaysAndTheCallRunsAsWithoutAProposal(): void
    {
        $run = $this->waiting(self::TEXT);
        $this->change('tt_content', ['subheader' => 'By a member'], ['t3ver_oid' => self::TEXT]);
        $versions = $this->versions();

        self::assertSame(AgentRunOutcome::AWAITING_APPROVAL, $this->decide($run, true)->outcome);
        $again = $this->stateOf($this->reread($run));
        self::assertSame(ProposalRefusal::VERSION_CHANGED->value, $again->proposalLost);
        self::assertSame(ProposalRefusal::PAGE_OCCUPIED->value, $again->proposalRefusal);
        self::assertSame('Old 30', $this->header(self::TEXT));

        self::assertSame(AgentRunOutcome::COMPLETED, $this->decide($run, true)->outcome);
        self::assertSame(self::SECRET, $this->header(self::TEXT));
        self::assertSame('Sub', $this->value('tt_content', 'subheader', ['uid' => self::TEXT]));
        self::assertSame($versions, $this->versions());
    }

    /**
     * Nobody can say any more whether the stored proposal is what was shown. The
     * card comes back without a preview, and approving that card runs the tool.
     */
    #[Test]
    public function aProposalThatCannotBeComparedShowsTheCardAgain(): void
    {
        $run      = $this->waiting(self::TEXT);
        $versions = $this->versions();
        $this->configure('TYPO3_CONF_VARS', ['SYS' => ['encryptionKey' => 'another key']]);

        self::assertSame(AgentRunOutcome::AWAITING_APPROVAL, $this->decide($run, true)->outcome);
        $again = $this->stateOf($this->reread($run));
        self::assertSame(ProposalRefusal::NOT_COMPARABLE->value, $again->proposalLost);
        self::assertSame(ProposalRefusal::PAGE_OCCUPIED->value, $again->proposalRefusal);
        self::assertSame('Old 30', $this->header(self::TEXT));

        self::assertSame(AgentRunOutcome::COMPLETED, $this->decide($run, true)->outcome);
        self::assertSame(self::SECRET, $this->header(self::TEXT));
        self::assertSame($versions, $this->versions());
    }

    /**
     * The end of the run has nothing left to discard after the refusal did.
     */
    #[Test]
    public function aRefusalDiscardsOnce(): void
    {
        $run                = $this->waiting(self::TEXT);
        $this->store->calls = [];

        self::assertSame(AgentRunOutcome::COMPLETED, $this->decide($run, false)->outcome);
        self::assertSame(['discard'], $this->store->calls);
    }

    /**
     * Publishing that fails is the result of the call. Nothing is live, and
     * the end of the run discards.
     */
    #[Test]
    public function aPublicationThatIsTakenBackEndsWithTheRun(): void
    {
        $this->configure('TYPO3_CONF_VARS', ['SC_OPTIONS' => ['t3lib/class.t3lib_tcemain.php' => ['processCmdmapClass' => ['proposal_test' => ProposalPublishHook::class]]]]);
        $run                            = $this->waiting(self::IMAGE);
        ProposalPublishHook::$published = fn () => $this->change('tt_content', ['subheader' => 'By a hook'], ['uid' => self::IMAGE]);

        self::assertSame(AgentRunOutcome::COMPLETED, $this->decide($run, true)->outcome);
        self::assertSame('Old 31', $this->header(self::IMAGE));
        self::assertSame('Sub', $this->value('tt_content', 'subheader', ['uid' => self::IMAGE]));
        self::assertSame(0, $this->announced);
        self::assertSame([], $this->versions());
    }

    /**
     * Only the approved call publishes. A read of the same turn runs as ever.
     */
    #[Test]
    public function aReadBesideTheProposalRunsItself(): void
    {
        $this->responses = [$this->turn([new ToolCall('r1', 'read_page', []), new ToolCall('c1', 'update_content_element', ['uid' => self::TEXT, 'fields' => ['header' => self::SECRET]])])];
        $run             = $this->runOf($this->runtime->run($this->chat()));
        self::assertTrue($run->holdsProposal);

        self::assertSame(AgentRunOutcome::COMPLETED, $this->decide($run, true)->outcome);
        self::assertStringContainsString('PAGE CONTENT', $this->sent);
        self::assertStringContainsString('Published the approved change', $this->sent);
        self::assertSame(self::SECRET, $this->header(self::TEXT));
    }

    /**
     * Versions an earlier discard left go before a call without a proposal
     * writes live.
     */
    #[Test]
    public function whatAnEarlierDiscardLeftGoesBeforeALiveWrite(): void
    {
        $run                        = $this->waiting(self::TEXT);
        $this->store->cannotDiscard = true;
        $this->responses            = [$this->turn([self::change30(), new ToolCall('c2', 'update_page_metadata', ['uid' => 1, 'title' => self::SECRET])])];
        self::assertSame(AgentRunOutcome::AWAITING_APPROVAL, $this->decide($run, false)->outcome);
        self::assertTrue($this->reread($run)->holdsProposal);

        $this->store->cannotDiscard    = false;
        $live                          = '';
        $this->store->beforeDiscarding = function () use (&$live): void {
            $live = $live ?: $this->header(self::TEXT);
        };
        self::assertSame(AgentRunOutcome::COMPLETED, $this->decide($run, true)->outcome);
        self::assertSame('Old 30', $live);
        self::assertSame([], $this->versions());
    }

    /**
     * The gates of a resume come before the publication.
     */
    #[Test]
    public function aCallThatIsNotPermittedAnyMoreIsNotPublished(): void
    {
        $run        = $this->waiting(self::TEXT);
        $this->rule = static fn (): ToolInvocationDecision => ToolInvocationDecision::deny('not_now');

        self::assertSame(AgentRunOutcome::COMPLETED, $this->decide($run, true)->outcome);
        self::assertSame('Old 30', $this->header(self::TEXT));
        self::assertSame([], $this->versions());
    }

    /**
     * A run whose approved call was refused may wait again, for a question.
     * It then holds no proposal any more.
     */
    #[Test]
    public function aRunThatWaitsForSomethingElseHoldsNoProposal(): void
    {
        $run             = $this->waiting(self::TEXT);
        $this->rule      = static fn (): ToolInvocationDecision => ToolInvocationDecision::deny('not_now');
        $this->responses = [$this->turn([new ToolCall('q1', 'ask_choice', ['question' => 'A or B?', 'options' => ['A', 'B']])])];

        self::assertSame(AgentRunOutcome::AWAITING_INPUT, $this->decide($run, true)->outcome);
        self::assertSame([], $this->versions());
        self::assertFalse($this->reread($run)->holdsProposal);
    }

    /**
     * The model proposes again after a refusal, and after an answer to a
     * question: the run still belongs to the chat that asked for storing.
     */
    #[Test]
    public function aResumedRunGoesOnStoring(): void
    {
        $this->responses = [$this->turn([new ToolCall('q1', 'ask_choice', ['question' => 'A or B?', 'options' => ['A', 'B']])])];
        $asking          = $this->runtime->run($this->chat());
        self::assertSame(AgentRunOutcome::AWAITING_INPUT, $asking->outcome);
        self::assertSame([], $this->store->calls);
        self::assertSame('', $asking->suspendedState?->proposalRefusal);
        $pause = $this->runtime->pendingPause($this->actor(), $asking->runUuid);
        self::assertInstanceOf(PendingPause::class, $pause);

        $this->responses = [$this->proposal(self::TEXT)];
        $this->runtime->submitInput($this->actor(), $asking->runUuid, new InputSubmission(['answer' => 'A'], self::EDITOR, $pause->turnDigest));
        self::assertSame(['tt_content:30'], array_values($this->versions()));

        $this->responses = [$this->proposal(self::TRANSLATION)];
        self::assertSame(AgentRunOutcome::AWAITING_APPROVAL, $this->decide($this->runOf($asking), false)->outcome);
        self::assertSame(['tt_content:33'], array_values($this->versions()));
    }

    /**
     * The column names one proposal, so a new one may not take the place of
     * one whose versions are still there.
     */
    #[Test]
    public function aRunNeverForgetsVersionsAnEarlierDiscardLeft(): void
    {
        $run                        = $this->waiting(self::TEXT);
        $this->store->cannotDiscard = true;
        $this->responses            = [$this->turn([new ToolCall('c2', 'update_page_metadata', ['uid' => 1, 'title' => self::SECRET])])];
        self::assertSame(AgentRunOutcome::AWAITING_APPROVAL, $this->decide($run, false)->outcome);

        self::assertSame(['pages:1'], array_values($this->versions()));
        self::assertSame(1, StoredProposal::fromJson($this->value('tx_nrllm_agentrun', 'proposal', ['uid' => $run->uid]))?->page);
    }

    /**
     * Somebody cancels the run while its proposal is being stored: it cannot
     * wait any more, and nobody else would discard.
     */
    #[Test]
    public function aRunCancelledWhileStoringLeavesNothing(): void
    {
        $this->store->afterStoring = fn (int $uid) => $this->change('tx_nrllm_agentrun', ['status' => 'cancelled'], ['uid' => $uid]);
        $this->responses           = [$this->proposal(self::IMAGE)];

        self::assertSame(AgentRunOutcome::SUSPEND_FAILED, $this->runtime->run($this->chat())->outcome);
        self::assertSame(['store', 'discard'], $this->store->calls);
        self::assertSame([], $this->versions());
    }

    #[Test]
    public function aStoreThatBreaksLeavesTheRunWaitingWithoutAPreview(): void
    {
        $this->store->afterStoring = static fn (): never => throw new RuntimeException(self::SECRET, 1799990002);
        $run                       = $this->waiting(self::IMAGE);
        self::assertSame(ProposalRefusal::FAILED->value, $this->stateOf($run)->proposalRefusal);

        $this->store->afterStoring = null;
        $this->decide($run, false);
        self::assertSame([], $this->versions());
    }

    /**
     * Core lets nobody publish from a deleted workspace, so nothing goes live.
     */
    #[Test]
    public function aProposalWhoseWorkspaceWasDeletedDoesNotGoLive(): void
    {
        $run      = $this->waiting(self::IMAGE);
        $versions = $this->versions();
        $this->nameTheWorkspace(0);
        $this->change('sys_workspace', ['deleted' => 1], ['uid' => self::WORKSPACE]);

        self::assertSame(AgentRunOutcome::COMPLETED, $this->decide($run, true)->outcome);
        self::assertSame('Old 31', $this->header(self::IMAGE));
        self::assertSame($versions, $this->versions());
    }

    /**
     * The filled column decides, not the setting.
     */
    #[Test]
    public function aProposalIsDiscardedAfterTheSettingWasSwitchedOff(): void
    {
        $run = $this->waiting(self::IMAGE);
        $this->nameTheWorkspace(0);
        $this->decide($run, false);

        self::assertSame([], $this->versions());
    }

    #[Test]
    public function theContainerWiresBothSides(): void
    {
        self::assertInstanceOf(RunProposals::class, (new ReflectionProperty(AgentRunExecutor::class, 'proposals'))->getValue($this->getService(AgentRunExecutor::class)));
        self::assertInstanceOf(ProposalStore::class, (new ReflectionProperty(AgentRunPersister::class, 'proposals'))->getValue($this->getService(AgentRunPersister::class)));
        self::assertInstanceOf(ProposalPublisher::class, (new ReflectionProperty(ToolLoopService::class, 'proposals'))->getValue($this->getService(ToolLoopService::class)));
    }

    private function nameTheWorkspace(int|string|null $workspace): void
    {
        $this->configure('TYPO3_CONF_VARS', ['EXTENSIONS' => ['nr_llm' => ['tools' => ['proposalWorkspace' => $workspace]]]]);
    }

    private function actor(int $uid = self::EDITOR): AiActorContext
    {
        return AiActorContext::backendUser($uid, workspaceId: 0);
    }

    private function chat(?AiActorContext $actor = null): AgentRunRequest
    {
        return new AgentRunRequest($this->configuration, [['role' => 'user', 'content' => 'go']], $actor ?? $this->actor(), allowedToolNames: ['update_content_element', 'update_page_metadata', 'ask_choice', 'read_page'], storesProposal: true);
    }

    private function waiting(int $element, ?AiActorContext $actor = null): AgentRun
    {
        $this->responses = [$this->proposal($element)];
        $result          = $this->runtime->run($this->chat($actor));
        self::assertSame(AgentRunOutcome::AWAITING_APPROVAL, $result->outcome);

        return $this->runOf($result);
    }

    private function decide(AgentRun $run, bool $approved, ?AiActorContext $actor = null): AgentRunResult
    {
        $actor ??= $this->actor();

        return $this->runtime->approve($actor, $run->uuid, new ApprovalDecision($approved, $actor->backendUserUid, $this->pauseOf($run)->turnDigest));
    }

    private function storeDecision(AgentRun $run, bool $approved): void
    {
        $pause = $this->pauseOf($run);
        $this->runtime->storeApproval($this->actor(), $run->uuid, new ApprovalDecision($approved, self::EDITOR, $pause->turnDigest), $pause->generation);
    }

    private function assertDecisionQueueRuns(AgentRun $run, bool $approved): void
    {
        $this->storeDecision($run, $approved);
        self::assertSame(AgentRunOutcome::COMPLETED, $this->runtime->runQueued($run->uuid)?->outcome);
    }

    private function pauseOf(AgentRun $run): PendingPause
    {
        $pause = $this->runtime->pendingPause(AiActorContext::backendUser(self::ADMIN, true), $run->uuid);
        self::assertInstanceOf(PendingPause::class, $pause);

        return $pause;
    }

    private function runOf(AgentRunResult $result): AgentRun
    {
        $run = $this->persister->findRun($result->runUuid);
        self::assertInstanceOf(AgentRun::class, $run);

        return $run;
    }

    private function reread(AgentRun $run): AgentRun
    {
        $now = $this->persister->findRun($run->uuid);
        self::assertInstanceOf(AgentRun::class, $now);

        return $now;
    }

    private function stateOf(AgentRun $run): SuspendedRunState
    {
        $state = json_decode($run->suspendedState ?? '', true);
        self::assertIsArray($state);

        /** @var array<string, mixed> $state */
        return SuspendedRunState::fromArray($state);
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function changeState(AgentRun $run, array $changes): void
    {
        $state = json_encode($changes + $this->stateOf($run)->toArray(), JSON_THROW_ON_ERROR);
        $this->change('tx_nrllm_agentrun', ['suspended_state' => $this->getService(AgentStateCodec::class)->encode($state, AgentStateCodec::PURPOSE_SUSPENDED_STATE)], ['uid' => $run->uid]);
    }

    private function approvedPin(): SkillPin
    {
        $skill = new Skill();
        $skill->_setProperty('uid', 5);
        $skill->setSource(7);
        $skill->setIdentifier('tour');
        $skill->setBody('Look at the page.');
        $skill->setBodyChecksum(hash('sha256', 'Look at the page.'));
        $digest = SkillVersionDigest::of($skill);
        $skill->setVersionDigest($digest);
        $this->approvals->add(5, 7, $digest, SkillVersionDigest::fieldsOf($skill), 'verified', 1);

        return new SkillPin(5, 7, $digest);
    }

    /**
     * @return list<array{int, int}> the action and the user of each write to the live element
     */
    private function liveHistoryOf(int $element): array
    {
        $entries = [];
        foreach ($this->pool->getConnectionForTable('sys_history')->select(['actiontype', 'userid'], 'sys_history', ['tablename' => 'tt_content', 'recuid' => $element, 'workspace' => 0])->fetchAllNumeric() as [$action, $user]) {
            self::assertIsNumeric($action);
            self::assertIsNumeric($user);
            $entries[] = [(int) $action, (int) $user];
        }

        return $entries;
    }

    private function header(int $element): string
    {
        return $this->value('tt_content', 'header', ['uid' => $element]);
    }

    private static function change30(): ToolCall
    {
        return new ToolCall('c1', 'update_content_element', ['uid' => self::TEXT, 'fields' => ['header' => self::SECRET]]);
    }

    private function proposal(int $element): CompletionResponse
    {
        return $this->turn([new ToolCall('c1', 'update_content_element', ['uid' => $element, 'fields' => ['header' => self::SECRET]])]);
    }

    /**
     * @param list<ToolCall> $calls
     */
    private function turn(array $calls): CompletionResponse
    {
        return new CompletionResponse('', 'fake', UsageStatistics::fromTokens(0, 0), toolCalls: $calls);
    }

    private function playgroundRequest(): AgentRunRequest
    {
        $this->setUpBackendUser(self::ADMIN);
        $asked          = null;
        $configurations = self::createStub(LlmConfigurationRepository::class);
        $configurations->method('findByUid')->willReturn($this->configuration);
        $runtime = self::createStub(AgentRuntimeInterface::class);
        $runtime->method('run')->willReturnCallback(static function (AgentRunRequest $request) use (&$asked): AgentRunResult {
            $asked = $request;

            return new AgentRunResult(AgentRunOutcome::FAILED, '', []);
        });
        $doubles   = [LlmConfigurationRepository::class => $configurations, AgentRuntimeInterface::class => $runtime];
        $arguments = [];
        foreach ((new ReflectionClass(ToolPlaygroundController::class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            self::assertInstanceOf(ReflectionNamedType::class, $type);
            $arguments[] = $doubles[$type->getName()] ?? $this->get($type->getName());
        }

        $controller = (new ReflectionClass(ToolPlaygroundController::class))->newInstanceArgs($arguments);
        $controller->runAction((new ServerRequest('http://localhost/typo3/', 'POST'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withParsedBody(['configuration' => 1, 'prompt' => 'go']));
        $this->setUpBackendUser(self::EDITOR);
        self::assertInstanceOf(AgentRunRequest::class, $asked);

        return $asked;
    }

    private function editorActionRequest(bool $background): AgentRunRequest
    {
        $configurations = self::createStub(LlmConfigurationRepository::class);
        $configurations->method('findDefault')->willReturn($this->configuration);
        $access = self::createStub(LlmConfigurationServiceInterface::class);
        $access->method('hasAccess')->willReturn(true);
        $availability = self::createStub(ToolAvailabilityServiceInterface::class);
        $availability->method('editorActions')->willReturn(['update_content_element' => new EditorAction('label', 'description', 'icon', ['tt_content'])]);
        $user = $GLOBALS['BE_USER'] ?? null;
        self::assertInstanceOf(BackendUserAuthentication::class, $user);

        $catalogue = new EditorActionCatalogue($availability, $this->policy(), $configurations, $access, $this->getService(VisionActionBuilder::class));
        $request   = $background
            ? $catalogue->backgroundRequestFor('update_content_element', 'tt_content', self::TEXT, '', $this->actor(), $user, 'editor-action')
            : $catalogue->runRequestFor('update_content_element', 'tt_content', self::TEXT, '', $this->actor(), $user);
        self::assertInstanceOf(AgentRunRequest::class, $request);

        return $request;
    }

    private function taskRequest(): AgentRunRequest
    {
        $manager = self::createStub(LlmServiceManagerInterface::class);
        $manager->method('resolveEffectiveConfiguration')->willReturn($this->configuration);
        $task = new Task();
        $task->setIdentifier('summarise');
        $task->setPromptTemplate('go');
        $request = (new TaskRunRequestFactory($manager))->build($task, '', $this->actor());
        self::assertInstanceOf(AgentRunRequest::class, $request);

        return $request;
    }

    private function a2aRequest(): AgentRunRequest
    {
        $request = (new A2aTextDomainHandler())->decide(
            new A2aMessage('m1', A2aRole::USER, [A2aPart::text('go')]),
            (new ReflectionClass(A2aSkillProfile::class))->newInstanceWithoutConstructor(),
            new A2aRunContext($this->configuration, $this->actor(), ['update_content_element'], 'a2a:test'),
        )->request;
        self::assertInstanceOf(AgentRunRequest::class, $request);

        return $request;
    }

    private function policy(): ToolCallPolicyInterface
    {
        $policy = self::createStub(ToolCallPolicyInterface::class);
        $policy->method('skillAllowListForRun')->willReturn(new SkillToolAllowList(null));
        $policy->method('filterOfferable')->willReturnCallback(fn (?array $names): array => $this->withdrawn ? [] : array_values($names ?? []));
        $policy->method('decide')->willReturnCallback(static fn (string $name): ToolPolicyDecision => new ToolPolicyDecision($name, true, ToolDataClass::PUBLIC_CONTENT, TrustZone::LOCAL, ToolDataClass::PUBLIC_CONTENT));

        return $policy;
    }

    private function wireRuntime(): void
    {
        $manager = self::createStub(LlmServiceManagerInterface::class);
        $manager->method('chatWithToolsForConfiguration')->willReturnCallback(function (array $messages): CompletionResponse {
            $this->sent = print_r($messages, true);
            if ($this->beforeAnswer instanceof Closure) {
                ($this->beforeAnswer)();
            }

            return array_shift($this->responses) ?? new CompletionResponse('done', 'fake', UsageStatistics::fromTokens(0, 0));
        });
        $manager->method('chatWithConfiguration')->willReturn(new CompletionResponse('done', 'fake', UsageStatistics::fromTokens(0, 0)));
        $configurations = self::createStub(LlmConfigurationRepository::class);
        $configurations->method('findByUid')->willReturn($this->configuration);
        $probe = self::createStub(ProcessPinProbe::class);
        $probe->method('processPinOf')->willReturnCallback(fn (): bool => $this->processRun);
        $events = self::createStub(EventDispatcherInterface::class);
        $events->method('dispatch')->willReturnCallback(function (object $event): object {
            ++$this->announced;

            return $event;
        });
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));
        $guard = self::createStub(RunResumeGuardInterface::class);
        $guard->method('refusal')->willReturnCallback(fn (): ?string => $this->resumeRefusal);

        $rules = self::createStub(ToolInvocationPolicyInterface::class);
        $rules->method('decide')->willReturnCallback(fn (): ToolInvocationDecision => $this->rule instanceof Closure ? ($this->rule)() : ToolInvocationDecision::allow());
        $governance = self::createStub(GovernanceEventRepositoryInterface::class);
        $governance->method('record')->willReturnCallback(function (): void {
            ++$this->governed;
        });
        $pins = new SkillPinCheck($this->approvals, new FixedSkillSourceLookup([7 => SkillTrustLevel::VERIFIED]), new FixedSkillRecordLookup([5]), new SkillComposerFactory($this->getService(ExtensionConfiguration::class)));

        $translator      = $this->getService(ApprovalPreviewTranslator::class);
        $registry        = new ToolRegistry([new AskChoiceTool(), new FakeTool('read_page', 'PAGE CONTENT'), new UpdateContentElementTool($this->pool, $translator), new UpdatePageMetadataTool($this->pool, $translator)]);
        $effects         = new ToolEffectResolver($registry);
        $policy          = $this->policy();
        $loop            = new ToolLoopService($manager, $registry, $policy, governanceEvents: $governance, eventDispatcher: $events, skillPinCheck: $pins, invocationPolicy: $rules, writeEnvironment: new WorkerWriteEnvironment($this->getService(LanguageServiceFactory::class)), proposals: $this->publisher);
        $this->proposals = new RunProposals($this->store, $registry, new ProposalWorkspace($this->getService(ExtensionConfiguration::class), new Context()), new NullLogger());
        $executor        = new AgentRunExecutor(
            $loop,
            $this->persister,
            new NullLogger(),
            new ActingBackendUserResolver(),
            $effects,
            resumeGuards: [$guard],
            proposals: $this->proposals,
        );
        $this->coordinator = new ResumeCoordinator($this->persister, $configurations, $loop, $executor, toolEffectResolver: $effects, processPinProbe: $probe);
        $this->runtime     = new AgentRuntime($loop, $this->persister, $configurations, new NullLogger(), $bus, toolEffectResolver: $effects, runExecutor: $executor, resumeCoordinator: $this->coordinator);
    }
}

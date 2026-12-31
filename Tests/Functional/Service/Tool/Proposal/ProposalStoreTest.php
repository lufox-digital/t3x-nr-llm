<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool\Proposal;

use Closure;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Types\StringType;
use Doctrine\DBAL\Types\TextType;
use Netresearch\NrLlm\Command\PurgePrivacyDataCommand;
use Netresearch\NrLlm\Command\ReapStaleAgentRunsCommand;
use Netresearch\NrLlm\Domain\Enum\ProposalRefusal;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Domain\ValueObject\StoredProposal;
use Netresearch\NrLlm\Domain\ValueObject\ToolCall;
use Netresearch\NrLlm\Domain\ValueObject\ToolResult;
use Netresearch\NrLlm\Domain\ValueObject\ToolSpec;
use Netresearch\NrLlm\Service\Tool\ActingBackendUserResolver;
use Netresearch\NrLlm\Service\Tool\ActingBackendUserResolverInterface;
use Netresearch\NrLlm\Service\Tool\AgentRunRepository;
use Netresearch\NrLlm\Service\Tool\AgentRunRepositoryInterface;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalDiscard;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalRows;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalStore;
use Netresearch\NrLlm\Service\Tool\Scope\AssignmentScopeTransaction;
use Netresearch\NrLlm\Service\Tool\ToolExecutionContext;
use Netresearch\NrLlm\Service\Tool\ToolInterface;
use Netresearch\NrLlm\Service\Tool\ToolRegistry;
use Netresearch\NrLlm\Service\Tool\WorkerWriteEnvironment;
use Netresearch\NrLlm\Tests\Functional\AbstractFunctionalTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\Backend\Typo3DatabaseBackend;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;

/**
 * Storing a proposal as versions in the proposal workspace and discarding it
 * (ADR-327), as an editor who is a member of that workspace and no
 * administrator. "Nothing left" reads every versioned table.
 */
#[CoversClass(ProposalDiscard::class)]
#[CoversClass(ProposalStore::class)]
#[CoversClass(StoredProposal::class)]
#[CoversClass(ReapStaleAgentRunsCommand::class)]
#[CoversClass(PurgePrivacyDataCommand::class)]
#[CoversClass(AgentRunRepository::class)]
final class ProposalStoreTest extends AbstractFunctionalTestCase
{
    use ProposalFixtureTrait;

    /** @var non-empty-string[] */
    protected array $coreExtensionsToLoad = ['extbase', 'fluid', 'frontend', 'seo', 'workspaces'];

    /** @var array<string, mixed> */
    protected array $configurationToUseInTestInstance = [
        // The testing framework switches this cache off.
        'SYS' => ['caching' => ['cacheConfigurations' => ['rootline' => ['backend' => Typo3DatabaseBackend::class]]]],
        'DB'  => ['Connections' => ['Default' => ['driverMiddlewares' => ['proposal_test' => ['target' => ProposalStatementHook::class]]]]],
    ];

    private const RUN = 7;

    /** @var list<string> */
    private array $logged = [];

    private ProposalStore $store;

    /** What the lookup of the run's user throws. */
    private ?RuntimeException $broken = null;

    /** @var (Closure(): void)|null what happens while the run's user is looked up */
    private ?Closure $resolving = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importProposalFixture();
        $this->insertRun(self::RUN, 'failed');

        $logger = new class (function (string $line): void {
            $this->logged[] = $line;
        }) extends AbstractLogger {
            /**
             * @param Closure(string): void $write
             */
            public function __construct(private readonly Closure $write) {}

            /**
             * @param array<mixed> $context
             */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                ($this->write)($message . ' ' . print_r($context, true));
            }
        };
        $users = self::createStub(ActingBackendUserResolverInterface::class);
        $users->method('resolve')->willReturnCallback(function (AiActorContext $actor): ?BackendUserAuthentication {
            if ($this->resolving instanceof Closure) {
                ($this->resolving)();
            }

            return $this->broken instanceof RuntimeException ? throw $this->broken : (new ActingBackendUserResolver())->resolve($actor);
        });
        $environment = new WorkerWriteEnvironment($this->getService(LanguageServiceFactory::class));
        $rows        = new ProposalRows($this->pool, $this->getService(CacheManager::class), $logger);
        $this->store = new ProposalStore($this->pool, $users, $environment, $rows, $logger, new ProposalDiscard($this->pool, $users, $environment, $rows, $logger));
    }

    protected function tearDown(): void
    {
        self::assertStringNotContainsString(self::SECRET, implode("\n", $this->logged), 'a text of the proposal was logged');
        ProposalPublishHook::$discarding = null;
        ProposalStatementHook::$before   = null;
        unset($GLOBALS['LANG'], $GLOBALS['BE_USER']);
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, int, list<string>}>
     */
    public static function kindsOfRecords(): iterable
    {
        yield 'text' => ['tt_content', self::TEXT, ['tt_content:30']];
        yield 'image' => ['tt_content', self::IMAGE, ['tt_content:31', 'sys_file_reference:51']];
        yield 'translation' => ['tt_content', self::TRANSLATION, ['tt_content:33']];
        yield 'image and a translation with its own image' => ['tt_content', self::IMAGE_AND_TRANSLATION, ['tt_content:32', 'sys_file_reference:52']];
        yield 'page with an image and a translation' => ['pages', 2, ['pages:2', 'sys_file_reference:54']];
    }

    /**
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('kindsOfRecords')]
    public function aMemberStoresAndDiscardsAProposal(string $table, int $uid, array $expected): void
    {
        $live = $this->liveTexts();

        self::assertNull($this->storeFor($table, $uid));

        $versions = $this->versions();
        self::assertSame($this->sorted($expected), $this->sorted(array_values($versions)));
        self::assertStringNotContainsString(self::SECRET, $this->column());
        $column = $table === 'pages' ? 'title' : 'header';
        self::assertSame(self::SECRET, $this->value($table, $column, ['t3ver_oid' => $uid, 't3ver_wsid' => self::WORKSPACE]));
        self::assertSame($live, $this->liveTexts());

        $noted = StoredProposal::fromJson($this->column());
        self::assertInstanceOf(StoredProposal::class, $noted);
        self::assertSame($table . ':' . $uid, $noted->versions[0][0] . ':' . $noted->versions[0][2]);
        self::assertCount(count($expected), $noted->versions);
        self::assertStringStartsWith('v1:', $noted->liveDigest);

        self::assertTrue($this->store->discard(self::RUN));
        $this->assertNothingLeft();
        self::assertSame($live, $this->liveTexts());
    }

    /**
     * @return iterable<string, array{ProposalRefusal, Closure(self): void, 2?: string, 3?: int, 4?: array<string, mixed>, 5?: int}>
     */
    public static function conditions(): iterable
    {
        $workspace = static fn (array $values): Closure => static fn (self $test) => $test->change('sys_workspace', $values, ['uid' => 1]);
        $group     = static fn (array $values): Closure => static fn (self $test) => $test->change('be_groups', $values, ['uid' => 1]);
        $nothing   = static fn (): null => null;

        yield 'another tool' => [ProposalRefusal::TOOL, $nothing, 'delete_record'];
        yield 'no workspace named' => [ProposalRefusal::WORKSPACE, $nothing, 'update_content_element', self::TEXT, [], 0];
        yield 'an unknown workspace' => [ProposalRefusal::WORKSPACE, $nothing, 'update_content_element', self::TEXT, [], 99];
        yield 'a deleted workspace' => [ProposalRefusal::WORKSPACE, $workspace(['deleted' => 1])];
        yield 'publishes from every stage' => [ProposalRefusal::PUBLISH_STAGE, $workspace(['publish_access' => 0])];
        yield 'no member' => [ProposalRefusal::MEMBER, $workspace(['members' => 'be_users_1'])];
        yield 'stages of its own' => [ProposalRefusal::CUSTOM_STAGES, $workspace(['custom_stages' => 1])];
        yield 'no access to live' => [ProposalRefusal::PUBLISH_RIGHT, $group(['workspace_perms' => 0])];
        yield 'only owners publish' => [ProposalRefusal::PUBLISH_RIGHT, $workspace(['publish_access' => 3])];
        yield 'no such record' => [ProposalRefusal::RECORD, $nothing, 'update_content_element', 999];
        yield 'a deleted record' => [ProposalRefusal::RECORD, static fn (self $test) => $test->change('tt_content', ['deleted' => 1], ['uid' => self::TEXT])];
        yield 'tables on another connection' => [ProposalRefusal::DATABASE, static function (self $test): void {
            $test->configure('TYPO3_CONF_VARS', ['DB' => ['TableMapping' => ['tx_other' => 'Other']]]);
        }];
        yield 'a field the tool refuses' => [ProposalRefusal::NOT_TAKEN, $nothing, 'update_content_element', self::TEXT, ['pid' => 1]];
        yield 'a translation takes the value over' => [ProposalRefusal::UNEXPECTED_VERSION, static function (self $test): void {
            $tca = $test->configure('TCA', ['tt_content' => ['columns' => ['subheader' => ['config' => ['behaviour' => ['allowLanguageSynchronization' => true]]]]]]);
            $test->getService(TcaSchemaFactory::class)->rebuild($tca);
            $test->change('tt_content', ['l10n_state' => '{"subheader":"parent"}'], ['uid' => 43]);
        }, 'update_content_element', self::TRANSLATION, ['subheader' => self::SECRET]];
        yield 'core makes a new reference for a translated page' => [ProposalRefusal::UNEXPECTED_VERSION, static function (self $test): void {
            $test->pool->getConnectionForTable('sys_file_reference')->delete('sys_file_reference', ['uid' => 55]);
            $test->change('pages', ['media' => 0], ['uid' => 3]);
        }, 'update_page_metadata', 2];
        yield 'no right to change file references' => [ProposalRefusal::FILE_REFERENCES, $group(['tables_modify' => 'tt_content,pages']), 'update_content_element', self::IMAGE];
    }

    /**
     * @param Closure(self): void  $arrange
     * @param array<string, mixed> $fields
     */
    #[Test]
    #[DataProvider('conditions')]
    public function aConditionThatDoesNotHoldStoresNothing(ProposalRefusal $refusal, Closure $arrange, string $tool = 'update_content_element', int $uid = self::TEXT, array $fields = [], int $workspace = self::WORKSPACE): void
    {
        $arrange($this);
        $live = $this->liveTexts();

        self::assertSame($refusal, $this->call($tool, $uid, $fields, $workspace));

        $this->assertNothingLeft();
        self::assertSame($live, $this->liveTexts());
    }

    #[Test]
    public function anOwnerStoresInAWorkspaceWithStagesOfItsOwn(): void
    {
        $this->change('sys_workspace', ['custom_stages' => 1, 'adminusers' => 'be_users_2'], ['uid' => 1]);

        self::assertNull($this->storeFor('tt_content', self::TEXT));
    }

    /**
     * @return iterable<string, array{string, int, string, int}>
     */
    public static function occupiedPages(): iterable
    {
        yield 'another element of the page' => ['tt_content', self::IMAGE, 'tt_content', self::TEXT];
        yield 'the page itself' => ['pages', 2, 'tt_content', self::TEXT];
        yield 'an element, then its page' => ['tt_content', self::TEXT, 'pages', 2];
    }

    #[Test]
    #[DataProvider('occupiedPages')]
    public function aPageHoldsOneProposal(string $firstTable, int $first, string $secondTable, int $second): void
    {
        self::assertNull($this->storeFor($firstTable, $first));
        $versions = $this->versions();
        $this->insertRun(8, 'waiting_for_approval');

        // Refused before anything is written, so before any hook runs.
        $tool = $this->tool(static fn (): never => throw new RuntimeException('The tool ran.', 1799990329));
        self::assertSame(ProposalRefusal::PAGE_OCCUPIED, $this->storeFor($secondTable, $second, 8, $tool));

        self::assertSame($versions, $this->versions());
        self::assertSame('', $this->column(8));
    }

    #[Test]
    public function aProposalStoredAtTheSameMomentTakesThisOneBack(): void
    {
        // What the tool defers runs right after the commit: the other run.
        $tool = $this->tool(function (ToolCall $call, ToolExecutionContext $context): ToolResult {
            AssignmentScopeTransaction::defer(function (): void {
                $this->pool->getConnectionForTable('tt_content')->insert('tt_content', ['uid' => 90, 'pid' => 2, 't3ver_wsid' => 1, 't3ver_oid' => self::IMAGE]);
            });

            return $this->getService(ToolRegistry::class)->get($call->name)?->execute($call->arguments, $context) ?? ToolResult::error('no tool');
        });

        self::assertSame(ProposalRefusal::PAGE_OCCUPIED, $this->storeFor('tt_content', self::TEXT, tool: $tool));

        self::assertSame(['tt_content:90' => 'tt_content:31'], $this->versions());
        self::assertSame('', $this->column());
    }

    #[Test]
    public function aThrowingToolLeavesNothingAndItsMessageIsNotLogged(): void
    {
        $tool = $this->tool(function (ToolCall $call, ToolExecutionContext $context): never {
            $this->getService(ToolRegistry::class)->get($call->name)?->execute($call->arguments, $context);

            throw new RuntimeException('Failed on ' . self::SECRET, 1799990327);
        });

        self::assertSame(ProposalRefusal::FAILED, $this->storeFor('tt_content', self::TEXT, tool: $tool));

        $this->assertNothingLeft();
        self::assertSame(0, $this->pool->getConnectionForTable('sys_history')->count('*', 'sys_history', []), 'the write was discarded, not rolled back');
        self::assertStringContainsString(RuntimeException::class, implode("\n", $this->logged));
    }

    /**
     * MySQL and MariaDB commit on a TRUNCATE; the statement stands in for it.
     */
    #[Test]
    public function aStoreThatAHookCommittedAndThatFailedIsDiscardedByItsNote(): void
    {
        $tool = $this->tool(function (ToolCall $call, ToolExecutionContext $context): never {
            $this->getService(ToolRegistry::class)->get($call->name)?->execute($call->arguments, $context);
            $this->pool->getConnectionForTable('tt_content')->executeStatement('COMMIT');

            throw new RuntimeException('after the commit', 1799990328);
        });

        self::assertSame(ProposalRefusal::FAILED, $this->storeFor('tt_content', self::IMAGE_AND_TRANSLATION, tool: $tool));

        $this->assertNothingLeft();
    }

    #[Test]
    public function theCleanUpDiscardsWhatEachCrashLeft(): void
    {
        // The note alone: the versions were never committed.
        $this->change('tx_nrllm_agentrun', ['status' => 'failed', 'proposal' => (new StoredProposal(1, 'tt_content', self::TEXT, 2))->toJson()], ['uid' => self::RUN]);
        $this->reap();
        $this->assertNothingLeft();

        // Versions under a note that does not name them.
        self::assertNull($this->storeFor('tt_content', self::IMAGE_AND_TRANSLATION));
        $this->change('tx_nrllm_agentrun', ['proposal' => (new StoredProposal(1, 'tt_content', self::IMAGE_AND_TRANSLATION, 2))->toJson()], ['uid' => self::RUN]);
        $versions = $this->versions();
        $this->reap();
        self::assertSame($versions, $this->versions());
        self::assertNotSame('', $this->column());

        // As soon as a person removed them, the note goes.
        foreach (['tt_content', 'sys_file_reference'] as $table) {
            $this->pool->getConnectionForTable($table)->delete($table, ['t3ver_wsid' => 1]);
        }

        $this->reap();
        $this->assertNothingLeft();

        // Stored, and the run ended without a discard.
        self::assertNull($this->storeFor('tt_content', self::IMAGE));
        $this->reap();
        $this->assertNothingLeft();

        // Discarded or published, but the column was not cleared.
        self::assertNull($this->storeFor('tt_content', self::TEXT));
        $column = $this->column();
        self::assertTrue($this->store->discard(self::RUN));
        $this->change('tx_nrllm_agentrun', ['proposal' => $column], ['uid' => self::RUN]);
        $this->reap();
        $this->assertNothingLeft();

        // Cut off between two versions of one proposal.
        self::assertNull($this->storeFor('tt_content', self::IMAGE));
        $this->pool->getConnectionForTable('tt_content')->delete('tt_content', ['t3ver_wsid' => 1]);
        $this->reap();
        $this->assertNothingLeft();
    }

    /**
     * A hook committed and the process died: the note names the record only, and
     * no digest says whether a person edited the versions since. They stay with
     * the note, and the log names the run.
     */
    #[Test]
    #[DataProvider('discardersOfACutOffStore')]
    public function theVersionsOfACutOffStoreStay(bool $byTheCommand, bool $edited): void
    {
        $note = (new StoredProposal(1, 'tt_content', self::IMAGE_AND_TRANSLATION, 2))->toJson();
        $this->change('tx_nrllm_agentrun', ['proposal' => $note], ['uid' => self::RUN]);
        $this->writeInTheWorkspace(self::IMAGE_AND_TRANSLATION);
        if ($edited) {
            $this->change('tt_content', ['subheader' => 'By a member'], ['t3ver_oid' => self::IMAGE_AND_TRANSLATION]);
        }

        $versions = $this->versions();
        self::assertCount(4, $versions);

        $byTheCommand ? $this->reap() : self::assertFalse($this->store->discard(self::RUN));

        self::assertSame($versions, $this->versions());
        self::assertSame($note, $this->column());
        self::assertSame($edited ? 'By a member' : 'Sub', $this->value('tt_content', 'subheader', ['t3ver_oid' => self::IMAGE_AND_TRANSLATION]));
        if (!$byTheCommand) {
            self::assertCount(1, $this->logged);
            self::assertStringContainsString('[run] => ' . self::RUN, $this->logged[0]);
        }
    }

    /**
     * What a person has on the same page is none of the store.
     */
    #[Test]
    public function aCutOffStoreThatLeftNothingLetsGoOfItsNote(): void
    {
        $this->change('tx_nrllm_agentrun', ['proposal' => (new StoredProposal(1, 'tt_content', self::IMAGE_AND_TRANSLATION, 2))->toJson()], ['uid' => self::RUN]);
        $this->writeInTheWorkspace(self::IMAGE);
        $ofAPerson = $this->versions();

        self::assertTrue($this->store->discard(self::RUN));

        self::assertSame($ofAPerson, $this->versions());
        self::assertSame('', $this->column());
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function discardersOfACutOffStore(): iterable
    {
        yield 'the run itself' => [false, false];
        yield 'the run itself, a person edited a version' => [false, true];
        yield 'the clean-up command' => [true, false];
        yield 'the clean-up command, a person edited a version' => [true, true];
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function runsThatKeepTheirProposal(): iterable
    {
        yield 'waiting' => ['waiting_for_approval', 0];
        yield 'queued with a stored decision' => ['queued', 0];
        yield 'running with a valid lease' => ['running', 3600];
        yield 'running in a request' => ['running', 0];
    }

    #[Test]
    #[DataProvider('runsThatKeepTheirProposal')]
    public function theCleanUpLeavesARunThatHasNotEnded(string $status, int $lease): void
    {
        self::assertNull($this->storeFor('tt_content', self::IMAGE));
        $this->change('tx_nrllm_agentrun', ['status' => $status, 'lease_expires' => $lease === 0 ? 0 : time() + $lease], ['uid' => self::RUN]);
        $before = [$this->versions(), $this->column()];

        $this->reap();

        self::assertSame($before, [$this->versions(), $this->column()]);
    }

    /**
     * @return iterable<string, array{string, array<string, int|string>, array<string, int>}>
     */
    public static function usersWhoCannotDiscard(): iterable
    {
        yield 'no member any more' => ['sys_workspace', ['members' => ''], ['uid' => 1]];
        yield 'disabled' => ['be_users', ['disable' => 1], ['uid' => self::EDITOR]];
        yield 'without the right on the table' => ['be_groups', ['tables_modify' => ''], ['uid' => 1]];
    }

    /**
     * @param array<string, int|string> $values
     * @param array<string, int>        $where
     */
    #[Test]
    #[DataProvider('usersWhoCannotDiscard')]
    public function theCleanUpDiscardsForAUserWhoCannot(string $table, array $values, array $where): void
    {
        self::assertNull($this->storeFor('tt_content', self::IMAGE));
        $this->change($table, $values, $where);
        $this->change('tx_nrllm_agentrun', ['status' => 'cancelled'], ['uid' => self::RUN]);

        self::assertFalse($this->store->discard(self::RUN));
        self::assertNotSame('', $this->column());

        $this->reap();
        $this->assertNothingLeft();
    }

    #[Test]
    public function versionsAPersonChangedStayAndTheRunLetsGoOfThem(): void
    {
        self::assertNull($this->storeFor('tt_content', self::IMAGE));
        $this->change('sys_file_reference', ['title' => 'A person wrote this'], ['t3ver_wsid' => 1]);
        $versions = $this->versions();

        self::assertTrue($this->store->discard(self::RUN));

        self::assertSame($versions, $this->versions());
        self::assertSame('', $this->column());
    }

    #[Test]
    public function aVersionThatOnlyMovedToAnotherStageIsDiscarded(): void
    {
        self::assertNull($this->storeFor('tt_content', self::TEXT));
        $this->change('tt_content', ['t3ver_stage' => -10, 'tstamp' => 1, 'sorting' => 1], ['t3ver_wsid' => 1]);

        self::assertTrue($this->store->discard(self::RUN));

        $this->assertNothingLeft();
    }

    /**
     * What is removed is what was compared: an edit that another request makes
     * in between is found or has to wait.
     */
    #[Test]
    public function anEditJustBeforeTheVersionsAreRemovedIsKept(): void
    {
        self::assertNull($this->storeFor('tt_content', self::IMAGE));
        $versions        = $this->versions();
        $other           = $this->anotherConnection();
        $this->resolving = static function () use ($other): void {
            $other->update('sys_file_reference', ['title' => 'By a member'], ['t3ver_wsid' => 1]);
        };

        self::assertTrue($this->store->discard(self::RUN));
        $other->close();

        self::assertSame($versions, $this->versions());
        self::assertSame('', $this->column());
    }

    #[Test]
    public function nobodyElseEditsWhatIsBeingRemoved(): void
    {
        self::assertNull($this->storeFor('tt_content', self::IMAGE));
        $this->configure('TYPO3_CONF_VARS', ['SC_OPTIONS' => ['t3lib/class.t3lib_tcemain.php' => ['processCmdmapClass' => ['proposal_test' => ProposalPublishHook::class]]]]);
        $other                           = $this->anotherConnection();
        $refused                         = 0;
        ProposalPublishHook::$discarding = static function () use ($other, &$refused): void {
            foreach ([['tt_content', ['subheader' => 'By a member'], ['t3ver_wsid' => 1]], ['sys_file_reference', ['title' => 'By a member'], ['t3ver_wsid' => 1]], ['tx_nrllm_agentrun', ['proposal' => ''], ['uid' => self::RUN]]] as [$table, $values, $where]) {
                try {
                    $other->update($table, $values, $where);
                } catch (DriverException) {
                    ++$refused;
                }
            }

            ProposalPublishHook::$discarding = null;
        };

        self::assertTrue($this->store->discard(self::RUN));
        $other->close();

        self::assertSame(3, $refused);
        $this->assertNothingLeft();
    }

    /**
     * Of two versions one is removed and an extension refuses the other: both
     * are there again, with the note that names them.
     */
    #[Test]
    public function aDiscardThatStopsHalfwayIsTakenBack(): void
    {
        self::assertNull($this->storeFor('tt_content', self::IMAGE));
        $note     = $this->column();
        $versions = $this->versions();
        $this->configure('TYPO3_CONF_VARS', ['SC_OPTIONS' => ['t3lib/class.t3lib_tcemain.php' => ['processCmdmapClass' => ['proposal_test' => ProposalPublishHook::class]]]]);
        ProposalPublishHook::$discarding = function (): never {
            $this->pool->getConnectionForTable('tt_content')->delete('tt_content', ['t3ver_wsid' => 1]);
            throw new RuntimeException(self::SECRET, 1799990012);
        };

        self::assertFalse($this->store->discard(self::RUN));

        self::assertSame($versions, $this->versions());
        self::assertSame($note, $this->column());
        ProposalPublishHook::$discarding = null;
        self::assertTrue($this->store->discard(self::RUN));
        $this->assertNothingLeft();
    }

    /**
     * A decision and the end of a run call it, and both have to stand.
     */
    #[Test]
    public function aDiscardThatBreaksAnswersInsteadOfThrowing(): void
    {
        self::assertNull($this->storeFor('tt_content', self::TEXT));
        $this->broken = new RuntimeException(self::SECRET);

        self::assertFalse($this->store->discard(self::RUN));
        self::assertNotSame('', $this->column());
        self::assertNotSame([], $this->versions());

        $this->broken = null;
        self::assertTrue($this->store->discard(self::RUN));
        $this->assertNothingLeft();
    }

    /**
     * An update can add a column to a table while a proposal waits. Its default
     * is no edit, whatever the live row holds there by now.
     */
    #[Test]
    public function aColumnThatAnUpdateAddedIsNoEdit(): void
    {
        self::assertNull($this->storeFor('tt_content', self::IMAGE));
        $this->withNewColumns(function (): void {
            $this->change('tt_content', ['tx_test_new' => 'By an editor'], ['uid' => self::IMAGE]);

            self::assertTrue($this->store->discard(self::RUN));
        });

        $this->assertNothingLeft();
    }

    #[Test]
    public function whatAPersonWroteIntoAnAddedColumnStays(): void
    {
        self::assertNull($this->storeFor('tt_content', self::IMAGE));
        $versions = $this->versions();
        $this->withNewColumns(function (): void {
            $this->change('tt_content', ['tx_test_new' => 'By a member'], ['t3ver_wsid' => 1]);

            self::assertTrue($this->store->discard(self::RUN));
        });

        self::assertSame($versions, $this->versions());
        self::assertSame('', $this->column());
    }

    /**
     * When nothing can be compared, nobody can say that a person changed the
     * versions. They stay, and so does the note that names them.
     */
    #[Test]
    public function whatCannotBeComparedIsKeptWithItsNote(): void
    {
        $this->withNewColumns(function (): void {
            self::assertNull($this->storeFor('tt_content', self::IMAGE));
        });
        $note     = $this->column();
        $versions = $this->versions();

        self::assertFalse($this->store->discard(self::RUN), 'a column is gone');
        self::assertSame($note, $this->column());
        self::assertSame($versions, $this->versions());

        foreach (['tt_content', 'sys_file_reference'] as $table) {
            $this->pool->getConnectionForTable($table)->delete($table, ['t3ver_wsid' => 1]);
        }

        foreach (['another key', ''] as $key) {
            self::assertTrue($this->store->discard(self::RUN));
            self::assertNull($this->storeFor('tt_content', self::IMAGE));
            $note     = $this->column();
            $versions = $this->versions();
            $before   = $this->configure('TYPO3_CONF_VARS', ['SYS' => []])['SYS'];
            self::assertIsArray($before);
            $this->configure('TYPO3_CONF_VARS', ['SYS' => ['encryptionKey' => $key]]);

            self::assertFalse($this->store->discard(self::RUN), 'the key is "' . $key . '"');
            self::assertSame($note, $this->column());
            self::assertSame($versions, $this->versions());

            $this->configure('TYPO3_CONF_VARS', ['SYS' => ['encryptionKey' => $before['encryptionKey']]]);
            self::assertTrue($this->store->discard(self::RUN));
            $this->assertNothingLeft();
        }
    }

    /**
     * As soon as a person removed the versions, nothing has to be compared.
     */
    #[Test]
    public function aNoteThatCannotBeComparedEndsWithItsVersions(): void
    {
        self::assertNull($this->storeFor('tt_content', self::TEXT));
        $this->configure('TYPO3_CONF_VARS', ['SYS' => ['encryptionKey' => 'another key']]);
        $this->pool->getConnectionForTable('tt_content')->delete('tt_content', ['t3ver_wsid' => 1]);

        self::assertTrue($this->store->discard(self::RUN));
        $this->assertNothingLeft();
    }

    /**
     * @param Closure(): void $act
     */
    private function withNewColumns(Closure $act): void
    {
        $connection = $this->pool->getConnectionForTable('tt_content');
        foreach (['tt_content', 'sys_file_reference'] as $table) {
            $connection->executeStatement('ALTER TABLE ' . $table . " ADD COLUMN tx_test_new varchar(100) DEFAULT '' NOT NULL");
        }

        try {
            $act();
        } finally {
            foreach (['tt_content', 'sys_file_reference'] as $table) {
                $connection->executeStatement('ALTER TABLE ' . $table . ' DROP COLUMN tx_test_new');
            }
        }
    }

    #[Test]
    public function anUnreadableColumnIsKept(): void
    {
        $this->change('tx_nrllm_agentrun', ['proposal' => '{"workspace":1}'], ['uid' => self::RUN]);

        self::assertFalse($this->store->discard(self::RUN));
        self::assertSame('{"workspace":1}', $this->column());
    }

    #[Test]
    #[DataProvider('purgedStates')]
    public function thePurgeDiscardsBeforeItDeletesTheRun(string $status): void
    {
        self::assertNull($this->storeFor('tt_content', self::IMAGE_AND_TRANSLATION));
        $this->change('tx_nrllm_agentrun', ['status' => $status], ['uid' => self::RUN]);

        $this->purge();

        self::assertSame([], $this->versions());
        self::assertSame(0, $this->runs());
    }

    /**
     * The deadline holds whatever happens to the versions: afterwards no table
     * of this extension holds a text of the run, and the command names what
     * stays in the workspace.
     *
     * @param Closure(self): void $arrange
     */
    #[Test]
    #[DataProvider('proposalsThePurgeCannotDiscard')]
    public function noTextOfARunOutlivesTheDeadline(string $status, Closure $arrange, bool $readable, string $named): void
    {
        self::assertNull($this->storeFor('tt_content', self::IMAGE));
        $system = $this->configure('TYPO3_CONF_VARS', [])['SYS'];
        self::assertIsArray($system);
        $this->fillWithTexts();
        $this->change('tx_nrllm_agentrun', ['status' => $status], ['uid' => self::RUN]);
        $this->insertRun(8, $status);
        $arrange($this);
        $note     = $this->column();
        $versions = $this->versions();
        self::assertCount(2, $versions);
        self::assertContains('tx_nrllm_agentrun', $this->tablesWithTheText());

        $output = preg_replace('/\s+/', ' ', $this->purge()) ?? '';

        self::assertSame([], $this->tablesWithTheText());
        self::assertSame(['tx_nrllm_a2a_event' => 0, 'tx_nrllm_a2a_task' => 0, 'tx_nrllm_agentrun_event' => 0], $this->rowsOf(['tx_nrllm_a2a_event', 'tx_nrllm_a2a_task', 'tx_nrllm_agentrun_event']));
        self::assertSame($versions, $this->versions());
        self::assertStringContainsString($named, $output);
        self::assertStringNotContainsString(self::SECRET, $output);
        if (!$readable) {
            self::assertSame(0, $this->runs());

            return;
        }

        foreach (array_keys($versions) as $version) {
            self::assertStringContainsString($version, $output);
        }

        $kept = $this->pool->getConnectionForTable('tx_nrllm_agentrun')->select(['*'], 'tx_nrllm_agentrun')->fetchAllAssociative();
        self::assertCount(1, $kept);
        self::assertSame(
            ['uid' => (string) self::RUN, 'uuid' => 'run-7', 'status' => 'cancelled', 'proposal' => $note, 'crdate' => '1'],
            array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', array_filter($kept[0], static fn (mixed $value): bool => !in_array($value, [null, '', 0, '0', 0.0, '0.000000'], true))),
        );

        // As long as the versions stay, each run says so. Then the rest goes.
        self::assertStringContainsString($named, preg_replace('/\s+/', ' ', $this->purge()) ?? '');
        self::assertSame(1, $this->runs());
        ProposalPublishHook::$discarding = null;
        $this->configure('TYPO3_CONF_VARS', ['SYS' => ['encryptionKey' => $system['encryptionKey']]]);
        $this->change('sys_workspace', ['deleted' => 0], ['uid' => 1]);
        if (StoredProposal::fromJson($note)?->versions === []) {
            // Only a person can say that these may go.
            foreach (['tt_content', 'sys_file_reference'] as $table) {
                $this->pool->getConnectionForTable($table)->delete($table, ['t3ver_wsid' => 1]);
            }
        }

        $this->purge();
        self::assertSame([], $this->versions());
        self::assertSame(0, $this->runs());
    }

    /**
     * @return iterable<string, array{string, Closure(self): void, bool, string}>
     */
    public static function proposalsThePurgeCannotDiscard(): iterable
    {
        foreach (self::purgedStates() as $name => [$status]) {
            yield $name . ', the workspace is deleted' => [$status, static fn (self $test) => $test->change('sys_workspace', ['deleted' => 1], ['uid' => 1]), true, 'run 7: workspace 1, '];
            yield $name . ', a hook refuses' => [$status, static function (self $test): void {
                $test->configure('TYPO3_CONF_VARS', ['SC_OPTIONS' => ['t3lib/class.t3lib_tcemain.php' => ['processCmdmapClass' => ['proposal_test' => ProposalPublishHook::class]]]]);
                ProposalPublishHook::$discarding = static fn (): never => throw new RuntimeException(self::SECRET, 1799990011);
            }, true, 'run 7: workspace 1, '];
            yield $name . ', the encryption key changed' => [$status, static function (self $test): void {
                $test->configure('TYPO3_CONF_VARS', ['SYS' => ['encryptionKey' => 'another key']]);
            }, true, 'run 7: workspace 1, '];
            yield $name . ', the store was cut off' => [$status, static fn (self $test) => $test->change('tx_nrllm_agentrun', ['proposal' => (new StoredProposal(1, 'tt_content', self::IMAGE, 2))->toJson()], ['uid' => self::RUN]), true, 'run 7: workspace 1, '];
            yield $name . ', the note is not readable' => [$status, static fn (self $test) => $test->change('tx_nrllm_agentrun', ['proposal' => self::SECRET], ['uid' => self::RUN]), false, 'run 7: its note cannot be read'];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function purgedStates(): iterable
    {
        yield 'finished' => ['completed'];
        yield 'waiting' => ['waiting_for_approval'];
    }

    /**
     * The purge reads the runs in chunks, and a note it wrote anew is as old as
     * its run.
     */
    #[Test]
    public function aFullChunkOfNotesIsReadOnce(): void
    {
        $connection = $this->pool->getConnectionForTable('tx_nrllm_agentrun');
        $note       = (new StoredProposal(self::WORKSPACE, 'tt_content', self::TEXT, 2))->toJson();
        $connection->bulkInsert('tx_nrllm_agentrun', array_map(static fn (int $uid): array => [$uid, 'completed', 1, $note], range(1001, 1500)), ['uid', 'status', 'crdate', 'proposal']);

        // Run 7 holds no note.
        self::assertSame(1, $this->getService(AgentRunRepositoryInterface::class)->purgeOlderThan(2));
        self::assertSame(500, $this->runs());
    }

    /**
     * A store commits after the purge chose its runs: the note that names the
     * versions is not lost with the run.
     */
    #[Test]
    public function aStoreThatCommitsWhileThePurgeRunsKeepsItsNote(): void
    {
        $this->fillWithTexts();
        ProposalStatementHook::once('BEGIN', function (): void {
            self::assertNull($this->storeFor('tt_content', self::IMAGE));
        });

        $this->getService(AgentRunRepositoryInterface::class)->purgeOlderThan(2);

        self::assertCount(2, $this->versions());
        self::assertCount(2, StoredProposal::fromJson($this->column())->versions ?? []);
        self::assertSame([], $this->tablesWithTheText());
        self::assertTrue($this->store->discard(self::RUN, true));
        $this->assertNothingLeft();
    }

    /**
     * What goes with a run goes only when the run does.
     */
    #[Test]
    public function aRunThatIsNotToBePurgedAnyMoreKeepsWhatBelongsToIt(): void
    {
        $this->change('tx_nrllm_agentrun', ['status' => 'waiting_for_approval'], ['uid' => self::RUN]);
        $this->fillWithTexts();
        $kept = ['tx_nrllm_a2a_event' => 1, 'tx_nrllm_a2a_task' => 1, 'tx_nrllm_agentrun' => 1, 'tx_nrllm_agentrun_event' => 1];
        ProposalStatementHook::once('BEGIN', fn () => $this->change('tx_nrllm_agentrun', ['status' => 'completed'], ['uid' => self::RUN]));

        self::assertSame(0, $this->getService(AgentRunRepositoryInterface::class)->purgeUnfinishedOlderThan(2));
        self::assertSame($kept, $this->rowsOf(array_keys($kept)));
    }

    /**
     * Once the purge deletes, a store of another request has to wait, and then
     * finds no run.
     */
    #[Test]
    public function nobodyElseStoresWhileThePurgeDeletes(): void
    {
        $other   = $this->anotherConnection();
        $refused = 0;
        ProposalStatementHook::once('DELETE', static function () use ($other, &$refused): void {
            try {
                $other->update('tx_nrllm_agentrun', ['proposal' => 'A note'], ['uid' => self::RUN]);
            } catch (DriverException) {
                ++$refused;
            }
        });

        self::assertSame(1, $this->getService(AgentRunRepositoryInterface::class)->purgeOlderThan(2));
        $other->close();

        self::assertSame(1, $refused);
        self::assertSame(0, $this->runs());
    }

    #[Test]
    public function nothingIsStoredForARunThatIsGone(): void
    {
        self::assertSame(ProposalRefusal::FAILED, $this->storeFor('tt_content', self::IMAGE, 99));

        self::assertSame([], $this->versions());
    }

    /**
     * A text in every column of the run that can hold one, and in the rows the
     * purge deletes with it.
     */
    private function fillWithTexts(): void
    {
        $texts = [];
        foreach ($this->pool->getConnectionForTable('tx_nrllm_agentrun')->createSchemaManager()->listTableColumns('tx_nrllm_agentrun') as $column) {
            if (!in_array($column->getName(), ['uuid', 'status', 'proposal'], true) && ($column->getType() instanceof StringType || $column->getType() instanceof TextType)) {
                $texts[$column->getName()] = substr(self::SECRET, 0, $column->getLength() > 0 ? $column->getLength() : null);
            }
        }

        self::assertArrayHasKey('suspended_state', $texts);
        self::assertArrayHasKey('queued_request', $texts);
        self::assertArrayHasKey('answer', $texts);
        $this->change('tx_nrllm_agentrun', $texts, ['uid' => self::RUN]);
        $this->pool->getConnectionForTable('tx_nrllm_agentrun_event')->insert('tx_nrllm_agentrun_event', ['run' => self::RUN, 'payload' => self::SECRET]);
        $this->pool->getConnectionForTable('tx_nrllm_a2a_task')->insert('tx_nrllm_a2a_task', ['uid' => 1, 'task_id' => 't', 'run_uid' => self::RUN, 'history' => self::SECRET]);
        $this->pool->getConnectionForTable('tx_nrllm_a2a_event')->insert('tx_nrllm_a2a_event', ['task_uid' => 1, 'payload' => self::SECRET]);
    }

    /**
     * @return list<string> every table of this extension with a row that holds the text
     */
    private function tablesWithTheText(): array
    {
        $found = [];
        foreach ($this->pool->getConnectionForTable('tx_nrllm_agentrun')->createSchemaManager()->listTableNames() as $table) {
            if (str_starts_with($table, 'tx_nrllm_')
                && str_contains(serialize($this->pool->getConnectionForTable($table)->executeQuery('SELECT * FROM ' . $table)->fetchAllAssociative()), substr(self::SECRET, 0, 10))) {
                $found[] = $table;
            }
        }

        return $found;
    }

    /**
     * @param list<string> $tables
     *
     * @return array<string, int>
     */
    private function rowsOf(array $tables): array
    {
        return array_combine($tables, array_map(fn (string $table): int => $this->pool->getConnectionForTable($table)->count('*', $table, []), $tables));
    }

    #[Test]
    public function beforeTheDatabaseUpdateNothingIsStoredAndBothCommandsWork(): void
    {
        $connection = $this->pool->getConnectionForTable('tx_nrllm_agentrun');
        $this->change('tx_nrllm_agentrun', ['status' => 'completed'], ['uid' => self::RUN]);
        $connection->executeStatement('ALTER TABLE tx_nrllm_agentrun RENAME COLUMN proposal TO proposal_away');
        try {
            self::assertSame(ProposalRefusal::COLUMN, $this->storeFor('tt_content', self::TEXT));
            self::assertTrue($this->store->discard(self::RUN));
            $this->reap();
            $this->purge();
        } finally {
            $connection->executeStatement('ALTER TABLE tx_nrllm_agentrun RENAME COLUMN proposal_away TO proposal');
        }

        self::assertSame([], $this->versions());
        self::assertSame(0, $this->runs());
    }

    #[Test]
    public function storingAndDiscardingFlushTheEntriesOfThePage(): void
    {
        $cache = $this->getService(CacheManager::class)->getCache('rootline');
        $cache->set('below', ['Old title'], ['pageId_2']);
        $cache->set('other', ['Other'], ['pageId_1']);

        self::assertNull($this->storeFor('pages', 2));
        self::assertFalse($cache->has('below'));

        $version = array_search('pages:2', $this->versions(), true);
        $cache->set('below', [self::SECRET], ['pageId_' . substr((string) $version, 6)]);
        self::assertTrue($this->store->discard(self::RUN));
        self::assertFalse($cache->has('below'));
        self::assertTrue($cache->has('other'));
    }

    private function storeFor(string $table, int $uid, int $run = self::RUN, ?ToolInterface $tool = null): ?ProposalRefusal
    {
        return $this->call($table === 'pages' ? 'update_page_metadata' : 'update_content_element', $uid, [], self::WORKSPACE, $run, $tool);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function call(string $name, int $uid, array $fields, int $workspace, int $run = self::RUN, ?ToolInterface $tool = null): ?ProposalRefusal
    {
        $fields    = $fields !== [] ? $fields : ['header' => self::SECRET];
        $arguments = $name === 'update_page_metadata' ? ['uid' => $uid, 'title' => self::SECRET] : ['uid' => $uid, 'fields' => $fields];
        $tool ??= $this->getService(ToolRegistry::class)->get($name);
        self::assertInstanceOf(ToolInterface::class, $tool);

        return $this->store->store($run, new ToolCall('call_1', $name, $arguments), $tool, AiActorContext::backendUser(self::EDITOR, workspaceId: 0), $workspace);
    }

    /**
     * @param Closure(ToolCall, ToolExecutionContext): ToolResult $execute
     */
    private function tool(Closure $execute): ToolInterface
    {
        return new class ($execute) implements ToolInterface {
            /**
             * @param Closure(ToolCall, ToolExecutionContext): ToolResult $execute
             */
            public function __construct(private readonly Closure $execute) {}

            public function getSpec(): ToolSpec
            {
                return ToolSpec::function('update_content_element', 'A double.', ['type' => 'object']);
            }

            public function execute(array $arguments, ToolExecutionContext $context): ToolResult
            {
                return ($this->execute)(new ToolCall('call_1', 'update_content_element', $arguments), $context);
            }

            public function getGroup(): string
            {
                return 'content';
            }

            public function requiresAdmin(): bool
            {
                return false;
            }

            public function isEnabledByDefault(): bool
            {
                return false;
            }
        };
    }

    private function insertRun(int $uid, string $status): void
    {
        $this->pool->getConnectionForTable('tx_nrllm_agentrun')->insert('tx_nrllm_agentrun', ['uid' => $uid, 'uuid' => 'run-' . $uid, 'status' => $status, 'be_user' => self::EDITOR, 'crdate' => 1]);
    }

    /**
     * What a visitor reads of the live rows.
     *
     * @return list<array<string, mixed>>
     */
    private function liveTexts(): array
    {
        $rows = [];
        foreach (['pages' => 'uid, title, media', 'tt_content' => 'uid, pid, header, subheader, image', 'sys_file_reference' => 'uid, uid_foreign, title, deleted'] as $table => $columns) {
            $rows = [...$rows, ...$this->pool->getConnectionForTable($table)->executeQuery('SELECT ' . $columns . ' FROM ' . $table . ' WHERE t3ver_wsid = 0 ORDER BY uid')->fetchAllAssociative()];
        }

        return $rows;
    }

    private function assertNothingLeft(): void
    {
        self::assertSame([], $this->versions());
        self::assertSame('', $this->column());
    }

    private function column(int $run = self::RUN): string
    {
        return $this->value('tx_nrllm_agentrun', 'proposal', ['uid' => $run]);
    }

    private function runs(): int
    {
        return $this->pool->getConnectionForTable('tx_nrllm_agentrun')->count('*', 'tx_nrllm_agentrun', []);
    }
}

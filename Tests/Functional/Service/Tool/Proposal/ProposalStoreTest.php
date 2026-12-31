<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool\Proposal;

use Closure;
use Netresearch\NrLlm\Command\PurgePrivacyDataCommand;
use Netresearch\NrLlm\Command\ReapStaleAgentRunsCommand;
use Netresearch\NrLlm\Domain\Enum\ProposalRefusal;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Domain\ValueObject\StoredProposal;
use Netresearch\NrLlm\Domain\ValueObject\ToolCall;
use Netresearch\NrLlm\Domain\ValueObject\ToolResult;
use Netresearch\NrLlm\Domain\ValueObject\ToolSpec;
use Netresearch\NrLlm\Service\Tool\ActingBackendUserResolver;
use Netresearch\NrLlm\Service\Tool\AgentRunRepository;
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
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Cache\Backend\Typo3DatabaseBackend;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Schema\Capability\TcaSchemaCapability;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;

/**
 * Storing a proposal as versions in the proposal workspace and discarding it
 * (ADR-327), as an editor who is a member of that workspace and no
 * administrator. "Nothing left" reads every versioned table.
 */
#[CoversClass(ProposalStore::class)]
#[CoversClass(StoredProposal::class)]
#[CoversClass(ReapStaleAgentRunsCommand::class)]
#[CoversClass(PurgePrivacyDataCommand::class)]
#[CoversClass(AgentRunRepository::class)]
final class ProposalStoreTest extends AbstractFunctionalTestCase
{
    /** @var non-empty-string[] */
    protected array $coreExtensionsToLoad = ['extbase', 'fluid', 'frontend', 'seo', 'workspaces'];

    /** @var array<string, mixed> */
    protected array $configurationToUseInTestInstance = [
        // The testing framework switches this cache off.
        'SYS' => ['caching' => ['cacheConfigurations' => ['rootline' => ['backend' => Typo3DatabaseBackend::class]]]],
    ];

    private const WORKSPACE = 1;

    private const EDITOR = 2;

    private const RUN = 7;

    private const SECRET = 'Unread proposal text';

    private const TEXT = 30;

    private const IMAGE = 31;

    private const IMAGE_AND_TRANSLATION = 32;

    private const TRANSLATION = 33;

    /** @var list<string> */
    private array $logged = [];

    private ConnectionPool $pool;

    private ProposalStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pool = $this->getService(ConnectionPool::class);
        $this->importFixture('BeUsers.csv');
        $this->importCSVDataSet(__DIR__ . '/Fixtures/Proposals.csv');
        $languages = '';
        foreach (['English' => '/', 'Deutsch' => '/de/'] as $title => $base) {
            $languages .= sprintf("  -\n    title: %s\n    enabled: true\n    languageId: %d\n    base: %s\n    locale: en_US.UTF-8\n", $title, $base === '/' ? 0 : 1, $base);
        }

        foreach ([Environment::getConfigPath() . '/sites/main', $this->instancePath . '/typo3conf/sites/main'] as $directory) {
            if (!is_dir($directory)) {
                mkdir($directory, 0o777, true);
            }

            file_put_contents($directory . '/config.yaml', "rootPageId: 1\nbase: 'http://localhost/'\nlanguages:\n" . $languages);
        }

        $GLOBALS['LANG'] = $this->getService(LanguageServiceFactory::class)->create('default');
        $this->change('be_users', ['usergroup' => '1', 'db_mountpoints' => '1', 'options' => 3], ['uid' => self::EDITOR]);
        $this->insertRun(self::RUN, 'failed');
        // The request's own user works in live, as in a live chat.
        $this->setUpBackendUser(self::EDITOR);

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
        $this->store = new ProposalStore(
            $this->pool,
            new ActingBackendUserResolver(),
            new WorkerWriteEnvironment($this->getService(LanguageServiceFactory::class)),
            $this->getService(CacheManager::class),
            $logger,
        );
    }

    protected function tearDown(): void
    {
        self::assertStringNotContainsString(self::SECRET, implode("\n", $this->logged), 'a text of the proposal was logged');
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
        $nothing   = static function (): void {};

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
     * A hook committed and the process died: the note names the record only.
     */
    #[Test]
    #[DataProvider('discardersOfACutOffStore')]
    public function aCutOffStoreIsDiscardedAndAPersonsVersionsOnThePageStay(bool $byTheCommand, bool $partly = false): void
    {
        $this->change('tx_nrllm_agentrun', ['proposal' => (new StoredProposal(1, 'tt_content', self::IMAGE_AND_TRANSLATION, 2))->toJson()], ['uid' => self::RUN]);
        $this->writeInTheWorkspace(self::IMAGE_AND_TRANSLATION);
        self::assertSame($this->sorted(['tt_content:32', 'tt_content:42', 'sys_file_reference:52', 'sys_file_reference:53']), $this->sorted(array_values($this->versions())));
        if ($partly) {
            // An earlier discard got as far as the element.
            $this->pool->getConnectionForTable('tt_content')->delete('tt_content', ['t3ver_wsid' => 1, 't3ver_oid' => self::IMAGE_AND_TRANSLATION]);
        }

        $ofTheRun = $this->versions();
        $this->writeInTheWorkspace(self::IMAGE);
        $ofAPerson = array_diff_key($this->versions(), $ofTheRun);
        self::assertSame(['sys_file_reference:51', 'tt_content:31'], $this->sorted(array_values($ofAPerson)));

        $byTheCommand ? $this->reap() : self::assertTrue($this->store->discard(self::RUN));

        self::assertSame($ofAPerson, $this->versions());
        self::assertSame('', $this->column());
        if (!$byTheCommand) {
            self::assertCount(1, $this->logged);
            self::assertStringContainsString('[run] => ' . self::RUN, $this->logged[0]);
        }
    }

    /**
     * @return iterable<string, array{0: bool, 1?: bool}>
     */
    public static function discardersOfACutOffStore(): iterable
    {
        yield 'the run itself' => [false];
        yield 'the clean-up command' => [true];
        yield 'the run itself, a second time' => [false, true];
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

    #[Test]
    #[DataProvider('purgedStates')]
    public function thePurgeKeepsARunWhoseProposalItCannotDiscard(string $status): void
    {
        $this->change('tx_nrllm_agentrun', ['status' => $status, 'proposal' => 'not readable'], ['uid' => self::RUN]);
        $this->insertRun(8, $status);

        self::assertStringContainsString('1 agent run(s) kept', $this->purge());
        self::assertSame(1, $this->runs());
        self::assertSame('not readable', $this->column());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function purgedStates(): iterable
    {
        yield 'finished' => ['completed'];
        yield 'waiting' => ['waiting_for_approval'];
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

    /**
     * @param array<string, mixed> $values merged into the global configuration
     *
     * @return array<string, mixed> what it holds then
     */
    private function configure(string $name, array $values): array
    {
        $current = $GLOBALS[$name] ?? null;
        self::assertIsArray($current);
        $GLOBALS[$name] = array_filter(array_replace_recursive($current, $values), is_string(...), ARRAY_FILTER_USE_KEY);

        return $GLOBALS[$name];
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $where
     */
    private function change(string $table, array $values, array $where): void
    {
        $this->pool->getConnectionForTable($table)->update($table, $values, $where);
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
        $arguments = $name === 'update_page_metadata' ? ['uid' => $uid, 'title' => self::SECRET] : ['uid' => $uid, 'fields' => $fields === [] ? ['header' => self::SECRET] : $fields];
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

    /**
     * A write in the proposal workspace past the store.
     */
    private function writeInTheWorkspace(int $element): void
    {
        $user = (new ActingBackendUserResolver())->resolve(AiActorContext::backendUser(self::EDITOR, workspaceId: self::WORKSPACE));
        self::assertNotNull($user);
        $result = $this->getService(ToolRegistry::class)->get('update_content_element')?->execute(['uid' => $element, 'fields' => ['header' => self::SECRET]], ToolExecutionContext::fromBackendUser($user));
        self::assertFalse($result?->isError);
    }

    private function insertRun(int $uid, string $status): void
    {
        $this->pool->getConnectionForTable('tx_nrllm_agentrun')->insert('tx_nrllm_agentrun', ['uid' => $uid, 'uuid' => 'run-' . $uid, 'status' => $status, 'be_user' => self::EDITOR, 'crdate' => 1]);
    }

    private function reap(): void
    {
        (new CommandTester($this->getService(ReapStaleAgentRunsCommand::class)))->execute([]);
    }

    private function purge(): string
    {
        $tester = new CommandTester($this->getService(PurgePrivacyDataCommand::class));
        $tester->execute([]);

        return $tester->getDisplay();
    }

    /**
     * Every row of every versioned table in the workspace, with its live row.
     *
     * @return array<string, string>
     */
    private function versions(): array
    {
        $versions = [];
        foreach ($this->getService(TcaSchemaFactory::class)->all() as $table => $schema) {
            if (!$schema->hasCapability(TcaSchemaCapability::Workspace)) {
                continue;
            }

            foreach ($this->pool->getConnectionForTable($table)->executeQuery('SELECT uid, t3ver_oid FROM ' . $table . ' WHERE t3ver_wsid > 0')->fetchAllKeyValue() as $uid => $live) {
                self::assertIsNumeric($live);
                $versions[$table . ':' . $uid] = $table . ':' . $live;
            }
        }

        return $versions;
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

    /**
     * @param array<string, int> $where
     */
    private function value(string $table, string $column, array $where): string
    {
        $value = $this->pool->getConnectionForTable($table)->select([$column], $table, $where)->fetchOne();

        return is_scalar($value) ? (string) $value : '';
    }

    private function runs(): int
    {
        return $this->pool->getConnectionForTable('tx_nrllm_agentrun')->count('*', 'tx_nrllm_agentrun', []);
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}

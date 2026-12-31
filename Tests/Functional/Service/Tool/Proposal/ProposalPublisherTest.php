<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool\Proposal;

use Closure;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Netresearch\NrLlm\Domain\Enum\ProposalRefusal;
use Netresearch\NrLlm\Domain\Enum\WriteCompleteness;
use Netresearch\NrLlm\Domain\Enum\WriteKind;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Domain\ValueObject\ObservedChange;
use Netresearch\NrLlm\Domain\ValueObject\StoredProposal;
use Netresearch\NrLlm\Domain\ValueObject\ToolCall;
use Netresearch\NrLlm\Service\Tool\ActingBackendUserResolver;
use Netresearch\NrLlm\Service\Tool\ActingBackendUserResolverInterface;
use Netresearch\NrLlm\Service\Tool\Change\ToolChangeCollector;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalPublisher;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalRows;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalStore;
use Netresearch\NrLlm\Service\Tool\ToolInterface;
use Netresearch\NrLlm\Service\Tool\ToolRegistry;
use Netresearch\NrLlm\Service\Tool\WorkerWriteEnvironment;
use Netresearch\NrLlm\Tests\Functional\AbstractFunctionalTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use RuntimeException;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\Backend\Typo3DatabaseBackend;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\DataHandling\History\RecordHistoryStore;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;

/**
 * Publishing a stored proposal (ADR-327): exactly the stored versions become
 * live, or nothing does. As an editor who is a member of the workspace and no
 * administrator.
 */
#[CoversClass(ProposalPublisher::class)]
#[CoversClass(ProposalRows::class)]
final class ProposalPublisherTest extends AbstractFunctionalTestCase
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

    private const IN_PART = 'is live, at least in part';

    private const NOTHING = 'nothing was published';

    private ProposalStore $store;

    private ProposalPublisher $publisher;

    /** @var (Closure(): void)|null what happens after the check and before the first write */
    private ?Closure $resolved = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importProposalFixture();
        // An order core would number anew: publishing keeps it.
        $this->change('sys_file_reference', ['sorting_foreign' => 256], ['uid' => 51]);
        $this->pool->getConnectionForTable('tx_nrllm_agentrun')->insert('tx_nrllm_agentrun', ['uid' => self::RUN, 'uuid' => 'run-7', 'status' => 'running', 'be_user' => self::EDITOR]);
        $this->configure('TYPO3_CONF_VARS', ['SC_OPTIONS' => ['t3lib/class.t3lib_tcemain.php' => ['processCmdmapClass' => ['proposal_test' => ProposalPublishHook::class]]]]);

        $rows        = new ProposalRows($this->pool, $this->getService(CacheManager::class), new NullLogger());
        $environment = new WorkerWriteEnvironment($this->getService(LanguageServiceFactory::class));
        $this->store = new ProposalStore($this->pool, new ActingBackendUserResolver(), $environment, $rows, new NullLogger());
        $resolver    = new class (new ActingBackendUserResolver(), function (): void {
            if ($this->resolved instanceof Closure) {
                ($this->resolved)();
            }
        }) implements ActingBackendUserResolverInterface {
            /**
             * @param Closure(): void $before
             */
            public function __construct(private readonly ActingBackendUserResolver $users, private readonly Closure $before) {}

            public function resolve(AiActorContext $actor): ?BackendUserAuthentication
            {
                ($this->before)();

                return $this->users->resolve($actor);
            }
        };
        $this->publisher = new ProposalPublisher($this->pool, $resolver, $environment, $rows, new NullLogger());
    }

    protected function tearDown(): void
    {
        ProposalPublishHook::$published = null;
        ProposalPublishHook::$staged    = null;
        ProposalStatementHook::$before  = null;
        ToolChangeCollector::reset();
        unset($GLOBALS['LANG'], $GLOBALS['BE_USER']);
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function kindsOfRecords(): iterable
    {
        yield 'text' => ['tt_content', self::TEXT];
        yield 'image' => ['tt_content', self::IMAGE];
        yield 'translation' => ['tt_content', self::TRANSLATION];
        yield 'image and a translation with its own image' => ['tt_content', self::IMAGE_AND_TRANSLATION];
        yield 'page with an image and a translation' => ['pages', 2];
    }

    #[Test]
    #[DataProvider('kindsOfRecords')]
    public function exactlyTheStoredVersionsBecomeLive(string $table, int $uid): void
    {
        $column = $table === 'pages' ? 'title' : 'header';
        $before = $this->liveRows();
        $this->storeProposal($table, $uid);
        self::assertNull($this->publisher->lost(self::RUN));

        ToolChangeCollector::arm();
        $result  = $this->publisher->publish(self::RUN, $this->callFor($table, $uid));
        $changes = ToolChangeCollector::take($result->writeTarget);

        self::assertFalse($result->isError, $result->content);
        self::assertSame(WriteCompleteness::COMPLETE, $result->writeCompleteness);
        self::assertSame(WriteKind::UPDATED, $result->writeKind);
        self::assertSame($table . ':' . $uid, (string) $result->writeTarget);
        self::assertStringContainsString($column, $result->content);
        self::assertStringNotContainsString(self::SECRET, $result->content);

        $before[$table . ':' . $uid][$column] = self::SECRET;
        self::assertSame($this->plain($before), $this->plain($this->liveRows()));
        self::assertSame([], $this->versions());
        self::assertSame('', $this->value('tx_nrllm_agentrun', 'proposal', ['uid' => self::RUN]));
        self::assertSame([$table . ':' . $uid => 0], $this->changed($changes->changes, $table));
        self::assertSame(1, $this->liveHistoryOf($table, $uid, RecordHistoryStore::ACTION_PUBLISH));
        self::assertSame(0, $this->liveHistoryOf($table, $uid, RecordHistoryStore::ACTION_MODIFY), 'the tool ran again');
    }

    /**
     * Whoever changed what was shown, nothing is published, and the answer
     * names the cause.
     *
     * @param Closure(self): void $edit
     */
    #[Test]
    #[DataProvider('editsSinceStoring')]
    public function anEditSinceStoringPublishesNothing(string $table, int $uid, Closure $edit, ProposalRefusal $cause, string $named): void
    {
        $this->storeProposal($table, $uid);
        $edit($this);
        $live     = $this->liveRows();
        $versions = $this->versions();

        self::assertSame($cause, $this->publisher->lost(self::RUN));
        $result = $this->publisher->publish(self::RUN, $this->callFor($table, $uid));

        self::assertTrue($result->isError);
        self::assertStringContainsString($named, $result->content);
        self::assertSame($live, $this->liveRows());
        self::assertSame($versions, $this->versions());
    }

    /**
     * @return iterable<string, array{string, int, Closure(self): void, ProposalRefusal, string}>
     */
    public static function editsSinceStoring(): iterable
    {
        foreach (self::kindsOfRecords() as $kind => [$table, $uid]) {
            $column = $table === 'pages' ? 'description' : 'subheader';
            yield 'live record, ' . $kind => [$table, $uid, static fn (self $test) => $test->change($table, [$column => 'By an editor'], ['uid' => $uid]), ProposalRefusal::LIVE_CHANGED, 'the live record changed'];
            yield 'version, ' . $kind => [$table, $uid, static fn (self $test) => $test->change($table, [$column => 'By a member'], ['t3ver_oid' => $uid, 't3ver_wsid' => self::WORKSPACE]), ProposalRefusal::VERSION_CHANGED, 'the stored version changed'];
        }

        yield 'live file reference' => ['tt_content', self::IMAGE, static fn (self $test) => $test->change('sys_file_reference', ['title' => 'By an editor'], ['uid' => 51]), ProposalRefusal::LIVE_CHANGED, 'the live record changed'];
        yield 'version of a file reference' => ['tt_content', self::IMAGE, static fn (self $test) => $test->change('sys_file_reference', ['title' => 'By a member'], ['t3ver_oid' => 51]), ProposalRefusal::VERSION_CHANGED, 'the stored version changed'];
        yield 'version that was discarded' => ['tt_content', self::TEXT, static function (self $test): void {
            $test->pool->getConnectionForTable('tt_content')->delete('tt_content', ['t3ver_oid' => self::TEXT]);
        }, ProposalRefusal::VERSION_CHANGED, 'the stored version changed'];
        yield 'proposal that a newer one replaced' => ['tt_content', self::TEXT, static function (self $test): void {
            $test->store->discard(self::RUN);
        }, ProposalRefusal::REPLACED, 'replaced'];
        yield 'note of a store that was cut off' => ['tt_content', self::TEXT, static function (self $test): void {
            $test->change('tx_nrllm_agentrun', ['proposal' => (new StoredProposal(self::WORKSPACE, 'tt_content', self::TEXT, 2))->toJson()], ['uid' => self::RUN]);
        }, ProposalRefusal::REPLACED, 'replaced'];
    }

    /**
     * An update adds a column while a proposal waits. Then exactly what was
     * shown goes live, or the card is shown again.
     *
     * @param array<string, int> $edited the row somebody used the new column in
     */
    #[Test]
    #[DataProvider('usesOfAnAddedColumn')]
    public function aColumnThatAnUpdateAddedDoesNotGoLiveUnseen(array $edited, ?ProposalRefusal $cause): void
    {
        $before = $this->liveRows();
        $this->storeProposal('tt_content', self::IMAGE);
        $connection = $this->pool->getConnectionForTable('tt_content');
        $connection->executeStatement("ALTER TABLE tt_content ADD COLUMN tx_test_new varchar(100) DEFAULT '' NOT NULL");
        try {
            if ($edited !== []) {
                $this->change('tt_content', ['tx_test_new' => 'Used'], $edited);
            }

            $live = $this->liveRows();

            self::assertSame($cause, $this->publisher->lost(self::RUN));
            $result = $this->publisher->publish(self::RUN, $this->callFor('tt_content', self::IMAGE));

            self::assertSame($cause instanceof ProposalRefusal, $result->isError, $result->content);
            if ($cause instanceof ProposalRefusal) {
                self::assertSame($live, $this->liveRows());
            } else {
                $before['tt_content:31']['header'] = self::SECRET;
                self::assertSame($this->plain($before), $this->plain(array_map(static fn (array $row): array => array_diff_key($row, ['tx_test_new' => 0]), $this->liveRows())));
            }
        } finally {
            $connection->executeStatement('ALTER TABLE tt_content DROP COLUMN tx_test_new');
        }
    }

    /**
     * @return iterable<string, array{array<string, int>, ?ProposalRefusal}>
     */
    public static function usesOfAnAddedColumn(): iterable
    {
        yield 'nobody used it' => [[], null];
        yield 'an editor used it in the live record' => [['uid' => self::IMAGE], ProposalRefusal::LIVE_CHANGED];
        yield 'a member used it in the version' => [['t3ver_oid' => self::IMAGE], ProposalRefusal::VERSION_CHANGED];
    }

    #[Test]
    public function whatCannotBeComparedIsNotPublished(): void
    {
        $this->storeProposal('tt_content', self::IMAGE);
        $live = $this->liveRows();
        $this->configure('TYPO3_CONF_VARS', ['SYS' => ['encryptionKey' => 'another key']]);

        self::assertSame(ProposalRefusal::NOT_COMPARABLE, $this->publisher->lost(self::RUN));
        $result = $this->publisher->publish(self::RUN, $this->callFor('tt_content', self::IMAGE));

        self::assertTrue($result->isError);
        self::assertStringContainsString('cannot be compared', $result->content);
        self::assertSame($live, $this->liveRows());
    }

    /**
     * A visitor changes SYS_LASTCHANGED by opening the page, and a sort order
     * is no part of the proposal.
     */
    #[Test]
    public function whatIsNoEditDoesNotAskAgain(): void
    {
        $this->storeProposal('pages', 2);
        $this->change('pages', ['SYS_LASTCHANGED' => 99, 'tstamp' => 98, 'sorting' => 97], ['uid' => 2]);

        self::assertNull($this->publisher->lost(self::RUN));
    }

    /**
     * What an extension or a lost right does while publishing: every row is as
     * before, the versions are still there, and the run's list of changes
     * names nothing.
     *
     * @param Closure(self, int): void $arrange
     */
    #[Test]
    #[DataProvider('failuresWhilePublishing')]
    public function aFailureWhilePublishingIsTakenBack(string $table, int $uid, Closure $arrange, string $named): void
    {
        $this->storeProposal($table, $uid);
        $arrange($this, $uid);
        $live     = $this->liveRows();
        $versions = $this->versions();
        $column   = $this->value('tx_nrllm_agentrun', 'proposal', ['uid' => self::RUN]);

        ToolChangeCollector::arm();
        $result  = $this->publisher->publish(self::RUN, $this->callFor($table, $uid));
        $changes = ToolChangeCollector::take();

        self::assertTrue($result->isError, $result->content);
        self::assertStringContainsString($named, $result->content);
        self::assertStringNotContainsString(self::SECRET, $result->content);
        self::assertSame($live, $this->liveRows());
        self::assertSame($versions, $this->versions());
        self::assertSame($column, $this->value('tx_nrllm_agentrun', 'proposal', ['uid' => self::RUN]));
        self::assertSame([], $changes->changes);
    }

    /**
     * @return iterable<string, array{string, int, Closure(self, int): void, string}>
     */
    public static function failuresWhilePublishing(): iterable
    {
        $sets = static fn (string $table, string $column, ?int $row = null): Closure => static function (self $test, int $uid) use ($table, $column, $row): void {
            ProposalPublishHook::$published = static fn () => $test->change($table, [$column => self::SECRET], ['uid' => $row ?? $uid]);
        };
        foreach (self::kindsOfRecords() as $kind => [$table, $uid]) {
            $column = $table === 'pages' ? 'description' : 'subheader';
            yield 'a hook changes the record, ' . $kind => [$table, $uid, $sets($table, $column), $column];
        }

        yield 'a hook changes a file reference' => ['tt_content', self::IMAGE, $sets('sys_file_reference', 'title', 51), 'title'];
        yield 'a hook breaks' => ['tt_content', self::IMAGE, static function (): void {
            ProposalPublishHook::$published = static fn (): never => throw new RuntimeException(self::SECRET, 1799990005);
        }, 'publishing failed'];
        yield 'the user may not publish any more' => ['tt_content', self::IMAGE, static fn (self $test) => $test->change('be_groups', ['workspace_perms' => 0], ['uid' => 1]), 'TYPO3 refused'];
        yield 'the user may not change file references any more' => ['tt_content', self::IMAGE, static fn (self $test) => $test->change('be_groups', ['tables_modify' => 'tt_content,pages'], ['uid' => 1]), 'TYPO3 refused'];
        yield 'the user is no member any more, the approver is an administrator' => ['tt_content', self::TEXT, static function (self $test): void {
            $test->change('sys_workspace', ['members' => ''], ['uid' => self::WORKSPACE]);
            $test->setUpBackendUser(1)->setTemporaryWorkspace(self::WORKSPACE);
        }, 'TYPO3 refused'];
        yield 'no transaction covers the tables' => ['tt_content', self::TEXT, static function (self $test): void {
            $test->configure('TYPO3_CONF_VARS', ['DB' => ['TableMapping' => ['tx_other' => 'Other']]]);
        }, 'transaction'];
    }

    /**
     * On MySQL and MariaDB a hook can end the transaction. What is live then
     * stays, and the answer says so instead of calling it undone.
     */
    #[Test]
    public function aChangeThatCannotBeTakenBackIsReported(): void
    {
        $this->storeProposal('tt_content', self::TEXT);
        ProposalPublishHook::$published = function (): void {
            $this->change('tt_content', ['subheader' => 'By a hook'], ['uid' => self::TEXT]);
            $this->pool->getConnectionForTable('tt_content')->executeStatement('COMMIT');
        };

        $result = $this->publisher->publish(self::RUN, $this->callFor('tt_content', self::TEXT));

        self::assertSame(self::SECRET, $this->value('tt_content', 'header', ['uid' => self::TEXT]));
        self::assertFalse($result->isError);
        self::assertSame(WriteCompleteness::PARTIAL, $result->writeCompleteness);
        self::assertSame('tt_content:30', (string) $result->writeTarget);
        self::assertStringContainsString(self::IN_PART, $result->content);
        self::assertStringContainsString('subheader', $result->content);
    }

    /**
     * What was compared is what is published: an edit after the comparison is
     * found, whoever of the same request makes it.
     *
     * @param array<string, int> $where
     */
    #[Test]
    #[DataProvider('editsWhilePublishing')]
    public function anEditAfterTheCheckPublishesNothing(string $table, array $where, bool $whenStaged): void
    {
        $this->storeProposal('tt_content', self::IMAGE);
        $live     = $this->liveRows();
        $versions = $this->versions();
        $edit     = function () use ($table, $where): void {
            $this->change($table, [$table === 'tt_content' ? 'subheader' : 'title' => 'By an editor'], $where);
        };
        if ($whenStaged) {
            ProposalPublishHook::$staged = $edit;
        } else {
            $this->resolved = $edit;
        }

        $published                      = 0;
        ProposalPublishHook::$published = static function () use (&$published): void {
            ++$published;
        };

        $result = $this->publisher->publish(self::RUN, $this->callFor('tt_content', self::IMAGE));

        self::assertTrue($result->isError, $result->content);
        self::assertStringContainsString(isset($where['uid']) ? 'the live record changed' : 'the stored version changed', $result->content);
        self::assertSame(0, $published, 'published, and only then refused');
        self::assertSame($live, $this->liveRows());
        self::assertSame($versions, $this->versions());
    }

    /**
     * @return iterable<string, array{string, array<string, int>, bool}>
     */
    public static function editsWhilePublishing(): iterable
    {
        foreach (self::rowsOfTheImage() as $row => [$table, $where]) {
            yield $row . ', before the first write' => [$table, $where, false];
            yield $row . ', when the stage is set' => [$table, $where, true];
        }
    }

    /**
     * @return iterable<string, array{string, array<string, int>}>
     */
    public static function rowsOfTheImage(): iterable
    {
        yield 'version' => ['tt_content', ['t3ver_oid' => self::IMAGE, 't3ver_wsid' => self::WORKSPACE]];
        yield 'live record' => ['tt_content', ['uid' => self::IMAGE]];
        yield 'version of a file reference' => ['sys_file_reference', ['t3ver_oid' => 51]];
        yield 'live file reference' => ['sys_file_reference', ['uid' => 51]];
    }

    /**
     * Another request has to wait until publishing ended, so its edit is never
     * overwritten: SQLite lets one connection write at a time, the other
     * databases lock the rows.
     *
     * @param array<string, int> $where
     */
    #[Test]
    #[DataProvider('rowsOfTheImage')]
    public function nobodyElseEditsWhilePublishing(string $table, array $where): void
    {
        $this->storeProposal('tt_content', self::IMAGE);
        $other          = $this->anotherConnection();
        $refused        = 0;
        $this->resolved = static function () use ($other, $table, $where, &$refused): void {
            foreach ([[$table, ['pid' => 1], $where], ['tx_nrllm_agentrun', ['proposal' => ''], ['uid' => self::RUN]]] as [$edited, $values, $row]) {
                try {
                    $other->update($edited, $values, $row);
                } catch (DriverException) {
                    ++$refused;
                }
            }
        };

        $result = $this->publisher->publish(self::RUN, $this->callFor('tt_content', self::IMAGE));
        $other->close();

        self::assertSame(2, $refused);
        self::assertSame(WriteCompleteness::COMPLETE, $result->writeCompleteness, $result->content);
    }

    /**
     * When the database ended the transaction, the answer says what the rows
     * say.
     *
     * @param Closure(self): void $arrange
     */
    #[Test]
    #[DataProvider('endsOfTheTransaction')]
    public function theAnswerIsWhatTheRowsSay(Closure $arrange, bool $live, int $waiting, string $named): void
    {
        $this->storeProposal('tt_content', self::IMAGE);
        $before = $this->value('tt_content', 'header', ['uid' => self::IMAGE]);
        $arrange($this);

        ToolChangeCollector::arm();
        $result                        = $this->publisher->publish(self::RUN, $this->callFor('tt_content', self::IMAGE));
        ProposalStatementHook::$before = null;
        $changes                       = ToolChangeCollector::take($result->writeTarget);

        self::assertSame($live ? self::SECRET : $before, $this->value('tt_content', 'header', ['uid' => self::IMAGE]));
        self::assertCount($waiting, $this->versions());
        self::assertStringContainsString($named, $result->content);
        self::assertStringNotContainsString(self::SECRET, $result->content);
        self::assertSame($live ? ['tt_content:31' => 0] : [], $this->changed($changes->changes, 'tt_content'));
        self::assertSame($named === self::NOTHING, $result->isError);
        self::assertSame($named === self::NOTHING ? '' : 'tt_content:31', (string) $result->writeTarget);
        self::assertSame($named === self::NOTHING ? null : WriteCompleteness::PARTIAL, $result->writeCompleteness);
    }

    /**
     * @return iterable<string, array{Closure(self): void, bool, int, string}>
     */
    public static function endsOfTheTransaction(): iterable
    {
        $sql = static function (self $test, string ...$statements): void {
            foreach ($statements as $statement) {
                $test->pool->getConnectionForTable('tt_content')->executeStatement($statement);
            }
        };
        // Without its marker, the commit cannot tell whether the changes are stored.
        $stored = static fn (self $test) => $sql($test, "DELETE FROM sys_registry WHERE entry_namespace = 'tx_nrllm_scope'", 'COMMIT');
        yield 'commit fails, the changes are stored' => [static fn (self $test) => ProposalStatementHook::once('RELEASE SAVEPOINT', static fn () => $stored($test)), true, 0, self::IN_PART];
        yield 'commit fails, the changes are gone' => [static fn (self $test) => ProposalStatementHook::once('RELEASE SAVEPOINT', static fn () => $sql($test, 'ROLLBACK')), false, 2, self::NOTHING];
        yield 'commit fails, the changes are stored, no row can be read' => [static fn (self $test) => ProposalStatementHook::once('RELEASE SAVEPOINT', static function () use ($stored, $test): void {
            $stored($test);
            ProposalStatementHook::$before = static fn (): never => throw new RuntimeException(self::SECRET, 1799990006);
        }), true, 0, 'It is unknown whether'];
        yield 'an extension commits after the first of two versions' => [static function (self $test) use ($sql): void {
            ProposalPublishHook::$published = static function () use ($sql, $test): never {
                $sql($test, 'COMMIT');
                throw new RuntimeException(self::SECRET, 1799990007);
            };
        }, true, 1, self::IN_PART];
        yield 'an extension commits before the first version is live' => [static function (self $test) use ($sql): void {
            ProposalPublishHook::$staged = static function () use ($sql, $test): never {
                $sql($test, 'COMMIT');
                throw new RuntimeException(self::SECRET, 1799990008);
            };
        }, false, 2, self::NOTHING];
        foreach (['the live record' => ['uid' => self::IMAGE], 'a version' => ['t3ver_oid' => self::IMAGE]] as $row => $where) {
            yield 'an extension edits ' . $row . ' and commits before the first version is live' => [static function (self $test) use ($sql, $where): void {
                ProposalPublishHook::$staged = static function () use ($sql, $test, $where): never {
                    $test->change('tt_content', isset($where['uid']) ? ['subheader' => 'By a hook'] : ['t3ver_wsid' => 0], $where);
                    $sql($test, 'COMMIT');
                    throw new RuntimeException(self::SECRET, 1799990009);
                };
            }, false, isset($where['uid']) ? 2 : 1, self::IN_PART];
        }

        yield 'an edit before publishing, and it cannot be rolled back' => [static function (self $test) use ($sql): void {
            $test->change('tt_content', ['subheader' => 'By an editor'], ['uid' => self::IMAGE]);
            ProposalStatementHook::once('ROLLBACK TO', static fn () => $sql($test, 'COMMIT'));
        }, false, 2, self::NOTHING];
    }

    #[Test]
    public function publishingFlushesTheEntriesOfThePage(): void
    {
        $this->storeProposal('pages', 2);
        $version = array_search('pages:2', $this->versions(), true);
        $cache   = $this->getService(CacheManager::class)->getCache('rootline');
        $cache->set('below', [self::SECRET], ['pageId_' . substr((string) $version, 6)]);

        self::assertFalse($this->publisher->publish(self::RUN, $this->callFor('pages', 2))->isError);
        self::assertFalse($cache->has('below'));
    }

    #[Test]
    public function aChangeThatStaysLiveFlushesTheEntriesOfThePage(): void
    {
        $this->storeProposal('pages', 2);
        $version = array_search('pages:2', $this->versions(), true);
        $cache   = $this->getService(CacheManager::class)->getCache('rootline');
        $cache->set('below', [self::SECRET], ['pageId_' . substr((string) $version, 6)]);
        ProposalPublishHook::$published = function (): never {
            $this->pool->getConnectionForTable('pages')->executeStatement('COMMIT');
            throw new RuntimeException(self::SECRET, 1799990010);
        };

        self::assertStringContainsString(self::IN_PART, $this->publisher->publish(self::RUN, $this->callFor('pages', 2))->content);
        self::assertFalse($cache->has('below'));
    }

    private function anotherConnection(): Connection
    {
        $database    = $this->configure('TYPO3_CONF_VARS', [])['DB'] ?? null;
        $connections = is_array($database) ? ($database['Connections'] ?? null) : null;
        self::assertIsArray($connections);
        $this->configure('TYPO3_CONF_VARS', ['DB' => ['Connections' => ['Other' => $connections['Default']]]]);
        $other    = $this->pool->getConnectionByName('Other');
        $platform = $other->getDatabasePlatform();
        $other->executeStatement(match (true) {
            $platform instanceof SQLitePlatform     => 'PRAGMA busy_timeout = 100',
            $platform instanceof PostgreSQLPlatform => "SET lock_timeout = '1s'",
            default                                 => 'SET SESSION innodb_lock_wait_timeout = 1',
        });

        return $other;
    }

    private function storeProposal(string $table, int $uid): void
    {
        $call = $this->callFor($table, $uid);
        $tool = $this->getService(ToolRegistry::class)->get($call->name);
        self::assertInstanceOf(ToolInterface::class, $tool);
        self::assertNull($this->store->store(self::RUN, $call, $tool, AiActorContext::backendUser(self::EDITOR, workspaceId: 0), self::WORKSPACE));
    }

    private function callFor(string $table, int $uid): ToolCall
    {
        return $table === 'pages'
            ? new ToolCall('c1', 'update_page_metadata', ['uid' => $uid, 'title' => self::SECRET])
            : new ToolCall('c1', 'update_content_element', ['uid' => $uid, 'fields' => ['header' => self::SECRET]]);
    }

    /**
     * Every live row a proposal can touch, whole but for the time stamps.
     *
     * @return array<string, array<string, mixed>>
     */
    private function liveRows(): array
    {
        $rows = [];
        foreach (['pages', 'tt_content', 'sys_file_reference'] as $table) {
            foreach ($this->pool->getConnectionForTable($table)->executeQuery('SELECT * FROM ' . $table . ' WHERE t3ver_wsid = 0 ORDER BY uid')->fetchAllAssociative() as $row) {
                self::assertIsNumeric($row['uid']);
                $rows[$table . ':' . $row['uid']] = array_diff_key($row, ['tstamp' => 0, 'SYS_LASTCHANGED' => 0]);
            }
        }

        return $rows;
    }

    /**
     * Core writes an empty column of a version in the form the field type asks
     * for, and the source text of a translation; neither is an edit. TYPO3 13.4
     * moves the file reference of a translated page below it when storing.
     *
     * @param array<string, array<string, mixed>> $rows
     *
     * @return array<string, array<string, mixed>>
     */
    private function plain(array $rows): array
    {
        return array_map(static fn (array $row): array => array_map(
            static fn (mixed $value): mixed => in_array($value, [null, '', '0', 0], true) ? '' : $value,
            array_diff_key($row, ['l18n_diffsource' => 0, 'l10n_diffsource' => 0] + (isset($row['uid_foreign']) ? ['pid' => 0] : [])),
        ), $rows);
    }

    /**
     * @param list<ObservedChange> $changes
     *
     * @return array<string, int> the workspace of each changed record of the table
     */
    private function changed(array $changes, string $table): array
    {
        $changed = [];
        foreach ($changes as $change) {
            if ($change->record->table === $table) {
                $changed[(string) $change->record] = $change->workspace;
            }
        }

        return $changed;
    }

    private function liveHistoryOf(string $table, int $uid, int $action): int
    {
        return $this->pool->getConnectionForTable('sys_history')->count('*', 'sys_history', ['tablename' => $table, 'recuid' => $uid, 'actiontype' => $action, 'workspace' => 0]);
    }
}

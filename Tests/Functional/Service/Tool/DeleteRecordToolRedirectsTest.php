<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool;

use Netresearch\NrLlm\Domain\ValueObject\SuspendedRunState;
use Netresearch\NrLlm\Domain\ValueObject\ToolCall;
use Netresearch\NrLlm\Service\Tool\ApprovalPreviewComparator;
use Netresearch\NrLlm\Service\Tool\Builtin\DeleteRecordTool;
use Netresearch\NrLlm\Service\Tool\PageRedirectReader;
use Netresearch\NrLlm\Service\Tool\PreviewPlanInterface;
use Netresearch\NrLlm\Service\Tool\TableReadAccessService;
use Netresearch\NrLlm\Service\Tool\ToolExecutionContext;
use Netresearch\NrLlm\Service\Tool\ToolRegistry;
use Netresearch\NrLlm\Tests\Functional\AbstractFunctionalTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\LinkHandling\LinkService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\Permission;

/**
 * The redirects on the approval card of delete_record (ADR-340), against the
 * real EXT:redirects table: which ones the card names, for whom, and what
 * happens when they change while the approval waits. An installation without
 * EXT:redirects is covered in {@see DeleteRecordToolTest}.
 */
#[CoversClass(DeleteRecordTool::class)]
#[CoversClass(PageRedirectReader::class)]
final class DeleteRecordToolRedirectsTest extends AbstractFunctionalTestCase
{
    /** @var non-empty-string[] */
    protected array $coreExtensionsToLoad = ['extbase', 'fluid', 'frontend', 'redirects'];

    private const SITE_ROOT = 1;

    private const PAGE = 2;

    private const PAGE_TRANSLATION = 3;

    private const SUBPAGE = 4;

    private const PAGE_WITHOUT_REDIRECT = 5;

    /** Its uid starts with the one of {@see self::PAGE}. */
    private const PAGE_SHARING_A_PREFIX = 20;

    private const OWN_HOST = 'www.example.com';

    private const FOREIGN_HOST = 'intern.example.org';

    private ConnectionPool $connectionPool;

    private int $nextRedirect = 100;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connectionPool = $this->getService(ConnectionPool::class);
        $this->importFixture('BeUsers.csv');

        $pages = $this->connectionPool->getConnectionForTable('pages');
        foreach ([
            [self::SITE_ROOT, 0, 'Root', 0, 0],
            [self::PAGE, self::SITE_ROOT, 'Contact', 0, 0],
            [self::PAGE_TRANSLATION, self::SITE_ROOT, 'Kontakt', 1, self::PAGE],
            [self::SUBPAGE, self::PAGE, 'Directions', 0, 0],
            [self::PAGE_WITHOUT_REDIRECT, self::SITE_ROOT, 'Imprint', 0, 0],
            [self::PAGE_SHARING_A_PREFIX, self::SITE_ROOT, 'News', 0, 0],
        ] as [$uid, $pid, $title, $language, $parent]) {
            $pages->insert('pages', [
                'uid'              => $uid, 'pid' => $pid, 'title' => $title, 'doktype' => 1, 'slug' => '/' . $uid,
                'is_siteroot'      => $uid === self::SITE_ROOT ? 1 : 0,
                'sys_language_uid' => $language, 'l10n_parent' => $parent,
                'perms_userid'     => 1, 'perms_user' => Permission::ALL,
                'perms_groupid'    => 0, 'perms_group' => 0, 'perms_everybody' => Permission::ALL,
            ]);
        }

        $groups = $this->connectionPool->getConnectionForTable('be_groups');
        $groups->insert('be_groups', ['uid' => 7, 'pid' => 0, 'title' => 'Editors', 'db_mountpoints' => (string) self::SITE_ROOT]);
        $groups->update('be_users', ['usergroup' => '7', 'options' => 3], ['uid' => 2]);

        $this->writeSite('main', self::SITE_ROOT, 'https://' . self::OWN_HOST . '/');

        $GLOBALS['LANG'] = $this->getService(LanguageServiceFactory::class)->create('default');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['LANG']);
        parent::tearDown();
    }

    #[Test]
    public function theCardNamesTheRedirectsToThePageInTheLanguageOfTheUser(): void
    {
        $this->redirect('/contact-old', 't3://page?uid=2');
        $this->redirect('/kontakt-alt', 't3://page?uid=2', self::OWN_HOST);
        $this->redirect('/directions-old', 't3://page?uid=4');

        $english = $this->preview($this->admin('en'), ['uid' => self::PAGE, 'include_subpages' => true]);
        self::assertContains(
            'Important: redirects whose target is deleted: 3. Those addresses will then lead to no page: '
            . '/contact-old, www.example.com/kontakt-alt, /directions-old',
            $english,
        );

        $german = $this->preview($this->admin('de'), ['uid' => self::PAGE, 'include_subpages' => true]);
        self::assertContains(
            'Wichtig: Weiterleitungen, deren Ziel gelöscht wird: 3. Diese Adressen führen danach zu keiner Seite mehr: '
            . '/contact-old, www.example.com/kontakt-alt, /directions-old',
            $german,
        );
    }

    /**
     * @return iterable<string, array{string, array<string, int|string>}>
     */
    public static function redirectsThatLoseNothing(): iterable
    {
        yield 'no redirect at all' => ['', []];
        yield 'a page whose uid starts with the same digit' => ['t3://page?uid=20', []];
        yield 'a page named only in a parameter' => ['t3://page?uid=5&back_uid=2', []];
        yield 'an address' => ['https://www.example.org/?uid=2', []];
        yield 'a path that starts with the uid' => ['/2-for-1', []];
        yield 'a file of the same uid' => ['t3://file?uid=2', []];
        yield 'a disabled redirect' => ['t3://page?uid=2', ['disabled' => 1]];
        yield 'a deleted redirect' => ['t3://page?uid=2', ['deleted' => 1]];
    }

    /**
     * @param array<string, int|string> $fields
     */
    #[Test]
    #[DataProvider('redirectsThatLoseNothing')]
    public function theCardHasNoSuchLineWithoutARedirectToThePage(string $target, array $fields): void
    {
        if ($target !== '') {
            $this->redirect('/elsewhere', $target, '*', $fields);
        }

        $lines = $this->preview($this->admin('en'), ['uid' => self::PAGE, 'include_subpages' => true]);

        self::assertSame('Delete page', $lines[0]);
        self::assertStringNotContainsString('redirect', implode("\n", $lines));
        self::assertStringNotContainsString('/elsewhere', implode("\n", $lines));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function targetsThatNameThePage(): iterable
    {
        yield 'a page link' => ['t3://page?uid=2'];
        yield 'with a content element' => ['t3://page?uid=2#77'];
        yield 'with a language' => ['t3://page?uid=2&_language=1'];
        yield 'with the uid in second place' => ['t3://page?type=0&uid=2'];
        yield 'with the parameters of the link wizard' => ['t3://page?uid=2 - - - &a=1'];
        yield 'the bare uid of old records' => ['2'];
        yield 'with a zero before the uid' => ['t3://page?uid=02'];
        yield 'the bare uid with a zero' => ['02'];
        yield 'the translation that is deleted with the page' => ['t3://page?uid=3'];
    }

    #[Test]
    #[DataProvider('targetsThatNameThePage')]
    public function everyKindOfLinkToThePageCounts(string $target): void
    {
        $this->redirect('/old', $target);

        self::assertStringContainsString(
            'redirects whose target is deleted: 1. Those addresses will then lead to no page: /old',
            implode("\n", $this->preview($this->admin('en'), ['uid' => self::PAGE, 'include_subpages' => true])),
        );
    }

    /**
     * A large branch is read in several queries. The targets with a zero before
     * the uid belong to no page of a query, so one query asks for them.
     */
    #[Test]
    public function targetsWithAZeroBeforeTheUidAreAskedForOnce(): void
    {
        $this->redirect('/first', 't3://page?uid=02');
        $this->redirect('/last', 't3://page?uid=0350');
        $this->redirect('/bare', '0350');
        $this->redirect('/not-in-the-branch', 't3://page?uid=0351');
        $pool = new class extends ConnectionPool {
            /** @var list<QueryBuilder> */
            public array $queries = [];

            public function getQueryBuilderForTable(string $tableName): QueryBuilder
            {
                return $this->queries[] = parent::getQueryBuilderForTable($tableName);
            }
        };
        $reader = new PageRedirectReader($pool, $this->getService(LinkService::class), $this->getService(SiteFinder::class), $this->getService(TableReadAccessService::class));

        $redirects = $reader->leadingTo(range(2, 350), $this->admin('en'));

        self::assertSame(['/first', '/last', '/bare'], array_column($redirects, 'path'));
        self::assertCount(4, $pool->queries, '349 pages, two patterns each and the two with a zero, 200 patterns in a query');
        $patterns = array_merge(...array_map(static fn (QueryBuilder $query): array => array_values($query->getParameters()), $pool->queries));
        self::assertCount(1, array_keys($patterns, '0%', true));
        self::assertCount(1, array_keys($patterns, 't3://page?%uid=0%', true));
    }

    #[Test]
    public function aRedirectToTheDefaultLanguagePageStaysOutOfTheCardOfItsTranslation(): void
    {
        $this->redirect('/old', 't3://page?uid=2');
        $this->redirect('/english', 't3://page?uid=2&_language=0');
        $this->redirect('/french', 't3://page?uid=2&_language=2');
        $this->redirect('/other-page', 't3://page?uid=5&_language=1');

        self::assertStringNotContainsString('redirect', implode("\n", $this->preview($this->admin('en'), ['uid' => self::PAGE_TRANSLATION])));
    }

    /**
     * TYPO3 writes the redirect of a translation's changed slug to the page in
     * the default language, with the language as a parameter. Whether such an
     * address leads to the default language afterwards or to no page depends on
     * the site, so the line only says that it leaves the translation.
     */
    #[Test]
    public function theCardOfATranslationNamesTheRedirectsToIt(): void
    {
        $this->redirect('/alt', 't3://page?uid=2&_language=1');
        $this->redirect('/frueher', 't3://page?uid=2&L=1');
        $this->redirect('/direkt', 't3://page?uid=3');

        self::assertContains(
            'Important: redirects that lead to this translation: 3. Those addresses will then no longer lead to it: /alt, /frueher, /direkt',
            $this->preview($this->admin('en'), ['uid' => self::PAGE_TRANSLATION]),
        );
        self::assertContains(
            'Wichtig: Weiterleitungen, die zu dieser Übersetzung führen: 3. Diese Adressen führen danach nicht mehr dorthin: /alt, /frueher, /direkt',
            $this->preview($this->admin('de'), ['uid' => self::PAGE_TRANSLATION]),
        );
    }

    /**
     * A redirect the reference index knows is on its own line, not counted a
     * second time among the references.
     */
    #[Test]
    public function aNamedRedirectIsNotCountedAsAReferenceToo(): void
    {
        $uid = $this->redirect('/old', 't3://page?uid=2');
        $this->reference($uid);

        self::assertContains('References from other records: none', $this->preview($this->admin('en'), ['uid' => self::PAGE, 'include_subpages' => true]));
    }

    /**
     * TYPO3 writes a redirect on each change of a slug, so a page can have
     * many. The line stays within what the loop stores of a line, and says
     * how many it leaves out.
     */
    #[Test]
    public function aLongListIsCutAndTheRestIsCounted(): void
    {
        foreach (range(1, 12) as $number) {
            $this->redirect('/old-' . $number, 't3://page?uid=2');
        }

        self::assertContains(
            'Important: redirects whose target is deleted: 12. Those addresses will then lead to no page: '
            . '/old-1, /old-2, /old-3, /old-4, /old-5, /old-6, /old-7, /old-8, /old-9, /old-10 and 2 more',
            $this->preview($this->admin('en'), ['uid' => self::PAGE, 'include_subpages' => true]),
        );
    }

    #[Test]
    public function longPathsAreCutBeforeTheLoopCutsTheLine(): void
    {
        foreach (range(1, 6) as $number) {
            $this->redirect('/' . $number . str_repeat('x', 150), 't3://page?uid=2');
        }

        $line = $this->redirectLine($this->preview($this->admin('de'), ['uid' => self::PAGE, 'include_subpages' => true]));

        self::assertLessThanOrEqual(500, mb_strlen($line));
        self::assertStringContainsString('gelöscht wird: 6.', $line);
        self::assertMatchesRegularExpression('/… und \d weitere$/u', $line);
    }

    /**
     * A branch of fifty pages in thirty languages is over a thousand pages.
     * One query cannot ask for all of them: SQLite refuses an expression that
     * long. The order stays the one of the uids, whichever part found them.
     */
    #[Test]
    public function aBranchWithManyTranslationsIsAskedInParts(): void
    {
        $older = $this->redirect('/to-the-last-page', 't3://page?uid=2400');
        $newer = $this->redirect('/to-the-first-page', 't3://page?uid=1001');

        self::assertSame(
            [$older => ['host' => '*', 'path' => '/to-the-last-page'], $newer => ['host' => '*', 'path' => '/to-the-first-page']],
            $this->getService(PageRedirectReader::class)->leadingTo(range(1001, 2500), $this->admin('en')),
        );
    }

    /**
     * An editor without the right to read redirects learns nothing about them:
     * no line, no count, no host in the stored plan. The reference count is
     * there as before and names no table.
     */
    #[Test]
    public function anEditorWithoutTheRightToReadRedirectsLearnsNothingAboutThem(): void
    {
        $uid = $this->redirect('/secret', 't3://page?uid=2');
        $this->reference($uid);

        $arguments = ['uid' => self::PAGE, 'include_subpages' => true];
        $lines     = $this->preview($this->editor('pages,tt_content'), $arguments);

        self::assertSame('Delete page', $lines[0]);
        self::assertStringNotContainsString('redirect', implode("\n", $lines));
        self::assertStringNotContainsString('/secret', implode("\n", $lines));
        self::assertContains(
            'Important: references from other records: 1. Those links or relations will point at a deleted record.',
            $lines,
        );
        self::assertSame(['record' => 'pages:2'], $this->storedPlan($this->editor('pages,tt_content'), $arguments));
    }

    /**
     * With the right to read the table an editor sees what the redirects
     * module shows them: the redirects for every host and for the hosts of
     * their own sites. The web mount can be the site root or a page in the
     * site.
     */
    #[Test]
    #[DataProvider('webMountsInTheSite')]
    public function anEditorSeesTheRedirectsOfTheirOwnSitesOnly(int $mount): void
    {
        $this->connectionPool->getConnectionForTable('be_groups')->update('be_groups', ['db_mountpoints' => (string) $mount], ['uid' => 7]);
        $this->redirect('/everywhere', 't3://page?uid=2');
        $this->redirect('/own', 't3://page?uid=2', self::OWN_HOST);
        $this->redirect('/foreign', 't3://page?uid=2', self::FOREIGN_HOST);

        $line = $this->redirectLine($this->preview($this->editor('pages,tt_content,sys_redirect'), ['uid' => self::PAGE, 'include_subpages' => true]));

        self::assertStringEndsWith(': 2. Those addresses will then lead to no page: /everywhere, www.example.com/own', $line);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function webMountsInTheSite(): iterable
    {
        yield 'the site root' => [self::SITE_ROOT];
        yield 'the page itself' => [self::PAGE];
    }

    /**
     * A web mount above a site root covers that site from TYPO3 14.3.13 on, in
     * the redirects module and here. Before, neither shows its redirects.
     */
    #[Test]
    public function aSiteBelowAWebMountIsAnEditorsOwnWhereCoreSaysSo(): void
    {
        $pages = $this->connectionPool->getConnectionForTable('pages');
        foreach ([[40, 0, 'Clients', 0], [41, 40, 'Client', 1]] as [$uid, $pid, $title, $siteRoot]) {
            $pages->insert('pages', [
                'uid'           => $uid, 'pid' => $pid, 'title' => $title, 'doktype' => 1, 'slug' => '/' . $uid, 'is_siteroot' => $siteRoot,
                'perms_userid'  => 1, 'perms_user' => Permission::ALL,
                'perms_groupid' => 0, 'perms_group' => 0, 'perms_everybody' => Permission::ALL,
            ]);
        }

        $this->writeSite('client', 41, 'https://client.example.net/');
        $this->redirect('/moved', 't3://page?uid=2', 'client.example.net');
        $arguments = ['uid' => self::PAGE, 'include_subpages' => true];

        self::assertStringNotContainsString('redirect', implode("\n", $this->preview($this->editor('pages,tt_content,sys_redirect'), $arguments)));

        $this->connectionPool->getConnectionForTable('be_groups')->update('be_groups', ['db_mountpoints' => self::SITE_ROOT . ',40'], ['uid' => 7]);

        $lines = implode("\n", $this->preview($this->editor('pages,tt_content,sys_redirect'), $arguments));
        if (version_compare((new Typo3Version())->getVersion(), '14.3.13', '>=')) {
            self::assertStringContainsString(' 1. Those addresses will then lead to no page: client.example.net/moved', $lines);
        } else {
            self::assertStringNotContainsString('client.example.net', $lines);
        }
    }

    /**
     * The lines are stored as the run's own user saw them. Another person who
     * opens the card gets them only when they may read every redirect on it.
     */
    #[Test]
    public function aViewerSeesTheStoredCardOnlyWithTheRightToEveryRedirectOnIt(): void
    {
        $arguments = ['table' => 'pages', 'uid' => self::PAGE, 'include_subpages' => true];
        $without   = $this->storedPlan($this->admin('en'), $arguments);
        $this->redirect('/own', 't3://page?uid=2', self::OWN_HOST);
        $own = $this->storedPlan($this->admin('en'), $arguments);
        $this->redirect('/foreign', 't3://page?uid=2', self::FOREIGN_HOST);
        $foreign = $this->storedPlan($this->admin('en'), $arguments);

        $tool = $this->planningTool();
        self::assertTrue($tool->mayViewerReadStoredPreview($arguments, $without, $this->editor('pages,tt_content')));
        self::assertFalse($tool->mayViewerReadStoredPreview($arguments, $own, $this->editor('pages,tt_content')));
        self::assertTrue($tool->mayViewerReadStoredPreview($arguments, $own, $this->editor('pages,tt_content,sys_redirect')));
        self::assertFalse($tool->mayViewerReadStoredPreview($arguments, $foreign, $this->editor('pages,tt_content,sys_redirect')));
        self::assertTrue($tool->mayViewerReadStoredPreview($arguments, $foreign, $this->admin('en')));
        // A preview that failed names nothing, so the record alone decides.
        self::assertTrue($tool->mayViewerReadStoredPreview($arguments, [], $this->editor('pages,tt_content')));
        self::assertFalse($tool->mayViewerReadStoredPreview($arguments, [], $this->editor('tt_content')));
        // The contract of a stored plan: without one nothing is known.
        self::assertFalse($tool->mayViewerReadStoredPreview($arguments, null, $this->admin('en')));
        // The record itself stays the first question.
        self::assertFalse($tool->mayViewerReadStoredPreview($arguments, $without, $this->editor('tt_content')));
    }

    /**
     * A card that shows a refusal has a plan too: whoever may read the record
     * reads why the call would fail, although the run's own user may not.
     */
    #[Test]
    public function anAdministratorReadsTheRefusalOfACallAnEditorMayNotMake(): void
    {
        $arguments = ['table' => 'pages', 'uid' => self::PAGE, 'include_subpages' => true];
        $plan      = $this->storedPlan($this->editor('tt_content'), $arguments);

        self::assertSame(['Record not found or not permitted.'], $this->preview($this->editor('tt_content'), $arguments));
        self::assertTrue($this->planningTool()->mayViewerReadStoredPreview($arguments, $plan, $this->admin('en')));
        self::assertFalse($this->planningTool()->mayViewerReadStoredPreview($arguments, $plan, $this->editor('tt_content')));
    }

    /**
     * Asked without the stored plan, the tool does not know what the card
     * names, so only somebody who may read everything gets a yes.
     */
    #[Test]
    public function withoutTheStoredPlanOnlyAnAdministratorMayReadTheCard(): void
    {
        $arguments = ['table' => 'pages', 'uid' => self::PAGE, 'include_subpages' => true];

        self::assertTrue($this->tool()->mayViewerReadPreview($arguments, $this->admin('en')));
        self::assertFalse($this->tool()->mayViewerReadPreview($arguments, $this->editor('pages,tt_content,sys_redirect')));
    }

    #[Test]
    public function aRedirectThatAppearsDuringTheWaitBringsTheCardBack(): void
    {
        $arguments = ['table' => 'pages', 'uid' => self::PAGE, 'include_subpages' => true];
        $suspended = $this->suspendedWith($arguments);

        self::assertNull($this->compare($suspended), 'an unchanged card is not shown again');

        $this->redirect('/new-while-waiting', 't3://page?uid=2');
        $bounced = $this->compare($suspended);

        self::assertInstanceOf(SuspendedRunState::class, $bounced);
        self::assertSame([0], $bounced->staleCallIndexes);
        self::assertStringContainsString('/new-while-waiting', implode("\n", $bounced->callPreviews[0]['lines'] ?? []));
        self::assertNull($this->compare($bounced), 'the second approval executes');
    }

    /**
     * @return iterable<string, array{array<string, int|string>, string}>
     */
    public static function changesBehindTheCut(): iterable
    {
        yield 'one goes and another comes' => [['disabled' => 1], '/old-13'];
        yield 'one gets another source path' => [['source_path' => '/renamed'], ''];
        yield 'one gets another host' => [['source_host' => self::OWN_HOST], ''];
    }

    /**
     * The line reads the same, because what changed is behind the cut of the
     * list.
     *
     * @param array<string, int|string> $change
     */
    #[Test]
    #[DataProvider('changesBehindTheCut')]
    public function aChangeBehindTheCutOfTheListBringsTheCardBackToo(array $change, string $new): void
    {
        $last = 0;
        foreach (range(1, 12) as $number) {
            $last = $this->redirect('/old-' . $number, 't3://page?uid=2');
        }

        $arguments = ['table' => 'pages', 'uid' => self::PAGE, 'include_subpages' => true];
        $suspended = $this->suspendedWith($arguments);
        $this->connectionPool->getConnectionForTable('sys_redirect')->update('sys_redirect', $change, ['uid' => $last]);
        if ($new !== '') {
            $this->redirect($new, 't3://page?uid=2');
        }

        $bounced = $this->compare($suspended);

        self::assertInstanceOf(SuspendedRunState::class, $bounced);
        self::assertSame($suspended->callPreviews[0]['lines'] ?? null, $bounced->callPreviews[0]['lines'] ?? null);
        self::assertSame([0], $bounced->staleCallIndexes);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function suspendedWith(array $arguments): SuspendedRunState
    {
        $context = ToolExecutionContext::fromBackendUser($this->admin('en'));
        $plan    = $this->storedPlan($this->admin('en'), $arguments);

        return new SuspendedRunState(
            messages: [],
            pendingCalls: [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'delete_record', 'arguments' => $arguments]]],
            iterations: 1,
            promptTokens: 0,
            completionTokens: 0,
            callPreviews: [['index' => 0, 'tool' => 'delete_record', 'lines' => $this->comparator()->bound($this->tool()->previewCall($arguments, $context)), 'failed' => false]
                + ($plan === null ? [] : ['plan' => $plan])],
        );
    }

    private function compare(SuspendedRunState $state): ?SuspendedRunState
    {
        return $this->comparator()->compare($state, $state->toolCalls(), ['delete_record'], ToolExecutionContext::fromBackendUser($this->admin('en')));
    }

    private function comparator(): ApprovalPreviewComparator
    {
        return new ApprovalPreviewComparator($this->getService(ToolRegistry::class));
    }

    /**
     * The plan the loop would store with the card, null when the tool names none.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, string>|null
     */
    private function storedPlan(BackendUserAuthentication $user, array $arguments): ?array
    {
        $call = ToolCall::tryFromArray(['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'delete_record', 'arguments' => ['table' => 'pages'] + $arguments]]);
        self::assertInstanceOf(ToolCall::class, $call);

        return $this->comparator()->planOf($this->tool(), $call, ToolExecutionContext::fromBackendUser($user))['plan'] ?? null;
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return list<string>
     */
    private function preview(BackendUserAuthentication $user, array $arguments): array
    {
        return $this->tool()->previewCall(['table' => 'pages'] + $arguments, ToolExecutionContext::fromBackendUser($user));
    }

    /**
     * @param list<string> $lines
     */
    private function redirectLine(array $lines): string
    {
        $found = array_values(array_filter($lines, static fn (string $line): bool => preg_match('/redirects whose target|Weiterleitungen, deren Ziel/', $line) === 1));
        self::assertCount(1, $found, implode("\n", $lines));

        return $found[0];
    }

    private function tool(): DeleteRecordTool
    {
        $tool = $this->getService(ToolRegistry::class)->get('delete_record');
        self::assertInstanceOf(DeleteRecordTool::class, $tool);

        return $tool;
    }

    private function planningTool(): PreviewPlanInterface
    {
        $tool = $this->tool();
        self::assertInstanceOf(PreviewPlanInterface::class, $tool);

        return $tool;
    }

    private function admin(string $language): BackendUserAuthentication
    {
        $admin               = $this->setUpBackendUser(1);
        $admin->user['lang'] = $language;

        return $admin;
    }

    /**
     * An editor whose web mount is the site root. Core reads a grant to change
     * a table as a grant to read it.
     */
    private function editor(string $tables): BackendUserAuthentication
    {
        $editor                                  = $this->setUpBackendUser(2);
        $editor->user['lang']                    = 'en';
        $editor->groupData['tables_modify']      = $tables;
        $editor->groupData['tables_select']      = $tables;
        $editor->groupData['explicit_allowdeny'] = 'tt_content:CType:text';

        return $editor;
    }

    /**
     * @param array<string, int|string> $fields
     */
    private function redirect(string $path, string $target, string $host = '*', array $fields = []): int
    {
        $uid = $this->nextRedirect++;
        $this->connectionPool->getConnectionForTable('sys_redirect')->insert('sys_redirect', $fields + [
            'uid'               => $uid, 'pid' => 0, 'source_host' => $host, 'source_path' => $path, 'target' => $target,
            'target_statuscode' => 301,
        ]);

        return $uid;
    }

    private function reference(int $redirect): void
    {
        $this->connectionPool->getConnectionForTable('sys_refindex')->insert('sys_refindex', [
            'hash'      => str_repeat('b', 32), 'tablename' => 'sys_redirect', 'recuid' => $redirect, 'field' => 'target',
            'ref_table' => 'pages', 'ref_uid' => self::PAGE, 'workspace' => 0,
        ]);
    }

    private function writeSite(string $identifier, int $rootPage, string $base): void
    {
        $this->getService(SiteWriter::class)->write($identifier, [
            'rootPageId' => $rootPage,
            'base'       => $base,
            'languages'  => [
                ['languageId' => 0, 'title' => 'English', 'base' => '/', 'locale' => 'en_US.UTF-8'],
                ['languageId' => 1, 'title' => 'Deutsch', 'base' => '/de/', 'locale' => 'de_DE.UTF-8'],
            ],
        ]);
    }
}

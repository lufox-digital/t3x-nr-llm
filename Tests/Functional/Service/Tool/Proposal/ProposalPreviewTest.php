<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool\Proposal;

use Closure;
use DOMDocument;
use DOMElement;
use DOMNodeList;
use DOMXPath;
use Netresearch\NrLlm\Domain\Enum\BackendUserGrant;
use Netresearch\NrLlm\Domain\Enum\ProposalRefusal;
use Netresearch\NrLlm\Domain\ValueObject\AgentRun;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Domain\ValueObject\SuspendedRunState;
use Netresearch\NrLlm\Domain\ValueObject\ToolCall;
use Netresearch\NrLlm\Service\Agent\Inbox\PendingCallView;
use Netresearch\NrLlm\Service\Agent\Inbox\WaitingRunView;
use Netresearch\NrLlm\Service\Agent\Inbox\WaitingRunViewFactory;
use Netresearch\NrLlm\Service\Tool\ActingBackendUserResolver;
use Netresearch\NrLlm\Service\Tool\AgentRunPersister;
use Netresearch\NrLlm\Service\Tool\AgentStateCodec;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalPreviewHeaders;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalStoreInterface;
use Netresearch\NrLlm\Service\Tool\ToolExecutionContext;
use Netresearch\NrLlm\Service\Tool\ToolInterface;
use Netresearch\NrLlm\Service\Tool\ToolRegistry;
use Netresearch\NrLlm\Tests\Functional\AbstractFunctionalTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\Backend\Typo3DatabaseBackend;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\ImmediateResponseException;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\PropagateResponseException;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Session\UserSessionManager;
use TYPO3\CMS\Core\View\ViewFactoryData;
use TYPO3\CMS\Core\View\ViewFactoryInterface;
use TYPO3\CMS\Extbase\Mvc\ExtbaseRequestParameters;
use TYPO3\CMS\Extbase\Mvc\Request as ExtbaseRequest;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;

/**
 * The preview address of a stored proposal (ADR-327), asked through the whole
 * frontend with the cookie of a real backend session.
 */
#[CoversNothing]
final class ProposalPreviewTest extends AbstractFunctionalTestCase
{
    use ProposalFixtureTrait;

    /** @var non-empty-string[] */
    protected array $coreExtensionsToLoad = ['extbase', 'fluid', 'frontend', 'seo', 'workspaces'];

    /** @var array<string, mixed> */
    protected array $configurationToUseInTestInstance = [
        // The testing framework switches these caches off.
        'SYS' => ['caching' => ['cacheConfigurations' => [
            'hash'     => ['backend' => Typo3DatabaseBackend::class],
            'pages'    => ['backend' => Typo3DatabaseBackend::class],
            'rootline' => ['backend' => Typo3DatabaseBackend::class],
        ]]],
        'EXTENSIONS' => ['nr_llm' => ['tools' => ['proposalWorkspace' => self::WORKSPACE]]],
    ];

    private const RUN = 7;

    private const UUID = '0b5f6c1e-7c55-4c0e-9d5b-0d9d0f0f7a01';

    private const APPROVER = 3;

    private const MEMBER = 4;

    private const APPROVER_WITHOUT_THE_PAGE = 5;

    private const APPROVER_WHO_IS_NO_MEMBER = 6;

    private const TITLE = 'Unread proposed title';

    private const POLICY = "sandbox; default-src 'self' 'unsafe-inline' data:";

    /** Prints the texts raw, as a site can, and keeps one part in stdWrap.cache. */
    private const TYPOSCRIPT = <<<'TYPOSCRIPT'
        page = PAGE
        page.10 = CONTENT
        page.10.table = tt_content
        page.10.select.orderBy = sorting
        page.10.renderObj = TEXT
        page.10.renderObj.field = header
        page.10.renderObj.wrap = <h2>|</h2>
        page.20 = COA
        page.20.wrap = <cached>|</cached>
        page.20.10 < page.10
        page.20.stdWrap.cache.key = a_part_of_the_page
        page.30 = HMENU
        page.30.special = rootline
        page.30.wrap = <nav>|</nav>
        page.30.1 = TMENU
        page.30.1.NO = 1
        TYPOSCRIPT;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importProposalFixture();
        // The cases share one file of settings, and some change it.
        $this->getService(ExtensionConfiguration::class)->set('nr_llm', ['tools' => ['proposalWorkspace' => self::WORKSPACE]]);
        $this->setUpFrontendRootPage(1, [], ['config' => self::TYPOSCRIPT]);

        // Group 1 may edit page 2, group 2 may not even see it.
        $this->change('pages', ['perms_everybody' => 0, 'perms_groupid' => 1, 'perms_group' => 31], ['uid' => 2]);
        $this->change('pages', ['perms_everybody' => 0, 'perms_groupid' => 1, 'perms_group' => 31], ['uid' => 3]);
        $this->change('sys_workspace', ['members' => 'be_users_2,be_users_3,be_users_4,be_users_5'], ['uid' => self::WORKSPACE]);
        $groups = $this->pool->getConnectionForTable('be_groups');
        $group  = $groups->select(['*'], 'be_groups', ['uid' => 1])->fetchAssociative();
        self::assertIsArray($group);
        $groups->insert('be_groups', ['uid' => 2] + $group);
        $groups->insert('be_groups', ['uid' => 9, 'title' => 'Approvers', 'custom_options' => BackendUserGrant::AGENT_APPROVE->permissionValue()]);
        foreach ([self::APPROVER => '1,9', self::MEMBER => '1', self::APPROVER_WITHOUT_THE_PAGE => '2,9', self::APPROVER_WHO_IS_NO_MEMBER => '1,9'] as $uid => $of) {
            $this->pool->getConnectionForTable('be_users')->insert('be_users', ['uid' => $uid, 'username' => 'user' . $uid, 'usergroup' => $of, 'db_mountpoints' => '1', 'options' => 3]);
        }
    }

    protected function tearDown(): void
    {
        ProposalPreviewPlugin::$act = null;
        unset($GLOBALS['LANG'], $GLOBALS['BE_USER'], $GLOBALS['TYPO3_REQUEST']);
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function viewers(): iterable
    {
        yield 'the person who started the run' => [self::EDITOR];
        yield 'an approver' => [self::APPROVER];
        yield 'an administrator' => [1];
    }

    #[Test]
    #[DataProvider('viewers')]
    public function whoMayDecideSeesThePageWithTheProposal(int $user): void
    {
        $this->storeProposal();
        $response = $this->open($user);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<h2>' . self::SECRET . '</h2>', (string) $response->getBody());
        self::assertStringContainsString('<cached><h2>' . self::SECRET . '</h2>', (string) $response->getBody());
        self::assertStringNotContainsString('Old 30', (string) $response->getBody());
        self::assertSame([self::POLICY], $response->getHeader('Content-Security-Policy'));
        self::assertSame(['no-store'], $response->getHeader('Cache-Control'));

        // For this one request: the same browser gets the live page next.
        self::assertStringContainsString('Old 30', (string) $this->open($user, '')->getBody());
    }

    #[Test]
    public function aTranslationIsShownInItsLanguage(): void
    {
        $this->storeProposal(self::IMAGE_AND_TRANSLATION + 10);

        self::assertStringContainsString('<h2>' . self::SECRET . '</h2>', (string) $this->open(self::EDITOR, path: '/de/zweite')->getBody());
    }

    /**
     * Whoever may not see the proposal gets the same answer, byte for byte, so
     * it tells nothing about the run.
     */
    #[Test]
    public function everybodyElseGetsTheSameAnswer(): void
    {
        $answers = [];
        foreach (self::refusals() as $name => [$user, $arrange, $value]) {
            $this->storeProposal();
            $arrange($this);
            $response = $this->open($user, $value);
            self::assertStringNotContainsString(self::SECRET, (string) $response->getBody(), $name);
            $answers[$name] = $this->whole($response);
            $this->forget();
        }

        self::assertCount(13, $answers);
        self::assertSame(403, $answers['signed out'][0]);
        self::assertSame(array_fill_keys(array_keys($answers), $answers['signed out']), $answers);
    }

    /**
     * @return iterable<string, array{int, Closure(self): void, string|array<int, string>}>
     */
    public static function refusals(): iterable
    {
        $nothing = static fn (): null => null;
        $changes = static fn (string $table, array $values, array $where): Closure => static fn (self $test) => $test->change($table, $values, $where);
        yield 'signed out' => [0, $nothing, self::UUID];
        yield 'signed out, a session that is not there' => [-1, $nothing, self::UUID];
        yield 'an editor without a right to the run' => [self::MEMBER, $nothing, self::UUID];
        yield 'an approver without a right to the page' => [self::APPROVER_WITHOUT_THE_PAGE, $nothing, self::UUID];
        yield 'an approver who is no member of the workspace' => [self::APPROVER_WHO_IS_NO_MEMBER, $nothing, self::UUID];
        yield 'the run ended' => [1, $changes('tx_nrllm_agentrun', ['status' => 'completed'], ['uid' => self::RUN]), self::UUID];
        yield 'the run was cancelled and its state cleared' => [1, $changes('tx_nrllm_agentrun', ['status' => 'cancelled', 'suspended_state' => null], ['uid' => self::RUN]), self::UUID];
        yield 'the proposal was replaced' => [1, static fn (self $test) => self::assertTrue($test->getService(ProposalStoreInterface::class)->discard(self::RUN)), self::UUID];
        yield 'the version was edited' => [1, $changes('tt_content', ['subheader' => 'By a member'], ['t3ver_wsid' => self::WORKSPACE]), self::UUID];
        yield 'the live record was edited' => [1, $changes('tt_content', ['subheader' => 'By an editor'], ['uid' => self::TEXT]), self::UUID];
        yield 'nothing was stored' => [1, static fn (self $test) => $test->saveState(false), self::UUID];
        yield 'no such run' => [1, $nothing, '0b5f6c1e-7c55-4c0e-9d5b-0d9d0f0f7a02'];
        yield 'no run at all' => [1, $nothing, [self::UUID]];
    }

    /**
     * The card offers the address to everybody it lets in, and says to the
     * others what to do.
     */
    #[Test]
    public function theCardOffersTheAddressThatOpens(): void
    {
        $this->storeProposal();

        $card = $this->card(self::APPROVER);
        self::assertSame('http://localhost/second?tx_nrllm_proposal=' . self::UUID, $card->proposalAddress);
        self::assertSame('Open the preview of “Second” with the proposed change (opens in a new window)', $card->proposalLinkText);
        self::assertSame([], $card->proposalNotices);

        $this->change('be_users', ['lang' => 'de'], ['uid' => self::APPROVER]);
        self::assertSame('Vorschau von „Second“ mit der vorgeschlagenen Änderung öffnen (öffnet ein neues Fenster)', $this->card(self::APPROVER)->proposalLinkText);
    }

    /**
     * The link is a link with a visible name, the reason is a text beside it, and
     * no value of the code is on the screen.
     */
    #[Test]
    public function theInboxPrintsTheLinkAndTheReason(): void
    {
        $this->change('pages', ['title' => '<i>Second</i>'], ['uid' => 2]);
        $this->storeProposal();
        $this->saveState(true, lost: 'live_changed');

        $card = $this->printedCard(self::APPROVER);
        $link = $card->query('//a[@href]');
        self::assertInstanceOf(DOMNodeList::class, $link);
        self::assertCount(1, $link);
        $link = $link->item(0);
        self::assertInstanceOf(DOMElement::class, $link);
        self::assertSame('http://localhost/second?tx_nrllm_proposal=' . self::UUID, $link->getAttribute('href'));
        self::assertSame('Open the preview of “<i>Second</i>” with the proposed change (opens in a new window)', trim($link->textContent));
        self::assertSame('_blank', $link->getAttribute('target'));
        self::assertSame('noopener noreferrer', $link->getAttribute('rel'));
        self::assertFalse($link->hasAttribute('tabindex'));
        self::assertSame(1.0, $card->evaluate('count(//p[starts-with(normalize-space(), "Somebody edited the live record")])'));
        self::assertStringNotContainsString('live_changed', $card->document->textContent);
    }

    #[Test]
    public function theInboxPrintsNoLinkWithoutAPreview(): void
    {
        $this->storeProposal();
        $this->saveState(true, refusal: 'page_occupied');

        $card = $this->printedCard(self::APPROVER);
        self::assertSame(0.0, $card->evaluate('count(//a)'));
        self::assertSame(1.0, $card->evaluate('count(//p[starts-with(normalize-space(), "There is no preview because another change")])'));
        self::assertStringNotContainsString('page_occupied', $card->document->textContent);
    }

    #[Test]
    public function theAddressOfATranslationIsTheOneOfItsLanguage(): void
    {
        $this->storeProposal(self::IMAGE_AND_TRANSLATION + 10);

        self::assertSame('http://localhost/de/zweite?tx_nrllm_proposal=' . self::UUID, $this->card(self::EDITOR)->proposalAddress);
    }

    /**
     * @param Closure(self): void    $arrange
     * @param list<non-empty-string> $notices
     */
    #[Test]
    #[DataProvider('cardsWithoutAnAddress')]
    public function theCardSaysWhyItOffersNoAddress(int $user, Closure $arrange, array $notices): void
    {
        $this->storeProposal();
        $arrange($this);

        $card = $this->card($user);
        self::assertSame(['', ''], [$card->proposalAddress, $card->proposalLinkText]);
        self::assertCount(count($notices), $card->proposalNotices);
        foreach ($notices as $position => $notice) {
            self::assertStringStartsWith($notice, $card->proposalNotices[$position]);
        }
    }

    /**
     * @return iterable<string, array{int, Closure(self): void, list<non-empty-string>}>
     */
    public static function cardsWithoutAnAddress(): iterable
    {
        $page = static fn (int $type): Closure => static fn (self $test) => $test->change('pages', ['doktype' => $type], ['uid' => 2]);
        yield 'no member of the workspace' => [self::APPROVER_WHO_IS_NO_MEMBER, static fn (): null => null, ['There is a preview, but only members']];
        // The card already says that the text is withheld.
        yield 'no right to the page' => [self::APPROVER_WITHOUT_THE_PAGE, static fn (): null => null, []];
        yield 'the version was edited' => [1, static fn (self $test) => $test->change('tt_content', ['subheader' => 'By a member'], ['t3ver_wsid' => self::WORKSPACE]), ['The preview is not offered any more']];
        yield 'the proposal is gone' => [1, static function (self $test): void {
            $test->getService(ProposalStoreInterface::class)->discard(self::RUN);
        }, ['The preview is not offered any more']];
        yield 'a folder' => [1, $page(254), ['There is no preview because this page cannot be opened']];
        yield 'a shortcut' => [1, $page(4), ['There is no preview because this page cannot be opened']];
        yield 'a link' => [1, $page(3), ['There is no preview because this page cannot be opened']];
        yield 'no site' => [1, static function (self $test): void {
            $test->change('pages', ['pid' => 0], ['uid' => 2]);
            $test->emptyTheCaches();
        }, ['There is no preview because this page cannot be opened']];
        yield 'nothing was asked for' => [1, static fn (self $test) => $test->saveState(false), []];
        yield 'not stored' => [1, static fn (self $test) => $test->saveState(true, refusal: 'page_occupied'), ['There is no preview because another change for this page']];
        // What occupies the page is what the first sentence is about.
        yield 'came back, a version was edited' => [1, static fn (self $test) => $test->saveState(true, refusal: 'page_occupied', lost: 'version_changed'), ['Somebody edited the stored proposal']];
        yield 'came back, not comparable' => [1, static fn (self $test) => $test->saveState(true, refusal: 'page_occupied', lost: 'not_comparable'), ['There is no preview because TYPO3 can no longer compare']];
        yield 'came back, and another change waits' => [1, static fn (self $test) => $test->saveState(true, refusal: 'page_occupied', lost: 'live_changed'), ['Somebody edited the live record', 'There is no preview because another change for this page']];
    }

    #[Test]
    public function aCardThatCameBackWithANewProposalSaysWhy(): void
    {
        $this->storeProposal();
        $this->saveState(true, lost: 'live_changed');

        $card = $this->card(self::APPROVER);
        self::assertNotSame('', $card->proposalAddress);
        self::assertSame(['Somebody edited the live record after the last preview was made. Check the change again, then decide.'], $card->proposalNotices);
    }

    /**
     * Every reason is a sentence of its own that ends with what to do, in both
     * languages, and never the stored value.
     */
    #[Test]
    #[DataProvider('reasons')]
    public function everyReasonIsASentenceThatSaysWhatToDo(string $refusal, string $lost, string $reason): void
    {
        $this->storeProposal();
        $this->saveState(true, refusal: $refusal, lost: $lost);
        $texts = [];
        foreach (['default' => '~\b(Decide|decide|Deny|Check|Sign)\b~', 'de' => '~\b(Maßgeblich|maßgeblich|entscheiden|ablehnen|prüfen|Anmeldung|Freigabe)\b~u'] as $language => $todo) {
            $this->change('be_users', ['lang' => $language], ['uid' => self::APPROVER]);
            $notices = $this->card(self::APPROVER)->proposalNotices;
            self::assertCount($lost === '' ? 1 : 2, $notices);
            self::assertMatchesRegularExpression('~^[A-ZÄÖÜ].*\.$~u', $notices[0]);
            self::assertMatchesRegularExpression($todo, $notices[0]);
            self::assertStringNotContainsString('approvalPreview', $notices[0]);
            self::assertDoesNotMatchRegularExpression('~\b' . preg_quote($reason, '~') . '\b~', str_contains($reason, '_') ? $notices[0] : '');
            $texts[] = $notices[0];
        }

        self::assertNotSame($texts[0], $texts[1]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function reasons(): iterable
    {
        foreach ([...array_column(ProposalRefusal::cases(), 'value'), 'a_later_version_wrote_this'] as $reason) {
            yield 'not stored: ' . $reason => [$reason, '', $reason];
        }

        foreach (['live_changed', 'version_changed', 'not_comparable', 'replaced', 'a_later_version_wrote_this'] as $reason) {
            yield 'came back: ' . $reason => ['column', $reason, $reason];
        }
    }

    /**
     * TYPO3 keeps the session of the backend on its host.
     */
    #[Test]
    #[DataProvider('hosts')]
    public function theCardSaysWhenThePreviewNeedsASignInElsewhere(string $backend, string $cookieDomain, bool $says): void
    {
        $this->storeProposal();
        $this->configure('TYPO3_CONF_VARS', ['BE' => ['cookieDomain' => $cookieDomain]]);
        $request                  = new ServerRequest('https://' . $backend . '/typo3/', 'GET', 'php://input', [], ['HTTP_HOST' => $backend, 'HTTPS' => 'on', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '127.0.0.1']);
        $GLOBALS['TYPO3_REQUEST'] = $request->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));

        $card = $this->card(self::APPROVER);
        self::assertNotSame('', $card->proposalAddress);
        self::assertSame($says ? ['The preview opens on localhost. Sign in to the TYPO3 backend there first, otherwise it cannot be shown.'] : [], $card->proposalNotices);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function hosts(): iterable
    {
        yield 'the same host' => ['localhost', '', false];
        yield 'the same host on another port' => ['localhost:8443', '', false];
        yield 'another host' => ['backend.example.org', '', true];
        yield 'another host, a cookie for neither' => ['backend.example.org', 'example.org', true];
        yield 'a host below the domain of the cookie' => ['backend.localhost', '.localhost', false];
    }

    /**
     * What to do, in the language of the site, or of the browser where the site
     * has neither text. Nothing of the request comes back.
     *
     * @param list<string> $locales of the site's two languages
     */
    #[Test]
    #[DataProvider('languages')]
    public function theRefusalSaysWhatToDo(array $locales, string $path, string $browser, string $language, string $title, string $text): void
    {
        $this->configureSite($locales);
        $body = (string) $this->open(0, path: $path, headers: ['Accept-Language' => $browser])->getBody();

        self::assertStringContainsString('<html lang="' . $language . '">', $body);
        self::assertStringContainsString('<title>' . $title . '</title>', $body);
        self::assertSame(1, preg_match_all('~<h1>(.*?)</h1>~', $body, $headings));
        self::assertSame([$title], $headings[1]);
        self::assertStringContainsString('<p>' . $text . '</p>', $body);
        self::assertStringNotContainsString('href', $body);
        self::assertStringNotContainsString(self::UUID, $body);
    }

    /**
     * @return iterable<string, array{list<string>, string, string, string, string, string}>
     */
    public static function languages(): iterable
    {
        $english = ['en', 'This preview cannot be shown', 'Sign in to the TYPO3 backend in this browser, then open the preview again from the approval.'];
        $german  = ['de', 'Diese Vorschau kann nicht angezeigt werden', 'Melden Sie sich in diesem Browser am TYPO3-Backend an und öffnen Sie die Vorschau dann erneut über die Freigabe.'];
        yield 'English page' => [['en_US.UTF-8', 'de_DE.UTF-8'], '/second', 'de', ...$english];
        yield 'German page' => [['en_US.UTF-8', 'de_DE.UTF-8'], '/de/zweite', 'en', ...$german];
        yield 'French page, German browser' => [['fr_FR.UTF-8', 'es_ES.UTF-8'], '/second', 'fr;q=0.9, de-AT;q=0.8, en;q=0.5', ...$german];
        yield 'French page, English browser' => [['fr_FR.UTF-8', 'es_ES.UTF-8'], '/second', 'en-GB', ...$english];
        yield 'French page, browser without a language' => [['fr_FR.UTF-8', 'es_ES.UTF-8'], '/second', '', ...$english];
        yield 'address without a page' => [['de_DE.UTF-8', 'en_US.UTF-8'], '/not-there', '', ...$german];
    }

    /**
     * A site can have a page for each error, and TYPO3 can keep it in the page
     * cache. The answer is ours, and nothing is kept.
     */
    #[Test]
    public function noErrorPageOfTheSiteReplacesTheRefusal(): void
    {
        $plain = $this->whole($this->open(0));
        $this->configureSite(['en_US.UTF-8', 'de_DE.UTF-8'], "errorHandling:\n  -\n    errorCode: 403\n    errorHandler: Page\n    errorContentSource: 't3://page?uid=1'\n  -\n    errorCode: 404\n    errorHandler: Page\n    errorContentSource: 't3://page?uid=1'\n");
        $this->emptyTheCaches();

        self::assertSame($plain, $this->whole($this->open(0)));
        self::assertSame(0, $this->pool->getConnectionForTable('cache_pages')->count('*', 'cache_pages', []));

        // The error page of the site does work, and it is kept.
        self::assertStringContainsString('<nav>', (string) $this->open(0, '', '/not-there')->getBody());
        self::assertGreaterThan(0, $this->pool->getConnectionForTable('cache_pages')->count('*', 'cache_pages', []));
    }

    /**
     * Both directions, with caches that are empty and that a visitor filled:
     * no visitor gets a text of the proposal, and the preview shows no text a
     * visitor's request left in a cache.
     */
    #[Test]
    #[DataProvider('waysIntoTheWorkspace')]
    public function noCacheIsSharedWithVisitors(int $user, int $workspace, string $run, string $query, bool $filled): void
    {
        $visitor = $this->whole($this->open(0, ''));
        self::assertStringContainsString('<cached><h2>Old 30</h2>', $visitor[2]);
        self::assertNotSame([], $this->cachesWith('Old 30'), 'the caches are on');
        $this->emptyTheCaches();

        $this->storeProposal();
        $this->storePageTitle();
        $this->change('be_users', ['workspace_id' => $workspace], ['uid' => $user]);
        $this->insertPreviewLink();
        if ($filled) {
            $this->open(0, '');
        }

        $preview = $this->open($user, $run, '/second' . $query);
        self::assertSame(200, $preview->getStatusCode());
        self::assertStringContainsString('<cached><h2>' . self::SECRET . '</h2>', (string) $preview->getBody());
        self::assertStringContainsString(self::TITLE, (string) $preview->getBody());
        self::assertStringNotContainsString('Old 30', (string) $preview->getBody());
        self::assertStringNotContainsString('Second', (string) $preview->getBody());
        self::assertSame(['no-store'], $preview->getHeader('Cache-Control'));
        self::assertStringContainsString(self::POLICY, $preview->getHeaderLine('Content-Security-Policy'));

        self::assertSame($visitor, $this->whole($this->open(0, '')));
        self::assertNotContains('cache_pages', $this->cachesWith(self::SECRET));
        self::assertSame($visitor, $this->whole($this->open(0, '')), 'from the cache');
        self::assertStringNotContainsString('sandbox', implode("\n", $visitor[1]));
    }

    /**
     * @return iterable<string, array{int, int, string, string, bool}>
     */
    public static function waysIntoTheWorkspace(): iterable
    {
        foreach (['empty' => false, 'filled' => true] as $caches => $filled) {
            yield 'preview address, ' . $caches => [self::APPROVER, 0, self::UUID, '', $filled];
            yield 'member who works in the workspace, ' . $caches => [self::MEMBER, self::WORKSPACE, '', '', $filled];
            yield 'preview link of TYPO3, ' . $caches => [0, 0, '', '?ADMCMD_prev=' . str_repeat('ab', 16), $filled];
        }
    }

    /**
     * Without a workspace for proposals, no page of the site changes.
     */
    #[Test]
    public function withoutANamedWorkspaceNoHeaderChanges(): void
    {
        $this->change('be_users', ['workspace_id' => self::WORKSPACE], ['uid' => self::MEMBER]);
        $this->configure('TYPO3_CONF_VARS', ['EXTENSIONS' => ['nr_llm' => ['tools' => ['proposalWorkspace' => 0]]]]);
        $this->getService(ExtensionConfiguration::class)->set('nr_llm', ['tools' => ['proposalWorkspace' => 0]]);

        foreach ([self::MEMBER, 0] as $user) {
            self::assertStringNotContainsString('sandbox', implode("\n", $this->whole($this->open($user, ''))[1]));
        }
    }

    /**
     * A plugin can end the page with an exception that carries a response. The
     * frontend passes it around the middlewares.
     *
     * @param class-string<ImmediateResponseException> $exception
     */
    #[Test]
    #[DataProvider('answersPastTheMiddlewares')]
    public function anAnswerOfAPluginHasTheHeadersToo(string $exception, int $user, int $workspace, string $run, string $query): void
    {
        $this->putThePluginOnThePage(static fn (): never => throw new $exception(new HtmlResponse('<b>Of a plugin</b>', 200, ['Cache-Control' => 'public, max-age=60']), 1799990020));
        $this->storeProposal();
        $this->change('be_users', ['workspace_id' => $workspace], ['uid' => $user]);
        $this->insertPreviewLink();

        $preview = $this->open($user, $run, '/second' . $query);
        self::assertSame('<b>Of a plugin</b>', (string) $preview->getBody());
        self::assertSame(['no-store'], $preview->getHeader('Cache-Control'));
        self::assertStringContainsString(self::POLICY, $preview->getHeaderLine('Content-Security-Policy'));

        $visitor = $this->open(0, '');
        self::assertSame('<b>Of a plugin</b>', (string) $visitor->getBody());
        self::assertSame(['public, max-age=60'], $visitor->getHeader('Cache-Control'));
        self::assertStringNotContainsString('sandbox', $visitor->getHeaderLine('Content-Security-Policy'));
    }

    /**
     * @return iterable<string, array{class-string<ImmediateResponseException>, int, int, string, string}>
     */
    public static function answersPastTheMiddlewares(): iterable
    {
        foreach ([ImmediateResponseException::class, PropagateResponseException::class] as $exception) {
            $name = substr((string) strrchr($exception, '\\'), 1);
            yield $name . ', preview address' => [$exception, self::APPROVER, 0, self::UUID, ''];
            yield $name . ', member who works in the workspace' => [$exception, self::MEMBER, self::WORKSPACE, '', ''];
            yield $name . ', preview link of TYPO3' => [$exception, 0, 0, '', '?ADMCMD_prev=' . str_repeat('ab', 16)];
        }
    }

    /**
     * @param class-string<ImmediateResponseException> $exception
     */
    #[Test]
    #[DataProvider('exceptionsWithAResponse')]
    public function theExceptionOfAVisitorsPageGoesOnUnchanged(string $exception): void
    {
        $thrown  = new $exception(new HtmlResponse('Of a plugin'), 1799990021);
        $handler = self::createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException($thrown);
        $headers = $this->getService(ProposalPreviewHeaders::class);

        try {
            $headers->process(new ServerRequest('http://localhost/second'), $handler);
            self::fail('The exception was swallowed.');
        } catch (ImmediateResponseException $caught) {
            self::assertSame($thrown, $caught);
        }

        $response = $headers->process((new ServerRequest('http://localhost/second'))->withQueryParams(['tx_nrllm_proposal' => self::UUID]), $handler);
        self::assertSame('Of a plugin', (string) $response->getBody());
        self::assertSame(self::POLICY, $response->getHeaderLine('Content-Security-Policy'));
    }

    /**
     * @return iterable<string, array{class-string<ImmediateResponseException>}>
     */
    public static function exceptionsWithAResponse(): iterable
    {
        yield 'a response at once' => [ImmediateResponseException::class];
        yield 'a response through the middlewares' => [PropagateResponseException::class];
    }

    /**
     * The page is for a frontend group, and the site has an error page. TYPO3
     * tells an approver outside of the group that there is no such page.
     */
    #[Test]
    public function theErrorPageOfARestrictedPageHasTheHeadersToo(): void
    {
        $this->configureSite(['en_US.UTF-8', 'de_DE.UTF-8'], "errorHandling:\n  -\n    errorCode: 403\n    errorHandler: Page\n    errorContentSource: 't3://page?uid=1'\n  -\n    errorCode: 404\n    errorHandler: Page\n    errorContentSource: 't3://page?uid=1'\n");
        $this->storeProposal();
        $this->change('pages', ['fe_group' => '1'], ['uid' => 2]);

        $preview = $this->open(self::APPROVER);
        self::assertSame(404, $preview->getStatusCode());
        self::assertStringContainsString('<nav>', (string) $preview->getBody());
        self::assertSame(['no-store'], $preview->getHeader('Cache-Control'));
        self::assertStringContainsString(self::POLICY, $preview->getHeaderLine('Content-Security-Policy'));

        $visitor = $this->open(0, '');
        self::assertSame(403, $visitor->getStatusCode());
        self::assertStringContainsString('<nav>', (string) $visitor->getBody());
        self::assertStringNotContainsString('sandbox', $visitor->getHeaderLine('Content-Security-Policy'));
    }

    /**
     * The proposal says where it is stored, not the setting. As long as one is
     * in the workspace, every way into it stays protected.
     */
    #[Test]
    #[DataProvider('waysIntoTheWorkspace')]
    public function aPreviewStaysPrivateWhenTheSettingChanged(int $user, int $workspace, string $run, string $query, bool $filled): void
    {
        $visitor = $this->whole($this->open(0, ''));
        $this->emptyTheCaches();
        $this->storeProposal();
        if ($filled) {
            $this->open(0, '');
        }

        $this->change('be_users', ['workspace_id' => $workspace], ['uid' => $user]);
        $this->insertPreviewLink();
        $this->getService(ExtensionConfiguration::class)->set('nr_llm', ['tools' => ['proposalWorkspace' => 0]]);

        $preview = $this->open($user, $run, '/second' . $query);
        self::assertStringContainsString('<cached><h2>' . self::SECRET . '</h2>', (string) $preview->getBody());
        self::assertSame(['no-store'], $preview->getHeader('Cache-Control'));
        self::assertStringContainsString(self::POLICY, $preview->getHeaderLine('Content-Security-Policy'));
        self::assertSame($visitor, $this->whole($this->open(0, '')));
    }

    /**
     * A member of another workspace, and of this one without a stored proposal,
     * gets the page of the site as it is.
     */
    #[Test]
    public function afterTheSettingWasSwitchedOffOnlyAStoredProposalIsProtected(): void
    {
        $this->storeProposal();
        $this->pool->getConnectionForTable('sys_workspace')->insert('sys_workspace', ['uid' => 2, 'title' => 'Relaunch', 'members' => 'be_users_' . self::MEMBER]);
        $this->getService(ExtensionConfiguration::class)->set('nr_llm', ['tools' => ['proposalWorkspace' => 0]]);

        $this->change('be_users', ['workspace_id' => 2], ['uid' => self::MEMBER]);
        self::assertStringNotContainsString('sandbox', $this->open(self::MEMBER, '')->getHeaderLine('Content-Security-Policy'));

        $this->change('be_users', ['workspace_id' => self::WORKSPACE], ['uid' => self::MEMBER]);
        self::assertStringContainsString('sandbox', $this->open(self::MEMBER, '')->getHeaderLine('Content-Security-Policy'));
        // Its versions could not be discarded.
        $this->change('tx_nrllm_agentrun', ['status' => 'completed'], ['uid' => self::RUN]);
        self::assertStringContainsString('sandbox', $this->open(self::MEMBER, '')->getHeaderLine('Content-Security-Policy'));
        $this->change('tx_nrllm_agentrun', ['proposal' => ''], ['uid' => self::RUN]);
        self::assertStringNotContainsString('sandbox', $this->open(self::MEMBER, '')->getHeaderLine('Content-Security-Policy'));
    }

    /**
     * The policy of the site stays beside ours, and the browser applies both.
     */
    #[Test]
    public function aPolicyOfTheSiteStays(): void
    {
        $this->storeProposal();
        $this->change('sys_template', ['config' => self::TYPOSCRIPT . "\nconfig.additionalHeaders.10.header = Content-Security-Policy: img-src 'none'\n"], ['pid' => 1]);

        self::assertSame(["img-src 'none'", self::POLICY], $this->open(self::EDITOR)->getHeader('Content-Security-Policy'));
    }

    /**
     * @return array{int, list<string>, string}
     */
    private function whole(ResponseInterface $response): array
    {
        $headers = $response->getHeaders();
        ksort($headers);

        $lines = [];
        foreach ($headers as $name => $values) {
            $lines[] = $name . ': ' . implode(', ', $values);
        }

        return [$response->getStatusCode(), $lines, (string) $response->getBody()];
    }

    /**
     * Open the address as a browser does that holds the session of a user: 0
     * is no session, -1 one the server does not know.
     *
     * @param string|array<int, string> $run     the value of the parameter, '' to leave it out
     * @param array<string, string>     $headers
     */
    private function open(int $user, string|array $run = self::UUID, string $path = '/second', array $headers = [], string $host = 'localhost'): ResponseInterface
    {
        $request = new InternalRequest('http://' . $host . $path . ($run === '' ? '' : '?' . http_build_query(['tx_nrllm_proposal' => $run])));
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if ($user !== 0) {
            $manager = UserSessionManager::create('BE');
            $session = $manager->createAnonymousSession();
            $session = $user > 0 ? $manager->elevateToFixatedUserSession($session, $user) : $session;
            $request = $request->withCookieParams([BackendUserAuthentication::getCookieName() => $session->getJwt()]);
        }

        return $this->executeFrontendSubRequest($request);
    }

    /**
     * @param list<string> $locales
     */
    private function configureSite(array $locales, string $more = ''): void
    {
        $languages = '';
        foreach ($locales as $uid => $locale) {
            $languages .= sprintf("  -\n    title: %s\n    enabled: true\n    languageId: %d\n    base: %s\n    locale: %s\n", $locale, $uid, $uid === 0 ? '/' : '/de/', $locale);
        }

        foreach ([Environment::getConfigPath() . '/sites/main', $this->instancePath . '/typo3conf/sites/main'] as $directory) {
            file_put_contents($directory . '/config.yaml', "rootPageId: 1\nbase: 'http://localhost/'\nlanguages:\n" . $languages . $more);
        }

        $this->getService(CacheManager::class)->flushCaches();
    }

    private function emptyTheCaches(): void
    {
        $this->getService(CacheManager::class)->flushCaches();
        foreach (['cache_pages', 'cache_hash', 'cache_rootline'] as $table) {
            $this->pool->getConnectionForTable($table)->truncate($table);
        }
    }

    /**
     * @return list<string> the caches with an entry that holds the text
     */
    private function cachesWith(string $text): array
    {
        return array_values(array_filter(
            ['cache_pages', 'cache_hash', 'cache_rootline'],
            fn (string $table): bool => str_contains(serialize($this->pool->getConnectionForTable($table)->executeQuery('SELECT content FROM ' . $table)->fetchFirstColumn()), $text),
        ));
    }

    private function insertPreviewLink(): void
    {
        $this->pool->getConnectionForTable('sys_preview')->insert('sys_preview', ['keyword' => str_repeat('ab', 16), 'tstamp' => time(), 'endtime' => time() + 3600, 'config' => json_encode(['fullWorkspace' => self::WORKSPACE], JSON_THROW_ON_ERROR)]);
    }

    /**
     * @param Closure(): string $act
     */
    private function putThePluginOnThePage(Closure $act): void
    {
        ProposalPreviewPlugin::$act = $act;
        $this->change('sys_template', ['config' => self::TYPOSCRIPT . "\npage.5 = USER\npage.5.userFunc = " . ProposalPreviewPlugin::class . '->render'], ['pid' => 1]);
        $this->emptyTheCaches();
    }

    /**
     * A proposed page title beside the proposal: it reaches the menu and the
     * cache of the root line.
     */
    private function storePageTitle(): void
    {
        $user = (new ActingBackendUserResolver())->resolve(AiActorContext::backendUser(self::EDITOR, workspaceId: self::WORKSPACE));
        self::assertNotNull($user);
        self::assertFalse($this->getService(ToolRegistry::class)->get('update_page_metadata')?->execute(['uid' => 2, 'title' => self::TITLE], ToolExecutionContext::fromBackendUser($user))->isError);
    }

    private function storeProposal(int $element = self::TEXT): void
    {
        $this->pool->getConnectionForTable('tx_nrllm_agentrun')->insert('tx_nrllm_agentrun', ['uid' => self::RUN, 'uuid' => self::UUID, 'status' => 'waiting_for_approval', 'be_user' => self::EDITOR, 'crdate' => time()]);
        $tool = $this->getService(ToolRegistry::class)->get('update_content_element');
        self::assertInstanceOf(ToolInterface::class, $tool);
        self::assertNull($this->getService(ProposalStoreInterface::class)->store(self::RUN, $this->proposal($element), $tool, AiActorContext::backendUser(self::EDITOR, workspaceId: 0), self::WORKSPACE));
        $this->saveState(true, $element);
    }

    private function saveState(bool $stores, int $element = self::TEXT, string $refusal = '', string $lost = ''): void
    {
        $state = new SuspendedRunState([], [$this->proposal($element)->toArray()], 1, 0, 0, initiatingActor: AiActorContext::backendUser(self::EDITOR, workspaceId: 0), storesProposal: $stores, proposalRefusal: $refusal, proposalLost: $lost);
        $this->change('tx_nrllm_agentrun', ['suspended_state' => $this->getService(AgentStateCodec::class)->encode(json_encode($state->toArray(), JSON_THROW_ON_ERROR), AgentStateCodec::PURPOSE_SUSPENDED_STATE)], ['uid' => self::RUN]);
    }

    private function card(int $user): PendingCallView
    {
        $calls = $this->waiting($user)->pendingCalls;
        self::assertCount(1, $calls);

        return $calls[0];
    }

    private function waiting(int $user): WaitingRunView
    {
        $run = $this->getService(AgentRunPersister::class)->findRun(self::UUID);
        self::assertInstanceOf(AgentRun::class, $run);
        $cards = $this->getService(WaitingRunViewFactory::class)->buildWaiting([$run], $this->setUpBackendUser($user));
        self::assertCount(1, $cards);

        return $cards[0];
    }

    /**
     * The card as the approvals inbox prints it.
     */
    private function printedCard(int $user): DOMXPath
    {
        $run        = $this->waiting($user);
        $parameters = new ExtbaseRequestParameters();
        $parameters->setControllerName('Backend\AgentRun');
        $parameters->setControllerActionName('list');
        $parameters->setControllerExtensionName('NrLlm');
        $request = (new ServerRequest('https://localhost/typo3/', 'GET', 'php://input', [], ['HTTP_HOST' => 'localhost', 'HTTPS' => 'on', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '127.0.0.1']))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('route', new Route('/module/nrllm/runs', ['packageName' => 'netresearch/nr-llm']))
            ->withAttribute('extbase', $parameters);
        $GLOBALS['TYPO3_REQUEST'] = $request = $request->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));
        $GLOBALS['LANG']          = $this->getService(LanguageServiceFactory::class)->create('default');
        $partials                 = 'EXT:nr_llm/Resources/Private/Partials/';
        $view                     = $this->getService(ViewFactoryInterface::class)->create(new ViewFactoryData(
            partialRootPaths: [$partials],
            templatePathAndFilename: $partials . 'Backend/AgentRun/ApprovalControls.html',
            request: new ExtbaseRequest($request),
        ));
        // Its parser does not know the elements of HTML 5.
        libxml_use_internal_errors(true);
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML('<?xml encoding="utf-8"?>' . $view->assign('run', $run)->render()));
        libxml_clear_errors();
        libxml_use_internal_errors(false);

        return new DOMXPath($document);
    }

    private function proposal(int $element): ToolCall
    {
        return new ToolCall('c1', 'update_content_element', ['uid' => $element, 'fields' => ['header' => self::SECRET]]);
    }

    /**
     * The state before the proposal.
     */
    private function forget(): void
    {
        $this->pool->getConnectionForTable('tx_nrllm_agentrun')->delete('tx_nrllm_agentrun', ['uid' => self::RUN]);
        foreach (['tt_content', 'sys_file_reference'] as $table) {
            $this->pool->getConnectionForTable($table)->delete($table, ['t3ver_wsid' => self::WORKSPACE]);
        }

        $this->change('tt_content', ['subheader' => 'Sub'], ['uid' => self::TEXT]);
        $this->getService(CacheManager::class)->flushCaches();
    }
}

<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool\Proposal;

use Closure;
use Netresearch\NrLlm\Domain\Enum\WriteCompleteness;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Domain\ValueObject\ToolCall;
use Netresearch\NrLlm\Service\Tool\ActingBackendUserResolver;
use Netresearch\NrLlm\Service\Tool\Builtin\ToolDataHandler;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalDiscard;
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
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * What leaves the installation because of a stored proposal (ADR-327): the
 * mails of the workspace, and what an extension sees when a record is saved.
 */
#[CoversClass(ProposalStore::class)]
#[CoversClass(ProposalPublisher::class)]
final class ProposalSideEffectsTest extends AbstractFunctionalTestCase
{
    use ProposalFixtureTrait;

    /** @var non-empty-string[] */
    protected array $coreExtensionsToLoad = ['extbase', 'fluid', 'frontend', 'seo', 'workspaces'];

    private const RUN = 7;

    private ProposalStore $store;

    private ProposalPublisher $publisher;

    private string $mails;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importProposalFixture();
        $this->pool->getConnectionForTable('tx_nrllm_agentrun')->insert('tx_nrllm_agentrun', ['uid' => self::RUN, 'uuid' => 'run-7', 'status' => 'running', 'be_user' => self::EDITOR]);

        // Every notification of the workspace is on, for everybody.
        $settings = ['stagechg_notification' => 1];
        foreach (['edit', 'publish', 'execute'] as $stage) {
            $settings += [$stage . '_allow_notificaton_settings' => 3, $stage . '_notification_preselection' => 3, $stage . '_notification_defaults' => 'be_users_1,be_users_2'];
        }

        $this->change('sys_workspace', $settings, ['uid' => self::WORKSPACE]);
        $this->change('be_users', ['email' => 'editor@example.com'], ['uid' => self::EDITOR]);
        $this->change('be_users', ['email' => 'admin@example.com'], ['uid' => 1]);
        $this->mails = $this->instancePath . '/typo3temp/var/mails-' . bin2hex(random_bytes(4));
        $this->configure('TYPO3_CONF_VARS', [
            'MAIL'       => ['transport' => 'mbox', 'transport_mbox_file' => $this->mails, 'defaultMailFromAddress' => 'typo3@example.com'],
            'SC_OPTIONS' => ['t3lib/class.t3lib_tcemain.php' => ['processCmdmapClass' => ['proposal_test' => ProposalPublishHook::class], 'processDatamapClass' => ['proposal_test' => ProposalPublishHook::class]]],
        ]);

        // TYPO3 13.4 reads it while it makes a mail.
        $GLOBALS['TYPO3_REQUEST'] = null;

        $rows            = new ProposalRows($this->pool, $this->getService(CacheManager::class), new NullLogger());
        $environment     = new WorkerWriteEnvironment($this->getService(LanguageServiceFactory::class));
        $this->store     = new ProposalStore($this->pool, new ActingBackendUserResolver(), $environment, $rows, new NullLogger(), new ProposalDiscard($this->pool, new ActingBackendUserResolver(), $environment, $rows, new NullLogger()));
        $this->publisher = new ProposalPublisher($this->pool, new ActingBackendUserResolver(), $environment, $rows, new NullLogger());
    }

    protected function tearDown(): void
    {
        ProposalPublishHook::$published = null;
        ProposalPublishHook::$saved     = null;
        unset($GLOBALS['LANG'], $GLOBALS['BE_USER'], $GLOBALS['TYPO3_REQUEST']);
        parent::tearDown();
    }

    /**
     * TYPO3 sends inside the run of the command, so before the publication is
     * committed. A core version that starts to send without a named recipient
     * turns this red.
     *
     * @param Closure(self): void $act
     */
    #[Test]
    #[DataProvider('whatHappensToAProposal')]
    public function noStepOfAProposalSendsAMail(Closure $act): void
    {
        $this->storeProposal();
        $act($this);

        self::assertSame('', $this->sentMails());

        // The same workspace does send when a command names somebody.
        $this->storeProposal();
        $user = (new ActingBackendUserResolver())->resolve(AiActorContext::backendUser(self::EDITOR, workspaceId: self::WORKSPACE));
        self::assertInstanceOf(BackendUserAuthentication::class, $user);
        $version     = $this->value('tt_content', 'uid', ['t3ver_oid' => self::TEXT, 't3ver_wsid' => self::WORKSPACE]);
        $dataHandler = GeneralUtility::makeInstance(ToolDataHandler::class);
        $dataHandler->start([], ['tt_content' => [$version => ['version' => ['action' => 'setStage', 'stageId' => -10, 'notificationAlternativeRecipients' => [['email' => 'editor@example.com']]]]]], $user);
        $dataHandler->process_cmdmap();
        self::assertStringContainsString('editor@example.com', $this->sentMails());
    }

    /**
     * @return iterable<string, array{Closure(self): void}>
     */
    public static function whatHappensToAProposal(): iterable
    {
        yield 'it only waits' => [static function (): void {}];
        yield 'it is discarded' => [static function (self $test): void {
            self::assertTrue($test->store->discard(self::RUN));
            self::assertSame([], $test->versions());
        }];
        yield 'it is published' => [static function (self $test): void {
            self::assertSame(WriteCompleteness::COMPLETE, $test->publisher->publish(self::RUN, $test->proposal())->writeCompleteness);
        }];
        yield 'its publication is taken back' => [static function (self $test): void {
            ProposalPublishHook::$published = static fn () => $test->change('tt_content', ['subheader' => 'By a hook'], ['uid' => self::TEXT]);
            self::assertTrue($test->publisher->publish(self::RUN, $test->proposal())->isError);
            self::assertNotSame([], $test->versions());
            ProposalPublishHook::$published = null;
            self::assertTrue($test->store->discard(self::RUN));
        }];
    }

    /**
     * Storing runs the tool, so every extension that reacts to a saved record
     * has the text before anybody has read it.
     */
    #[Test]
    public function anExtensionThatReactsToASavedRecordSeesTheTextBeforeTheApproval(): void
    {
        $seen                       = [];
        ProposalPublishHook::$saved = static function (string $table, array $fields) use (&$seen): void {
            $seen[] = $table . ': ' . (is_string($fields['header'] ?? null) ? $fields['header'] : '');
        };

        foreach ([self::TEXT, self::IMAGE, self::IMAGE_AND_TRANSLATION, self::TRANSLATION] as $element) {
            $seen = [];
            $this->storeProposal($element);

            self::assertContains('tt_content: ' . self::SECRET, $seen);
            self::assertNotSame(self::SECRET, $this->value('tt_content', 'header', ['uid' => $element]));
            self::assertTrue($this->store->discard(self::RUN));
        }
    }

    private function sentMails(): string
    {
        return is_file($this->mails) ? (string) file_get_contents($this->mails) : '';
    }

    private function storeProposal(int $element = self::TEXT): void
    {
        $tool = $this->getService(ToolRegistry::class)->get('update_content_element');
        self::assertInstanceOf(ToolInterface::class, $tool);
        self::assertNull($this->store->store(self::RUN, $this->proposal($element), $tool, AiActorContext::backendUser(self::EDITOR, workspaceId: 0), self::WORKSPACE));
    }

    private function proposal(int $element = self::TEXT): ToolCall
    {
        return new ToolCall('c1', 'update_content_element', ['uid' => $element, 'fields' => ['header' => self::SECRET]]);
    }
}

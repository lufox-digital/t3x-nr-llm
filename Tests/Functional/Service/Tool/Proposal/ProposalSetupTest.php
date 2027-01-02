<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool\Proposal;

use Closure;
use Netresearch\NrLlm\Domain\Enum\ProposalRefusal;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Domain\ValueObject\ToolCall;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalSetup;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalStoreInterface;
use Netresearch\NrLlm\Service\Tool\ToolInterface;
use Netresearch\NrLlm\Service\Tool\ToolRegistry;
use Netresearch\NrLlm\Tests\Functional\AbstractFunctionalTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;

/**
 * What the module tells an administrator about the workspace for proposals
 * (ADR-327), and that it agrees with what storing does.
 */
#[CoversClass(ProposalSetup::class)]
final class ProposalSetupTest extends AbstractFunctionalTestCase
{
    use ProposalFixtureTrait;

    /** @var non-empty-string[] */
    protected array $coreExtensionsToLoad = ['extbase', 'fluid', 'frontend', 'seo', 'workspaces'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importProposalFixture();
        $this->pool->getConnectionForTable('tx_nrllm_agentrun')->insert('tx_nrllm_agentrun', ['uid' => 7, 'uuid' => 'run', 'status' => 'waiting_for_approval', 'be_user' => self::EDITOR, 'crdate' => time()]);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['LANG'], $GLOBALS['BE_USER']);
        parent::tearDown();
    }

    /**
     * @param Closure(self): void $arrange
     * @param list<string>        $sentences the labels of what the module says, with their value
     */
    #[Test]
    #[DataProvider('settings')]
    public function theModuleSaysWhatIsMissing(int|string|null $setting, Closure $arrange, bool $works, array $sentences, ?ProposalRefusal $refusal): void
    {
        $arrange($this);
        $this->getService(ExtensionConfiguration::class)->set('nr_llm', ['tools' => ['proposalWorkspace' => $setting]]);

        $state = $this->getService(ProposalSetup::class)->state();

        self::assertNotNull($state);
        self::assertSame($works, $state['works']);
        $said = array_map(static fn (array $sentence): string => $sentence['key'] . ($sentence['value'] !== '' ? ': ' . $sentence['value'] : ''), $state['sentences']);
        self::assertSame($sentences, $said);
        foreach (['default', 'de'] as $language) {
            foreach ($state['sentences'] as $sentence) {
                $text = $this->getService(LanguageServiceFactory::class)->create($language)->sL(ProposalSetup::LABELS . $sentence['key']);
                self::assertNotSame('', $text, $language . ' ' . $sentence['key']);
                self::assertSame($sentence['value'] !== '' ? 1 : 0, substr_count($text, '%s'), $text);
            }
        }

        self::assertSame($refusal, $this->store((int) $setting));
    }

    /**
     * @return iterable<string, array{int|string|null, Closure(self): void, bool, list<string>, ?ProposalRefusal}>
     */
    public static function settings(): iterable
    {
        $ready = static fn (): null => null;
        $as    = static fn (array $workspace): Closure => static fn (self $test) => $test->change('sys_workspace', $workspace, ['uid' => self::WORKSPACE]);
        yield 'a workspace that is set up' => [self::WORKSPACE, $ready, true, ['proposal.works: Proposals'], null];
        yield 'typed with a space' => [' 1 ', $ready, true, ['proposal.works: Proposals'], null];
        yield 'no such workspace' => ['99', $ready, false, ['proposal.noWorkspace: 99'], ProposalRefusal::WORKSPACE];
        yield 'a deleted workspace' => ['1', $as(['deleted' => 1]), false, ['proposal.noWorkspace: 1'], ProposalRefusal::WORKSPACE];
        yield 'its name instead of its number' => ['Proposals', $ready, false, ['proposal.noNumber: Proposals'], ProposalRefusal::WORKSPACE];
        yield 'below zero' => ['-1', $ready, false, ['proposal.noNumber: -1'], ProposalRefusal::WORKSPACE];
        yield 'it publishes from every stage' => [1, $as(['publish_access' => 0]), false, ['proposal.publishStage: Proposals'], ProposalRefusal::PUBLISH_STAGE];
        yield 'it publishes from every stage, for owners only' => [1, $as(['publish_access' => 2]), false, ['proposal.publishStage: Proposals'], ProposalRefusal::PUBLISH_STAGE];
        yield 'nobody is in it' => [1, $as(['members' => '', 'adminusers' => '']), true, ['proposal.works: Proposals', 'proposal.nobody'], ProposalRefusal::MEMBER];
        yield 'an owner and no member' => [1, $as(['members' => '', 'adminusers' => 'be_users_2']), true, ['proposal.works: Proposals'], null];
        yield 'stages of its own' => [1, $as(['custom_stages' => 1]), true, ['proposal.works: Proposals', 'proposal.ownersOnly'], ProposalRefusal::CUSTOM_STAGES];
        yield 'only owners publish' => [1, $as(['publish_access' => 3]), true, ['proposal.works: Proposals', 'proposal.ownersOnly'], ProposalRefusal::PUBLISH_RIGHT];
    }

    #[Test]
    public function itAsksForTheDatabaseUpdateFirst(): void
    {
        $this->getService(ExtensionConfiguration::class)->set('nr_llm', ['tools' => ['proposalWorkspace' => self::WORKSPACE]]);
        $connection = $this->pool->getConnectionForTable('tx_nrllm_agentrun');
        $connection->executeStatement('ALTER TABLE tx_nrllm_agentrun RENAME COLUMN proposal TO proposal_away');

        try {
            self::assertSame(['works' => false, 'sentences' => [['key' => 'proposal.noColumn', 'value' => '']]], $this->getService(ProposalSetup::class)->state());
        } finally {
            $connection->executeStatement('ALTER TABLE tx_nrllm_agentrun RENAME COLUMN proposal_away TO proposal');
        }
    }

    #[Test]
    #[DataProvider('off')]
    public function switchedOffItSaysNothing(int|string|null $setting): void
    {
        $this->getService(ExtensionConfiguration::class)->set('nr_llm', ['tools' => ['proposalWorkspace' => $setting]]);

        self::assertNull($this->getService(ProposalSetup::class)->state());
    }

    /**
     * @return iterable<string, array{int|string|null}>
     */
    public static function off(): iterable
    {
        yield 'the default' => [0];
        yield 'from the form' => ['0'];
        yield 'emptied' => [''];
        yield 'never written' => [null];
    }

    private function store(int $workspace): ?ProposalRefusal
    {
        $tool = $this->getService(ToolRegistry::class)->get('update_content_element');
        self::assertInstanceOf(ToolInterface::class, $tool);

        return $this->getService(ProposalStoreInterface::class)->store(7, new ToolCall('c1', 'update_content_element', ['uid' => self::TEXT, 'fields' => ['header' => self::SECRET]]), $tool, AiActorContext::backendUser(self::EDITOR, workspaceId: 0), $workspace);
    }
}

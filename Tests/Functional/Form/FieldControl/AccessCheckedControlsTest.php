<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Form\FieldControl;

use Netresearch\NrLlm\Form\FieldControl\AccessCheckedAddRecord;
use Netresearch\NrLlm\Form\FieldControl\AccessibleName;
use Netresearch\NrLlm\Form\FieldControl\ForeignTable;
use Netresearch\NrLlm\Form\FieldControl\ManageRecordsControl;
use Netresearch\NrLlm\Form\FieldControl\RecordControlAccess;
use Netresearch\NrLlm\Tests\Functional\AbstractFunctionalTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;

/**
 * The create and manage controls next to a record select (ADR-255): rendered
 * for a user who can use them, absent for one who cannot, and named for
 * assistive technology.
 */
#[CoversClass(AccessCheckedAddRecord::class)]
#[CoversClass(ManageRecordsControl::class)]
#[CoversClass(AccessibleName::class)]
#[CoversClass(ForeignTable::class)]
final class AccessCheckedControlsTest extends AbstractFunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/RecordControlAccess.csv');
    }

    private function access(): RecordControlAccess
    {
        return new RecordControlAccess($this->get(ModuleProvider::class));
    }

    private function loginAs(int $uid): void
    {
        $user            = $this->setUpBackendUser($uid);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($user);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $data    FormEngine data that differs from the default
     *
     * @return array<string, mixed>
     */
    private function addRecord(array $options, array $data = []): array
    {
        $control = new AccessCheckedAddRecord($this->get(UriBuilder::class), $this->access());
        $control->setData(array_replace([
            'tableName'      => 'tx_nrllm_task',
            'fieldName'      => 'configuration_uid',
            'databaseRow'    => ['uid' => 7],
            'effectivePid'   => 1,
            'returnUrl'      => '/typo3/main',
            'renderData'     => ['fieldControlOptions' => $options],
            'parameterArray' => [
                'itemFormElName' => 'data[tx_nrllm_task][7][configuration_uid]',
                'fieldConf'      => ['config' => ['type' => 'select', 'foreign_table' => 'tx_nrllm_configuration']],
            ],
        ], $data));

        return $control->render();
    }

    /**
     * Page TSconfig as FormEngine hands it to a node, naming the page for new
     * records of the field.
     *
     * @return array<string, mixed>
     */
    private function pageTsConfig(int $pid): array
    {
        return ['TCEFORM.' => ['tx_nrllm_task.' => ['configuration_uid.' => ['PAGE_TSCONFIG_ID' => (string) $pid]]]];
    }

    /**
     * The page the link of a rendered create control leads to.
     *
     * @param array<string, mixed> $result
     */
    private function linkedPid(array $result): string
    {
        $link = $result['linkAttributes'] ?? null;
        self::assertIsArray($link, 'the control is rendered');
        self::assertIsString($link['href'] ?? null);
        parse_str((string) parse_url($link['href'], PHP_URL_QUERY), $query);
        self::assertIsArray($query['P'] ?? null);
        self::assertIsArray($query['P']['params'] ?? null);
        self::assertIsString($query['P']['params']['pid'] ?? null);

        return $query['P']['params']['pid'];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function manage(array $options): array
    {
        $control = new ManageRecordsControl($this->get(UriBuilder::class), $this->access());
        $control->setData(['renderData' => ['fieldControlOptions' => $options]]);

        return $control->render();
    }

    #[Test]
    public function createIsOfferedWhereTheUserMayCreateAndNamedForScreenReaders(): void
    {
        $this->loginAs(5);

        $result = $this->addRecord(['pid' => '1', 'setValue' => 'set']);

        self::assertSame('actions-plus', $result['iconIdentifier'] ?? null);
        $link = $result['linkAttributes'] ?? null;
        self::assertIsArray($link);
        self::assertSame('Create new', $link['aria-label'] ?? null);
        self::assertIsString($link['href'] ?? null);
        self::assertStringContainsString('tx_nrllm_configuration', urldecode($link['href']));
    }

    #[Test]
    public function createIsAbsentWhereTheUserMayNotCreate(): void
    {
        $this->loginAs(5);
        self::assertSame([], $this->addRecord(['pid' => '2']), 'page only shows');
        self::assertSame([], $this->addRecord(['pid' => '0']), 'root level');
        self::assertSame([], $this->addRecord(['pid' => '1', 'table' => 'tx_nrllm_model']), 'table not modifiable');

        $this->loginAs(6);
        self::assertSame([], $this->addRecord(['pid' => '1']), 'no rights at all');
    }

    #[Test]
    public function aPageTsConfigMarkerIsCheckedAgainstThePageItNames(): void
    {
        $this->loginAs(5);
        $options = ['pid' => '###PAGE_TSCONFIG_ID###'];

        // The page being edited (effectivePid) does not decide, in either direction.
        self::assertSame('1', $this->linkedPid($this->addRecord($options, ['effectivePid' => 2, 'pageTsConfig' => $this->pageTsConfig(1)])));
        self::assertSame([], $this->addRecord($options, ['effectivePid' => 1, 'pageTsConfig' => $this->pageTsConfig(2)]), 'page only shows');
    }

    #[Test]
    public function aPageTsConfigMarkerWithoutAValueMeansTheRootLevel(): void
    {
        $options = ['pid' => '###PAGE_TSCONFIG_ID###'];

        $this->loginAs(5);
        self::assertSame([], $this->addRecord($options), 'an editor may not create on the root level');

        $this->loginAs(1);
        self::assertSame('0', $this->linkedPid($this->addRecord($options)));
    }

    #[Test]
    public function theOtherMarkersAreCheckedAgainstThePageTheyLeadTo(): void
    {
        $this->loginAs(5);

        $currentPid = ['pid' => '###CURRENT_PID###'];
        self::assertSame('1', $this->linkedPid($this->addRecord($currentPid, ['effectivePid' => 1])));
        self::assertSame([], $this->addRecord($currentPid, ['effectivePid' => 2]), 'page only shows');

        $thisUid = ['pid' => '###THIS_UID###'];
        self::assertSame('1', $this->linkedPid($this->addRecord($thisUid, ['databaseRow' => ['uid' => 1], 'effectivePid' => 2])));
        self::assertSame([], $this->addRecord($thisUid, ['databaseRow' => ['uid' => 2], 'effectivePid' => 1]), 'page only shows');

        // Without a site, the add wizard takes ###SITEROOT### to the root level.
        self::assertSame([], $this->addRecord(['pid' => '###SITEROOT###'], ['effectivePid' => 1]), 'root level');
    }

    #[Test]
    public function manageOpensTheModuleForAnAdministrator(): void
    {
        $this->loginAs(1);

        $result = $this->manage(['module' => 'nrllm_configurations', 'title' => 'LLL:EXT:nr_llm/Resources/Private/Language/locallang_tca.xlf:choiceHelp.manage.configurations']);

        $link = $result['linkAttributes'] ?? null;
        self::assertIsArray($link);
        self::assertIsString($link['href'] ?? null);
        self::assertStringContainsString('/module/nrllm/configurations', $link['href']);
        self::assertSame('Show and manage all configurations', $link['aria-label'] ?? null);
    }

    #[Test]
    public function manageIsAbsentWithoutModuleAccessOrModule(): void
    {
        $this->loginAs(5);
        self::assertSame([], $this->manage(['module' => 'nrllm_configurations']));

        $this->loginAs(1);
        self::assertSame([], $this->manage(['module' => 'no_such_module']));
        self::assertSame([], $this->manage([]));
    }
}

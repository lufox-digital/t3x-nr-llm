<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Configuration;

use Netresearch\NrLlm\Hook\RestrictedFieldsOnCopyHook;
use Netresearch\NrLlm\Tests\Functional\AbstractFunctionalTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * The limits, the groups and the gates of a configuration bind other people
 * (ADR-169 section 4): a group that may write the table changes them only with
 * an exclude-field grant for the field, and a copy never loses them.
 */
#[CoversClass(RestrictedFieldsOnCopyHook::class)]
final class GovernanceFieldRightsTest extends AbstractFunctionalTestCase
{
    private const EDITOR_UID = 3;

    private const CONFIGURATION_UID = 6;

    private const SNIPPET_UID = 5;

    private const TASK_UID = 4;

    /** Every value differs from the one in the fixture record. */
    private const CONFIGURATION_VALUES = [
        'system_prompt_data_class'   => 'publicContent',
        'max_requests_per_day'       => 7,
        'max_tokens_per_day'         => 7,
        'max_cost_per_day'           => 7,
        'allowed_groups'             => '1',
        'allowed_tool_groups'        => 'diagnostics',
        'excluded_tools'             => 'delete_record',
        'allowed_guardrails'         => 'secret-redaction',
        'require_second_approver'    => 1,
        'require_draft_workspace'    => 1,
        'require_assignment_scope'   => 1,
        'assignment_scope_max_depth' => 7,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->importFixture('BeUsers.csv');
        $pool = $this->getConnectionPool();
        foreach ([[10, 0, 'LLM'], [11, 10, 'Assistant']] as [$uid, $pid, $title]) {
            $pool->getConnectionForTable('pages')->insert('pages', [
                'uid'          => $uid, 'pid' => $pid, 'title' => $title, 'doktype' => 254,
                'perms_userid' => 1, 'perms_groupid' => 1, 'perms_user' => 31, 'perms_group' => 31, 'perms_everybody' => 31,
            ]);
        }

        $pool->getConnectionForTable('be_groups')->insert('be_groups', [
            'uid'              => 1, 'pid' => 0, 'title' => 'LLM editors',
            'tables_select'    => 'pages,tx_nrllm_promptsnippet,tx_nrllm_configuration,tx_nrllm_task',
            'tables_modify'    => 'pages,tx_nrllm_promptsnippet,tx_nrllm_configuration,tx_nrllm_task',
            'pagetypes_select' => '254',
            'db_mountpoints'   => '10',
        ]);
        $pool->getConnectionForTable('be_users')->insert('be_users', [
            'uid'       => self::EDITOR_UID, 'pid' => 0, 'username' => 'llmeditor', 'password' => 'x', 'admin' => 0,
            'usergroup' => '1', 'db_mountpoints' => '10', 'options' => 3,
        ]);
        $pool->getConnectionForTable('tx_nrllm_promptsnippet')->insert('tx_nrllm_promptsnippet', [
            'uid' => self::SNIPPET_UID, 'pid' => 10, 'name' => 'House style', 'snippet' => 'Short sentences.', 'description' => 'Original', 'tags' => 'style',
        ]);
        $pool->getConnectionForTable('tx_nrllm_configuration')->insert('tx_nrllm_configuration', [
            'uid' => self::CONFIGURATION_UID, 'pid' => 10, 'identifier' => 'chat', 'name' => 'Chat', 'description' => 'Original',
        ]);
        $pool->getConnectionForTable('tx_nrllm_task')->insert('tx_nrllm_task', [
            'uid' => self::TASK_UID, 'pid' => 10, 'identifier' => 'summary', 'name' => 'Summary',
        ]);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['BE_USER'], $GLOBALS['LANG']);
        parent::tearDown();
    }

    #[Test]
    public function writingTheTableDoesNotConveyTheGovernanceFields(): void
    {
        $fields = array_keys(self::CONFIGURATION_VALUES);
        $before = $this->row('tx_nrllm_configuration', self::CONFIGURATION_UID, $fields);
        $class  = $this->row('tx_nrllm_promptsnippet', self::SNIPPET_UID, ['data_class']);
        $this->actAs(self::EDITOR_UID);

        $this->write([
            'tx_nrllm_configuration' => [self::CONFIGURATION_UID => [...self::CONFIGURATION_VALUES, 'description' => 'Edited']],
            'tx_nrllm_promptsnippet' => [self::SNIPPET_UID => ['data_class' => 'publicContent', 'description' => 'Edited']],
        ]);

        self::assertSame(['description' => 'Edited'], $this->row('tx_nrllm_configuration', self::CONFIGURATION_UID, ['description']), 'the control: the editor may write the configuration');
        self::assertSame(['description' => 'Edited'], $this->row('tx_nrllm_promptsnippet', self::SNIPPET_UID, ['description']), 'the control: the editor may write the snippet');
        self::assertSame($before, $this->row('tx_nrllm_configuration', self::CONFIGURATION_UID, $fields));
        self::assertSame($class, $this->row('tx_nrllm_promptsnippet', self::SNIPPET_UID, ['data_class']));
    }

    /**
     * Without this, a value that the form does not offer would be dropped for
     * everybody, and the refusal above would prove nothing.
     */
    #[Test]
    public function anAdministratorWritesEveryOneOfThem(): void
    {
        $fields = array_keys(self::CONFIGURATION_VALUES);
        $before = $this->row('tx_nrllm_configuration', self::CONFIGURATION_UID, $fields);
        $class  = $this->row('tx_nrllm_promptsnippet', self::SNIPPET_UID, ['data_class']);
        $this->actAs(1);

        $this->write([
            'tx_nrllm_configuration' => [self::CONFIGURATION_UID => self::CONFIGURATION_VALUES],
            'tx_nrllm_promptsnippet' => [self::SNIPPET_UID => ['data_class' => 'publicContent']],
        ]);

        $after = $this->row('tx_nrllm_configuration', self::CONFIGURATION_UID, $fields);
        foreach ($fields as $field) {
            self::assertNotSame($before[$field], $after[$field], $field);
        }

        self::assertNotSame($class, $this->row('tx_nrllm_promptsnippet', self::SNIPPET_UID, ['data_class']));
    }

    /**
     * The other direction: the grant for one field opens this field and leaves
     * the others closed.
     */
    #[Test]
    public function anExcludeFieldGrantOpensItsField(): void
    {
        $this->getConnectionPool()->getConnectionForTable('be_groups')
            ->update('be_groups', ['non_exclude_fields' => 'tx_nrllm_configuration:max_requests_per_day'], ['uid' => 1]);
        $before = $this->row('tx_nrllm_configuration', self::CONFIGURATION_UID, ['max_tokens_per_day']);
        $this->actAs(self::EDITOR_UID);

        $this->write(['tx_nrllm_configuration' => [self::CONFIGURATION_UID => ['max_requests_per_day' => 7, 'max_tokens_per_day' => 7]]]);

        self::assertSame(['max_requests_per_day' => '7'], $this->row('tx_nrllm_configuration', self::CONFIGURATION_UID, ['max_requests_per_day']));
        self::assertSame($before, $this->row('tx_nrllm_configuration', self::CONFIGURATION_UID, ['max_tokens_per_day']));
    }

    /**
     * The DataHandler gives a new record the default of each field that the
     * user may not edit, and the default of a limit is "no limit".
     *
     * @param array<string, int|string> $source
     */
    #[Test]
    #[DataProvider('restrictedSources')]
    public function aCopyThatWouldLoseARestrictionIsRefused(string $table, int $uid, array $source, string $field): void
    {
        $this->getConnectionPool()->getConnectionForTable($table)->update($table, $source, ['uid' => $uid]);
        $this->actAs(self::EDITOR_UID);

        $dataHandler = $this->copy($table, $uid);

        self::assertSame(1, $this->numberOf($table));
        self::assertCount(1, $dataHandler->errorLog);
        self::assertStringContainsString($field, implode('', array_filter($dataHandler->errorLog, is_string(...))));
    }

    /**
     * @return iterable<string, array{string, int, array<string, int|string>, string}>
     */
    public static function restrictedSources(): iterable
    {
        yield 'a daily limit' => ['tx_nrllm_configuration', self::CONFIGURATION_UID, ['max_cost_per_day' => 5], 'max_cost_per_day'];
        yield 'a tool group' => ['tx_nrllm_configuration', self::CONFIGURATION_UID, ['allowed_tool_groups' => 'diagnostics'], 'allowed_tool_groups'];
        yield 'a second approver' => ['tx_nrllm_configuration', self::CONFIGURATION_UID, ['require_second_approver' => 1], 'require_second_approver'];
        yield 'a rule judge that blocks, a field for administrators only' => ['tx_nrllm_configuration', self::CONFIGURATION_UID, ['rule_judge_mode' => 'block'], 'rule_judge_mode'];
        yield 'the privacy level of a task' => ['tx_nrllm_task', self::TASK_UID, ['privacy_level' => 'none'], 'privacy_level'];
        yield 'the data class of a snippet' => ['tx_nrllm_promptsnippet', self::SNIPPET_UID, ['data_class' => 'publicContent'], 'data_class'];
    }

    /**
     * The DataHandler leaves out a field for administrators only, whatever a
     * group is granted.
     */
    #[Test]
    public function aGrantDoesNotCarryAFieldForAdministratorsOnlyIntoTheCopy(): void
    {
        $pool = $this->getConnectionPool();
        $pool->getConnectionForTable('be_groups')
            ->update('be_groups', ['non_exclude_fields' => 'tx_nrllm_configuration:rule_judge_mode'], ['uid' => 1]);
        $pool->getConnectionForTable('tx_nrllm_configuration')
            ->update('tx_nrllm_configuration', ['rule_judge_mode' => 'block'], ['uid' => self::CONFIGURATION_UID]);
        $this->actAs(self::EDITOR_UID);

        $this->copy('tx_nrllm_configuration', self::CONFIGURATION_UID);

        self::assertSame(1, $this->numberOf('tx_nrllm_configuration'));
    }

    #[Test]
    public function aCopyThatWouldLoseTheAllowedGroupsIsRefused(): void
    {
        $this->restrictToGroupOne();
        $this->actAs(self::EDITOR_UID);

        $dataHandler = $this->copy('tx_nrllm_configuration', self::CONFIGURATION_UID);

        self::assertSame(1, $this->numberOf('tx_nrllm_configuration'));
        self::assertStringContainsString('allowed_groups', implode('', array_filter($dataHandler->errorLog, is_string(...))));
    }

    /**
     * A page copy creates its records without a copy command of their own.
     */
    #[Test]
    public function aPageCopyLeavesARestrictedConfigurationOutAndTakesAnOpenOne(): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_nrllm_configuration');
        $connection->update('tx_nrllm_configuration', ['pid' => 11, 'max_requests_per_day' => 5], ['uid' => self::CONFIGURATION_UID]);
        $connection->insert('tx_nrllm_configuration', ['uid' => 7, 'pid' => 11, 'identifier' => 'open', 'name' => 'Open']);
        $this->actAs(self::EDITOR_UID);

        $dataHandler = $this->copy('pages', 11);

        $copies = $dataHandler->copyMappingArray_merged['tx_nrllm_configuration'] ?? [];
        self::assertIsArray($copies);
        self::assertGreaterThan(0, $copies[7] ?? 0, 'the open configuration was copied');
        self::assertSame(3, $this->numberOf('tx_nrllm_configuration'));
    }

    #[Test]
    public function anEditorCopiesAConfigurationWithoutRestrictions(): void
    {
        $this->actAs(self::EDITOR_UID);

        $this->copy('tx_nrllm_configuration', self::CONFIGURATION_UID);

        self::assertSame(2, $this->numberOf('tx_nrllm_configuration'));
    }

    /**
     * Without the mark, the copy is not sent as a caller's system message, so
     * nothing opens up and the editor keeps the copy.
     */
    #[Test]
    public function aCopyOfAMarkedSnippetLosesTheMarkOnly(): void
    {
        $this->getConnectionPool()->getConnectionForTable('tx_nrllm_promptsnippet')
            ->update('tx_nrllm_promptsnippet', ['caller_system_digest' => str_repeat('a', 64)], ['uid' => self::SNIPPET_UID]);
        $this->actAs(self::EDITOR_UID);

        $copies = $this->copy('tx_nrllm_promptsnippet', self::SNIPPET_UID)->copyMappingArray_merged['tx_nrllm_promptsnippet'] ?? [];
        $copy   = is_array($copies) && is_numeric($copies[self::SNIPPET_UID] ?? null) ? (int) $copies[self::SNIPPET_UID] : 0;

        self::assertSame(['caller_system_digest' => ''], $this->row('tx_nrllm_promptsnippet', $copy, ['caller_system_digest']));
    }

    #[Test]
    public function aCopyWithTheGrantOrByAnAdministratorKeepsTheRestrictions(): void
    {
        $this->restrictToGroupOne();
        $this->getConnectionPool()->getConnectionForTable('be_groups')
            ->update('be_groups', ['non_exclude_fields' => 'tx_nrllm_configuration:allowed_groups'], ['uid' => 1]);

        foreach ([self::EDITOR_UID, 1] as $user) {
            $this->actAs($user);
            $copies = $this->copy('tx_nrllm_configuration', self::CONFIGURATION_UID)->copyMappingArray_merged['tx_nrllm_configuration'] ?? [];
            $copy   = is_array($copies) && is_numeric($copies[self::CONFIGURATION_UID] ?? null) ? (int) $copies[self::CONFIGURATION_UID] : 0;
            $groups = $this->getConnectionPool()->getConnectionForTable('tx_nrllm_configuration_begroups_mm')
                ->select(['uid_foreign'], 'tx_nrllm_configuration_begroups_mm', ['uid_local' => $copy])->fetchFirstColumn();
            self::assertSame([1], array_map(intval(...), $groups));
        }
    }

    private function restrictToGroupOne(): void
    {
        $this->actAs(1);
        $this->write(['tx_nrllm_configuration' => [self::CONFIGURATION_UID => ['allowed_groups' => '1']]]);
        self::assertSame(['allowed_groups' => '1'], $this->row('tx_nrllm_configuration', self::CONFIGURATION_UID, ['allowed_groups']));
    }

    private function copy(string $table, int $uid): DataHandler
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], [$table => [$uid => ['copy' => 10]]]);
        $dataHandler->process_cmdmap();

        return $dataHandler;
    }

    private function numberOf(string $table): int
    {
        return $this->getConnectionPool()->getConnectionForTable($table)->count('*', $table, []);
    }

    private function actAs(int $userUid): void
    {
        $backendUser     = $this->setUpBackendUser($userUid);
        $GLOBALS['LANG'] = $this->getService(LanguageServiceFactory::class)->createFromUserPreferences($backendUser);
    }

    /**
     * @param array<string, array<int, array<string, int|string>>> $data
     */
    private function write(array $data): void
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($data, []);
        $dataHandler->process_datamap();
    }

    /**
     * @param list<string> $fields
     *
     * @return array<string, string>
     */
    private function row(string $table, int $uid, array $fields): array
    {
        $row = $this->getConnectionPool()->getConnectionForTable($table)
            ->select($fields, $table, ['uid' => $uid])->fetchAssociative();
        self::assertIsArray($row);

        return array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $row);
    }
}

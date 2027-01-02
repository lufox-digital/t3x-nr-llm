<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Service\Tool;

use Netresearch\NrLlm\Service\Tool\TableReadAccessService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

/**
 * Unit tests for the shared read-access policy (ADR-042).
 *
 * Load-bearing: the sensitive-table denylist holds even for admins, the
 * sensitive-field pattern catches credential-ish segments without false
 * positives on editorial columns, and every gate fails closed without a
 * backend user.
 */
#[CoversClass(TableReadAccessService::class)]
final class TableReadAccessServiceTest extends TestCase
{
    private TableReadAccessService $service;

    private mixed $tcaBackup = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service   = new TableReadAccessService();
        $this->tcaBackup = $GLOBALS['TCA'] ?? null;

        $GLOBALS['TCA'] = [
            'pages'             => ['ctrl' => ['label' => 'title'], 'columns' => ['title' => []]],
            'tt_content'        => ['ctrl' => ['label' => 'header'], 'columns' => ['header' => []]],
            'be_users'          => ['ctrl' => ['label' => 'username'], 'columns' => ['username' => []]],
            'tx_nrllm_provider' => ['ctrl' => ['label' => 'name'], 'columns' => ['name' => []]],
            'tx_secret_admin'   => ['ctrl' => ['label' => 'name', 'adminOnly' => true], 'columns' => [
                'name'   => ['config' => ['type' => 'input']],
                'pin'    => ['config' => ['type' => 'password']],
                'state'  => ['config' => ['type' => 'passthrough']],
                'hidden' => ['config' => ['type' => 'input', 'renderType' => 'hidden']],
                'flex'   => ['config' => ['type' => 'flex']],
            ]],
            'tx_integer_flag' => ['ctrl' => ['label' => 'name', 'adminOnly' => 1], 'columns' => ['name' => []]],
            'tx_closed'       => ['ctrl' => ['label' => 'name', 'EXT' => ['nr_llm' => ['closedForTools' => true]]], 'columns' => ['name' => []]],
            'tx_not_closed'   => ['ctrl' => ['label' => 'name', 'EXT' => ['nr_llm' => ['closedForTools' => false]]], 'columns' => ['name' => []]],
            'tx_ordinary'     => ['ctrl' => ['label' => 'name'], 'columns' => [
                'name'  => ['config' => ['type' => 'input']],
                'pin'   => ['config' => ['type' => 'password']],
                'state' => ['config' => ['type' => 'passthrough']],
                'flex'  => ['config' => ['type' => 'flex']],
            ]],
        ];
    }

    protected function tearDown(): void
    {
        $GLOBALS['TCA'] = $this->tcaBackup;
        parent::tearDown();
    }

    #[Test]
    public function failsClosedWithoutBackendUser(): void
    {
        self::assertFalse($this->service->canReadTable(null, 'pages'));
    }

    #[Test]
    public function sensitiveTablesAreDeniedEvenForAdmins(): void
    {
        $admin = $this->createMock(BackendUserAuthentication::class);
        $admin->method('isAdmin')->willReturn(true);

        self::assertFalse($this->service->canReadTable($admin, 'be_users'));
        self::assertFalse($this->service->canReadTable($admin, 'tx_nrllm_provider'));
        self::assertTrue($this->service->canReadTable($admin, 'pages'));
    }

    #[Test]
    public function unknownTableIsDenied(): void
    {
        $admin = $this->createMock(BackendUserAuthentication::class);
        $admin->method('isAdmin')->willReturn(true);

        self::assertFalse($this->service->canReadTable($admin, 'tx_does_not_exist'));
    }

    #[Test]
    public function nonAdminNeedsTablesSelectRight(): void
    {
        $editor = $this->createMock(BackendUserAuthentication::class);
        $editor->method('isAdmin')->willReturn(false);
        $editor->method('check')->willReturnCallback(
            static fn (string $type, string $value): bool => $value === 'tt_content',
        );

        self::assertTrue($this->service->canReadTable($editor, 'tt_content'));
        self::assertFalse($this->service->canReadTable($editor, 'pages'));
    }

    #[Test]
    public function nonAdminNeverReadsAdminOnlyTables(): void
    {
        $editor = $this->createMock(BackendUserAuthentication::class);
        $editor->method('isAdmin')->willReturn(false);
        $editor->method('check')->willReturn(true);

        self::assertFalse($this->service->canReadTable($editor, 'tx_secret_admin'));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function closedTableProvider(): iterable
    {
        yield 'adminOnly' => ['tx_secret_admin'];
        yield 'adminOnly as an integer' => ['tx_integer_flag'];
        yield 'closed by its extension' => ['tx_closed'];
    }

    #[Test]
    #[DataProvider('closedTableProvider')]
    public function closedTableIsDeniedForAdminsUntilTheSettingNamesIt(string $table): void
    {
        $admin = $this->admin();

        self::assertFalse($this->service->canReadTable($admin, $table));
        self::assertFalse($this->serviceAllowing('')->canReadTable($admin, $table));
        self::assertFalse($this->serviceAllowing('pages, ' . $table . '_other')->canReadTable($admin, $table));
        self::assertTrue($this->serviceAllowing(' pages , ' . $table . ' ')->canReadTable($admin, $table));
    }

    #[Test]
    public function ordinaryTablesStayReadableForAdmins(): void
    {
        foreach (['pages', 'tt_content', 'tx_ordinary', 'tx_not_closed'] as $table) {
            self::assertTrue($this->service->canReadTable($this->admin(), $table), $table);
        }
    }

    #[Test]
    public function settingNeverOpensATableOfTheDenylist(): void
    {
        $service = $this->serviceAllowing('be_users, tx_nrllm_provider');

        self::assertFalse($service->canReadTable($this->admin(), 'be_users'));
        self::assertFalse($service->canReadTable($this->admin(), 'tx_nrllm_provider'));
    }

    #[Test]
    public function settingGivesNonAdminsNoRight(): void
    {
        $service = $this->serviceAllowing('tx_secret_admin, tx_closed');

        $withoutSelect = self::createStub(BackendUserAuthentication::class);
        $withoutSelect->method('isAdmin')->willReturn(false);
        $withoutSelect->method('check')->willReturn(false);
        self::assertFalse($service->canReadTable($withoutSelect, 'tx_closed'));

        $withSelect = self::createStub(BackendUserAuthentication::class);
        $withSelect->method('isAdmin')->willReturn(false);
        $withSelect->method('check')->willReturn(true);
        self::assertFalse($service->canReadTable($withSelect, 'tx_secret_admin'));
        self::assertTrue($service->canReadTable($withSelect, 'tx_closed'));
        self::assertFalse($this->service->canReadTable($withSelect, 'tx_closed'));
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function unusableConfigurationProvider(): iterable
    {
        yield 'a list' => [['tools' => ['readRecords' => ['allowedTables' => ['tx_secret_admin']]]]];
        yield 'tools is a string' => [['tools' => 'tx_secret_admin']];
        yield 'no key' => [['tools' => []]];
        yield 'a string' => ['tx_secret_admin'];
    }

    #[Test]
    #[DataProvider('unusableConfigurationProvider')]
    public function configurationOfAnotherShapeOpensNothing(mixed $configuration): void
    {
        $extensionConfiguration = self::createStub(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn($configuration);

        self::assertFalse((new TableReadAccessService($extensionConfiguration))->canReadTable($this->admin(), 'tx_secret_admin'));
    }

    #[Test]
    public function unreadableConfigurationOpensNothing(): void
    {
        $extensionConfiguration = self::createStub(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willThrowException(new RuntimeException('no configuration', 1798867201));

        self::assertFalse((new TableReadAccessService($extensionConfiguration))->canReadTable($this->admin(), 'tx_secret_admin'));
    }

    #[Test]
    public function markedTableIsSensitiveForWritersAlsoWhenTheSettingOpensIt(): void
    {
        self::assertTrue($this->service->isSensitiveTable('tx_closed'));
        self::assertTrue($this->serviceAllowing('tx_closed')->isSensitiveTable('tx_closed'));
        self::assertFalse($this->service->isSensitiveTable('tx_not_closed'));
        self::assertFalse($this->service->isSensitiveTable('tx_secret_admin'));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: bool}>
     */
    public static function closedFieldProvider(): iterable
    {
        yield 'password type, closed table' => ['tx_secret_admin', 'pin', true];
        yield 'password type, ordinary table' => ['tx_ordinary', 'pin', true];
        yield 'credential name, ordinary table' => ['tx_ordinary', 'api_key', true];
        yield 'passthrough, closed table' => ['tx_secret_admin', 'state', true];
        yield 'hidden element, closed table' => ['tx_secret_admin', 'hidden', true];
        yield 'flex, closed table' => ['tx_secret_admin', 'flex', true];
        yield 'no TCA, closed table' => ['tx_secret_admin', 'unknown', true];
        yield 'plain field, closed table' => ['tx_secret_admin', 'name', false];
        yield 'uid, closed table' => ['tx_secret_admin', 'uid', false];
        yield 'pid, closed table' => ['tx_secret_admin', 'pid', false];
        yield 'passthrough, ordinary table' => ['tx_ordinary', 'state', false];
        yield 'flex, ordinary table' => ['tx_ordinary', 'flex', false];
        yield 'no TCA, ordinary table' => ['tx_ordinary', 'unknown', false];
        yield 'plain field, ordinary table' => ['tx_ordinary', 'name', false];
    }

    #[Test]
    #[DataProvider('closedFieldProvider')]
    public function closedFieldsFollowNameTypeAndTable(string $table, string $field, bool $expected): void
    {
        self::assertSame($expected, $this->service->isClosedField($table, $field));
        self::assertSame($expected, $this->serviceAllowing($table)->isClosedField($table, $field));
    }

    private function admin(): BackendUserAuthentication
    {
        $admin = self::createStub(BackendUserAuthentication::class);
        $admin->method('isAdmin')->willReturn(true);

        return $admin;
    }

    private function serviceAllowing(string $tables): TableReadAccessService
    {
        $extensionConfiguration = self::createStub(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn(['tools' => ['readRecords' => ['allowedTables' => $tables]]]);

        return new TableReadAccessService($extensionConfiguration);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function fieldProvider(): array
    {
        return [
            'password'        => ['password', true],
            'api_key'         => ['api_key', true],
            'identifier_hash' => ['identifier_hash', true],
            'ses_token'       => ['ses_token', true],
            'mfa'             => ['mfa', true],
            'salt'            => ['salt', true],
            'dsn'             => ['dsn', true],
            'authorization'   => ['authorization', true],
            // camelCase concatenated credential columns (no underscore boundary):
            'accesskey'       => ['accesskey', true],
            'accessKey camel' => ['accessKey', true],
            'licensekey'      => ['licensekey', true],
            'encryptionKey'   => ['encryptionKey', true],
            // Concatenated / camelCase / digit-suffixed forms the segment
            // pattern misses, caught by the substring pattern:
            'apikey'       => ['apikey', true],
            'accessToken'  => ['accessToken', true],
            'password2'    => ['password2', true],
            'clientSecret' => ['clientSecret', true],
            'refreshtoken' => ['refreshtoken', true],
            'apitoken'     => ['apitoken', true],
            // Digit-suffixed segment secrets (confirm-style columns):
            'secret2' => ['secret2', true],
            'token2'  => ['token2', true],
            'key2'    => ['key2', true],
            // No false positives on editorial columns:
            'author'       => ['author', false],
            'author_email' => ['author_email', false],
            'title'        => ['title', false],
            'keywords'     => ['keywords', false],
            'monkey'       => ['monkey', false],
            // Bare secret/token as substrings must NOT flag these:
            'secretary' => ['secretary', false],
            'tokenizer' => ['tokenizer', false],
        ];
    }

    #[Test]
    #[DataProvider('fieldProvider')]
    public function sensitiveFieldPatternMatchesCredentialSegments(string $field, bool $expected): void
    {
        self::assertSame($expected, $this->service->isSensitiveField($field));
    }

    #[Test]
    public function filterSensitiveFieldsDropsCredentialColumns(): void
    {
        $fields = $this->service->filterSensitiveFields(['uid', 'title', 'password', 'api_key', 'author']);

        self::assertSame(['uid', 'title', 'author'], $fields);
    }

    #[Test]
    public function nrVaultAndFalStorageTablesAreSensitive(): void
    {
        // The nr_vault tables ARE the secret store (identifiers, ACLs, ciphertext).
        self::assertTrue($this->service->isSensitiveTable('tx_nrvault_secret'));
        self::assertTrue($this->service->isSensitiveTable('tx_nrvault_audit_log'));
        // sys_file_storage.configuration carries remote-driver credentials.
        self::assertTrue($this->service->isSensitiveTable('sys_file_storage'));
        // An ordinary content table is still readable.
        self::assertFalse($this->service->isSensitiveTable('pages'));
    }
}

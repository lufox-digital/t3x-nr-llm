<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool\Proposal;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Netresearch\NrLlm\Command\PurgePrivacyDataCommand;
use Netresearch\NrLlm\Command\ReapStaleAgentRunsCommand;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Service\Tool\ActingBackendUserResolver;
use Netresearch\NrLlm\Service\Tool\ToolExecutionContext;
use Netresearch\NrLlm\Service\Tool\ToolRegistry;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Schema\Capability\TcaSchemaCapability;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;

/**
 * A page with elements, a proposal workspace, and an editor who is its member
 * and no administrator.
 */
trait ProposalFixtureTrait
{
    protected const WORKSPACE = 1;

    protected const EDITOR = 2;

    protected const SECRET = 'Unread proposal text';

    protected const TEXT = 30;

    protected const IMAGE = 31;

    protected const IMAGE_AND_TRANSLATION = 32;

    protected const TRANSLATION = 33;

    private ConnectionPool $pool;

    private function importProposalFixture(): void
    {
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
        // The request's own user works in live, as in a live chat.
        $this->setUpBackendUser(self::EDITOR);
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

    /**
     * Another request: it gives up soon when a row is locked.
     */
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
     * @param array<string, int> $where
     */
    private function value(string $table, string $column, array $where): string
    {
        $value = $this->pool->getConnectionForTable($table)->select([$column], $table, $where)->fetchOne();

        return is_scalar($value) ? (string) $value : '';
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

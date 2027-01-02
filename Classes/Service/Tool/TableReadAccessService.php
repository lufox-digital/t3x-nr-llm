<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool;

use Throwable;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Shared read-access policy for the record-reading tools (ADR-042).
 *
 * Centralises three fail-closed gates so {@see Builtin\SearchRecordsTool},
 * {@see Builtin\GetPageContentTool} and {@see Builtin\ReadRecordsTool} apply
 * one consistent model instead of three copies:
 *
 * - a **sensitive-table denylist** that holds for EVERY user including
 *   admins — credentials/audit tables (`be_users`, `sys_log`, ...) have
 *   dedicated redacting tools, and the nr_llm configuration tables carry
 *   vault key references that must never egress to a provider;
 * - **closed tables** (ADR-341): a table with `ctrl.adminOnly`, and a table
 *   whose extension closes it with `ctrl.EXT.nr_llm.closedForTools`, holds for
 *   every user too, until the setting {@see self::CONFIGURATION_KEY} names it.
 *   The setting opens no table of the denylist and gives no user a right;
 * - the acting user's **`tables_select` right**, and never an `adminOnly`
 *   table for a non-admin;
 * - **closed fields**: credential-ish column names and columns of the TCA type
 *   `password` are dropped from every selected/filtered/searched field list —
 *   again for every user, because tool output egresses to the external
 *   provider. In a table that only the setting opens, columns that the form
 *   does not show as what they are stay closed as well
 *   ({@see self::isClosedField()}).
 */
final readonly class TableReadAccessService
{
    /**
     * Tables no tool may read regardless of user rights: credential and
     * audit tables (dedicated tools expose redacted views where needed).
     */
    private const SENSITIVE_TABLES = [
        'be_users',
        'be_groups',
        'fe_users',
        'fe_groups',
        'sys_log',
        'sys_history',
        'sys_refindex',
        'sys_http_report',
        'sys_lockedrecords',
        // The FAL storage `configuration` FlexForm carries remote-driver
        // credentials (S3/FTP/WebDAV keys) and the server base path; storages are
        // exposed only through the FAL tools' redacted view (ADR-049).
        'sys_file_storage',
    ];

    /**
     * Table-name prefixes treated like {@see self::SENSITIVE_TABLES} — the
     * nr_llm tables store provider endpoints and vault key references, and the
     * nr_vault tables ARE the secret store (identifiers, ACLs, ciphertext).
     */
    private const SENSITIVE_TABLE_PREFIXES = ['tx_nrllm', 'tx_nrvault'];

    /**
     * Credential-ish field-name segments whose values must never egress.
     * Matched per underscore-separated segment so `api_key` and
     * `identifier_hash` hit while `author` does not. The optional trailing
     * digit run also catches confirm-style suffixes (`token2`, `secret2`)
     * without listing each one.
     */
    private const SENSITIVE_FIELD_PATTERN
        = '/(^|_)(password|passwd|pwd|secret|token|salt|hash|credential|key|mfa|dsn|authorization|accesskey|licensekey|encryptionkey)(\d+)?($|_)/i';

    /**
     * Unambiguous credential nouns matched boundary-free, catching concatenated
     * or camelCase forms the segment pattern misses (`apikey`, `accessToken`,
     * `password2`, `clientSecret`). Only words that never legitimately appear
     * inside a non-secret column name are listed here — deliberately excluding
     * `secret`/`token` as bare substrings, which would flag `secretary`/`tokenizer`;
     * their separated forms stay covered by {@see self::SENSITIVE_FIELD_PATTERN}.
     */
    private const SENSITIVE_FIELD_SUBSTRING_PATTERN
        = '/(password|passphrase|apikey|apitoken|accesstoken|authtoken|refreshtoken|credential|privatekey|clientsecret)/i';

    /** The setting that names the closed tables the tools may read. */
    private const CONFIGURATION_KEY = 'tools.readRecords.allowedTables';

    /**
     * Column types that stay closed in a table only the setting opens:
     * `passthrough` is never shown in the form, and a `flex` value can hold a
     * password field that the column does not announce.
     */
    private const TYPES_CLOSED_IN_AN_OPENED_TABLE = ['passthrough', 'flex'];

    /**
     * @param ExtensionConfiguration|null $extensionConfiguration without it no closed table is opened
     */
    public function __construct(
        private ?ExtensionConfiguration $extensionConfiguration = null,
    ) {}

    /**
     * Whether the acting user may read rows of the given table. Fail-closed:
     * no user, unknown table, denylisted table, a closed table the setting does
     * not name, or (for non-admins) a table outside the user's `tables_select`
     * rights or flagged `adminOnly` all yield false.
     */
    public function canReadTable(?BackendUserAuthentication $user, string $table): bool
    {
        if (!$user instanceof BackendUserAuthentication || $table === '') {
            return false;
        }

        if ($this->isDenylisted($table) || $this->tableTca($table) === null) {
            return false;
        }

        if ($this->isClosedByItsTca($table) && !$this->isOpenedBySetting($table)) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        return !$this->isAdminOnly($table) && $user->check('tables_select', $table);
    }

    /**
     * Whether no tool may touch the table, for any user: a table of the
     * denylist, or one its extension closed for tools. The setting opens the
     * latter for reading only, so a writer that asks here still refuses it.
     */
    public function isSensitiveTable(string $table): bool
    {
        return $this->isDenylisted($table) || $this->isMarkedClosed($table);
    }

    /**
     * Whether the values of a column never leave the installation, for every
     * user: a credential-ish name, the TCA type `password`, and in a table that
     * only the setting opens also a hidden column, a column without TCA and the
     * types of {@see self::TYPES_CLOSED_IN_AN_OPENED_TABLE}.
     */
    public function isClosedField(string $table, string $field): bool
    {
        if ($this->isSensitiveField($field)) {
            return true;
        }

        $columns    = $this->tableTca($table)['columns'] ?? null;
        $column     = is_array($columns) ? ($columns[$field] ?? null) : null;
        $config     = is_array($column) ? ($column['config'] ?? null) : null;
        $type       = is_array($config) ? ($config['type'] ?? '') : '';
        $renderType = is_array($config) ? ($config['renderType'] ?? '') : '';
        if ($type === 'password') {
            return true;
        }

        if ($field === 'uid' || $field === 'pid' || !$this->isClosedByItsTca($table)) {
            return false;
        }

        return !is_array($config)
            || $renderType === 'hidden'
            || in_array($type, self::TYPES_CLOSED_IN_AN_OPENED_TABLE, true);
    }

    /**
     * @return array<array-key, mixed>|null null for a table without TCA
     */
    private function tableTca(string $table): ?array
    {
        $allTca = $GLOBALS['TCA'] ?? null;
        $tca    = is_array($allTca) ? ($allTca[$table] ?? null) : null;

        return is_array($tca) ? $tca : null;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function ctrlOf(string $table): array
    {
        $ctrl = $this->tableTca($table)['ctrl'] ?? null;

        return is_array($ctrl) ? $ctrl : [];
    }

    private function isClosedByItsTca(string $table): bool
    {
        return $this->isAdminOnly($table) || $this->isMarkedClosed($table);
    }

    private function isAdminOnly(string $table): bool
    {
        return (bool) ($this->ctrlOf($table)['adminOnly'] ?? false);
    }

    /**
     * `'EXT' => ['nr_llm' => ['closedForTools' => true]]` in the table's
     * `ctrl`, for a table that no tool is meant to read or write.
     */
    private function isMarkedClosed(string $table): bool
    {
        $extensions = $this->ctrlOf($table)['EXT'] ?? null;
        $own        = is_array($extensions) ? ($extensions['nr_llm'] ?? null) : null;

        return is_array($own) && (bool) ($own['closedForTools'] ?? false);
    }

    /**
     * Whether the installation names the table in {@see self::CONFIGURATION_KEY}.
     * A configuration that cannot be read opens nothing.
     */
    private function isOpenedBySetting(string $table): bool
    {
        if (!$this->extensionConfiguration instanceof ExtensionConfiguration) {
            return false;
        }

        try {
            $node = $this->extensionConfiguration->get('nr_llm');
        } catch (Throwable) {
            return false;
        }

        foreach (explode('.', self::CONFIGURATION_KEY) as $key) {
            $node = is_array($node) ? ($node[$key] ?? null) : null;
        }

        return is_string($node) && in_array($table, GeneralUtility::trimExplode(',', $node, true), true);
    }

    private function isDenylisted(string $table): bool
    {
        if (in_array($table, self::SENSITIVE_TABLES, true)) {
            return true;
        }

        foreach (self::SENSITIVE_TABLE_PREFIXES as $prefix) {
            if (str_starts_with($table, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a column name looks credential-bearing. Such fields are dropped
     * from selects, filters and search-field lists for every user.
     */
    public function isSensitiveField(string $field): bool
    {
        return preg_match(self::SENSITIVE_FIELD_PATTERN, $field) === 1
            || preg_match(self::SENSITIVE_FIELD_SUBSTRING_PATTERN, $field) === 1;
    }

    /**
     * Drop sensitive names from a field list (see {@see isSensitiveField()}).
     *
     * @param list<string> $fields
     *
     * @return list<string>
     */
    public function filterSensitiveFields(array $fields): array
    {
        return array_values(array_filter(
            $fields,
            fn (string $field): bool => !$this->isSensitiveField($field),
        ));
    }
}

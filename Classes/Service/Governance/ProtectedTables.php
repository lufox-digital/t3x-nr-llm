<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Governance;

/**
 * What no reader of records serves, for any user: the fixed list of tables and
 * the columns that hold passwords (ADR-341).
 *
 * The read tools ({@see \Netresearch\NrLlm\Service\Tool\TableReadAccessService})
 * and the table input of a task
 * ({@see \Netresearch\NrLlm\Service\Task\RecordTableReader}) share it. It is
 * about tables, so it stands outside the tool module.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class ProtectedTables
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
     * Whether the table is on the fixed list, which no setting opens.
     */
    public function isProtected(string $table): bool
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
     * Whether the column holds passwords: one of the TCA type `password`, or
     * the one named in `ctrl.transOrigDiffSourceField`, where the DataHandler
     * stores the values of every field of the original record. The name is
     * compared without case, as a database does.
     */
    public function holdsPasswords(string $table, string $field): bool
    {
        $ctrl       = $this->tableTca($table)['ctrl'] ?? null;
        $diffSource = is_array($ctrl) ? ($ctrl['transOrigDiffSourceField'] ?? null) : null;
        if (is_string($diffSource) && strcasecmp($diffSource, $field) === 0) {
            return true;
        }

        $columns = $this->tableTca($table)['columns'] ?? null;
        foreach (is_array($columns) ? array_keys($columns) : [] as $name) {
            if (strcasecmp((string) $name, $field) === 0 && ($this->columnConfig($table, (string) $name)['type'] ?? '') === 'password') {
                return true;
            }
        }

        return false;
    }

    /**
     * The `config` of a column.
     *
     * @return array<array-key, mixed>|null null for a column without TCA
     */
    public function columnConfig(string $table, string $field): ?array
    {
        $columns = $this->tableTca($table)['columns'] ?? null;
        $column  = is_array($columns) ? ($columns[$field] ?? null) : null;
        $config  = is_array($column) ? ($column['config'] ?? null) : null;

        return is_array($config) ? $config : null;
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
}

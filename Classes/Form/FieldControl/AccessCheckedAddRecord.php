<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Form\FieldControl;

use TYPO3\CMS\Backend\Form\FieldControl\AddRecord;
use TYPO3\CMS\Backend\Routing\UriBuilder;

/**
 * Core's "create new" control next to a record select, rendered only when
 * the user may create a record of that table on the target page (ADR-255).
 *
 * Registered as renderType `nrllmAddRecord`.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final class AccessCheckedAddRecord extends AddRecord
{
    public function __construct(
        UriBuilder $uriBuilder,
        private readonly RecordControlAccess $access,
    ) {
        parent::__construct($uriBuilder);
    }

    /**
     * @return array<string, mixed>
     */
    public function render(): array
    {
        $options = ForeignTable::options($this->data, 'fieldControlOptions');
        $table   = ForeignTable::of($this->data, $options);
        if ($table === '') {
            return [];
        }

        if (!$this->access->mayCreate($table, (int) $this->resolvePid($options, $table))) {
            return [];
        }

        /** @var array<string, mixed> $result */
        $result = AccessibleName::add(parent::render());

        return $result;
    }

    /**
     * The page the new record is created on, for the access check and for the
     * link core builds in parent::render().
     *
     * TYPO3 13.4 and 14.3 before 14.3.14 return a marker such as
     * ###PAGE_TSCONFIG_ID### unresolved and leave it to the add wizard, and
     * later versions still do so for some markers. This resolves them to the
     * page the wizard would open; a marker without a value is the root level.
     *
     * @param array<array-key, mixed> $options
     */
    protected function resolvePid(array $options, string $table): string
    {
        $pid = parent::resolvePid($options, $table);
        if (!str_starts_with($pid, '###') || !str_ends_with($pid, '###')) {
            return $pid;
        }

        $marker = substr($pid, 3, -3);
        $value  = match (true) {
            str_starts_with($marker, 'PAGE_TSCONFIG_') => $this->fieldTsConfig()[$marker] ?? 0,
            $marker === 'CURRENT_PID'                  => $this->data['effectivePid'] ?? 0,
            $marker === 'THIS_UID'                     => is_array($this->data['databaseRow'] ?? null) ? $this->data['databaseRow']['uid'] ?? 0 : 0,
            default                                    => 0,
        };

        return (string) (is_scalar($value) ? (int) $value : 0);
    }

    /**
     * Page TSconfig TCEFORM.[table].[field] of the field the control belongs to.
     *
     * @return array<array-key, mixed>
     */
    private function fieldTsConfig(): array
    {
        $config = $this->data['pageTsConfig'] ?? null;
        foreach (['TCEFORM', $this->data['tableName'] ?? '', $this->data['fieldName'] ?? ''] as $key) {
            $config = is_array($config) && is_string($key) ? $config[$key . '.'] ?? null : null;
        }

        return is_array($config) ? $config : [];
    }
}

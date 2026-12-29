<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Hook;

use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\SysLog\Action\Database as SystemLogDatabaseAction;
use TYPO3\CMS\Core\SysLog\Error as SystemLogErrorClassification;
use TYPO3\CMS\Core\Utility\MathUtility;

/**
 * Refuses a new record that would lose the value of a field the user may not
 * set (ADR-169 section 4).
 *
 * The DataHandler leaves out each exclude field that the user holds no grant
 * for, and each field that only administrators see. An update keeps the stored
 * value then, but a new record gets the default, and the default of a limit is
 * "no limit". So a copy by such a user would be less restricted than its
 * source. A page copy creates its records the same way, so the hook runs where
 * every new record passes. It covers the tables that a user who is no
 * administrator may manage (ADR-169 section 2).
 *
 * The backend form does not send a field that it does not show, so a new
 * record from the form is not affected, unless a link prefills such a field
 * (``defVals``).
 *
 * Limits: the hook compares with the TCA default, so a copy is also refused
 * when a ``TCAdefaults`` line would restore the value. An import (EXT:impexp)
 * stores relations in a second step, so the hook does not see the allowed
 * groups of an imported configuration.
 *
 * Registered under `processDatamapClass` in `ext_localconf.php`. A public
 * service, so the DataHandler's makeInstance() gets the container-built
 * instance with its schema factory.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class RestrictedFieldsOnCopyHook
{
    private const TABLES = ['tx_nrllm_configuration', 'tx_nrllm_promptsnippet', 'tx_nrllm_task'];

    /**
     * Fields a copy may lose, because the copy is stricter without them: a
     * snippet without the digest is not marked for a caller's system message.
     */
    private const SAFE_TO_LOSE = ['caller_system_digest'];

    public function __construct(
        private TcaSchemaFactory $tcaSchemaFactory,
    ) {}

    /**
     * @param array<string, mixed>|null $incomingFieldArray set to null, the DataHandler skips the record
     * @param int|string                $id                 record uid, or a "NEW..." placeholder for new records
     */
    public function processDatamap_preProcessFieldArray(
        ?array &$incomingFieldArray,
        string $table,
        int|string $id,
        DataHandler $dataHandler,
    ): void {
        if ($incomingFieldArray === null
            || !in_array($table, self::TABLES, true)
            || MathUtility::canBeInterpretedAsInteger($id)
        ) {
            return;
        }

        $lost = $this->fieldsThatWouldLoseTheirValue($incomingFieldArray, $table, $dataHandler);
        if ($lost === []) {
            return;
        }

        $incomingFieldArray = null;
        $dataHandler->log(
            $table,
            0,
            SystemLogDatabaseAction::INSERT,
            null,
            SystemLogErrorClassification::USER_ERROR,
            sprintf('The record was not created. It has values in these fields, and your groups may not set them: %s.', implode(', ', $lost)),
        );
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return list<string>
     */
    private function fieldsThatWouldLoseTheirValue(array $values, string $table, DataHandler $dataHandler): array
    {
        $schema = $this->tcaSchemaFactory->get($table);
        $lost   = [];
        foreach ($values as $name => $value) {
            if (!$schema->hasField($name) || in_array($name, self::SAFE_TO_LOSE, true)) {
                continue;
            }

            $field   = $schema->getField($name);
            $dropped = ($field->getDisplayConditions() === 'HIDE_FOR_NON_ADMINS' && !$dataHandler->BE_USER->isAdmin())
                || ($field->supportsAccessControl() && !$dataHandler->BE_USER->check('non_exclude_fields', $table . ':' . $name));
            if ($dropped && $this->normalized($value) !== $this->normalized($field->getConfiguration()['default'] ?? null)) {
                $lost[] = $name;
            }
        }

        return $lost;
    }

    /**
     * The database returns "0.00" where the TCA default is 0.0, and an empty
     * relation as an empty string.
     */
    private function normalized(mixed $value): string
    {
        $text = match (true) {
            is_array($value)  => implode(',', array_filter($value, is_scalar(...))),
            is_scalar($value) => (string) $value,
            default           => '',
        };
        if (is_numeric($text)) {
            return (string) (float) $text;
        }

        return $text !== '' ? $text : '0';
    }
}

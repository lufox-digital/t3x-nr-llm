<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Domain\ValueObject;

use JsonException;

/**
 * The versions a run stored in the proposal workspace, as its `proposal`
 * column keeps them (ADR-327): where they are, keyed digests of them and the
 * names of the columns these cover, never a text of the proposal.
 *
 * Without versions it is the note a store writes before the first version, so
 * a store that was cut off can be cleaned up.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class StoredProposal
{
    /**
     * @param list<array{string, int, int, string}> $versions   table, uid of the version, uid of its live row, digest of the version; the record's own first
     * @param string                                $liveDigest of the live rows under them
     * @param array<string, list<string>>           $columns    the columns of each table that the digests cover
     * @param string                                $key        a digest that depends on the encryption key alone
     */
    public function __construct(
        public int $workspace,
        public string $table,
        public int $uid,
        public int $page,
        public array $versions = [],
        public string $liveDigest = '',
        public array $columns = [],
        public string $key = '',
    ) {}

    public function toJson(): string
    {
        return json_encode(get_object_vars($this), JSON_THROW_ON_ERROR);
    }

    /**
     * Null for a value this class did not write.
     */
    public static function fromJson(string $json): ?self
    {
        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($data)
            || !is_int($workspace = $data['workspace'] ?? null) || $workspace < 1
            || !is_string($table = $data['table'] ?? null)
            || !is_int($uid = $data['uid'] ?? null)
            || !is_int($page = $data['page'] ?? null)
            || !is_array($rows = $data['versions'] ?? null)
            || !is_string($liveDigest = $data['liveDigest'] ?? null)
            || !is_array($data['columns'] ?? null)
            || !is_string($key = $data['key'] ?? null)
        ) {
            return null;
        }

        $versions = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row[0] ?? null) || !is_int($row[1] ?? null) || !is_int($row[2] ?? null) || !is_string($row[3] ?? null)) {
                return null;
            }

            $versions[] = [$row[0], $row[1], $row[2], $row[3]];
        }

        $columns = [];
        foreach ($data['columns'] as $of => $names) {
            if (!is_string($of) || !is_array($names)) {
                return null;
            }

            $columns[$of] = array_values(array_filter($names, is_string(...)));
        }

        return new self($workspace, $table, $uid, $page, $versions, $liveDigest, $columns, $key);
    }
}

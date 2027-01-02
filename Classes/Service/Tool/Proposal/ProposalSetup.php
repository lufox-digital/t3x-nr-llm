<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Proposal;

use Netresearch\NrLlm\Domain\Enum\ProposalRefusal;
use Netresearch\NrLlm\Utility\SafeCastTrait;

/**
 * Tells an administrator in the Tools module whether the setting
 * `tools.proposalWorkspace` works, and what to do when it does not (ADR-327).
 *
 * It asks the store itself, so the module and the card cannot disagree.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class ProposalSetup
{
    use SafeCastTrait;

    public const LABELS = 'LLL:EXT:nr_llm/Resources/Private/Language/locallang_mod_tool.xlf:';

    /** Core's option "Restrict publishing to workspace owners". */
    private const ONLY_OWNERS_PUBLISH = 2;

    public function __construct(
        private ProposalWorkspace $workspace,
        private ProposalStore $store,
        private ProposalRows $rows,
    ) {}

    /**
     * Null while the preview is switched off.
     *
     * @return array{works: bool, sentences: non-empty-list<array{key: string, value: string}>}|null the keys belong to {@see self::LABELS}
     */
    public function state(): ?array
    {
        $value = $this->workspace->value();
        $uid   = $this->workspace->uid();
        if ($uid === 0) {
            return trim($value, '0') === '' ? null : self::broken('noNumber', $value);
        }

        $missing = $this->store->missingSetup($uid);
        $record  = isset($this->rows->tca()['sys_workspace']) ? ($this->rows->rows('sys_workspace', [$uid])[$uid] ?? []) : [];
        $title   = self::toStr($record['title'] ?? '') ?: $value;

        return match ($missing) {
            null                           => ['works' => true, 'sentences' => [self::sentence('works', $title), ...self::limits($record)]],
            ProposalRefusal::COLUMN        => self::broken('noColumn'),
            ProposalRefusal::PUBLISH_STAGE => self::broken('publishStage', $title),
            default                        => isset($this->rows->tca()['sys_workspace']) ? self::broken('noWorkspace', $value) : self::broken('noExtension'),
        };
    }

    /**
     * Who gets no preview although the workspace is set up.
     *
     * @param array<string, mixed> $record
     *
     * @return list<array{key: string, value: string}>
     */
    private static function limits(array $record): array
    {
        return match (true) {
            self::toStr($record['members'] ?? '') === '' && self::toStr($record['adminusers'] ?? '') === ''                                 => [self::sentence('nobody')],
            self::toInt($record['custom_stages'] ?? 0) > 0, (self::toInt($record['publish_access'] ?? 0) & self::ONLY_OWNERS_PUBLISH) !== 0 => [self::sentence('ownersOnly')],
            default                                                                                                                         => [],
        };
    }

    /**
     * @return array{works: false, sentences: non-empty-list<array{key: string, value: string}>}
     */
    private static function broken(string $key, string $value = ''): array
    {
        return ['works' => false, 'sentences' => [self::sentence($key, $value)]];
    }

    /**
     * @return array{key: string, value: string}
     */
    private static function sentence(string $key, string $value = ''): array
    {
        return ['key' => 'proposal.' . $key, 'value' => $value];
    }
}

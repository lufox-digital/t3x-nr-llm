<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Proposal;

use Netresearch\NrLlm\Domain\Enum\ProposalRefusal;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Domain\ValueObject\ToolCall;
use Netresearch\NrLlm\Service\Tool\ToolInterface;

/**
 * Keeps a proposed change as versions of a workspace (ADR-327).
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
interface ProposalStoreInterface
{
    /**
     * Run the call once in the proposal workspace and note the versions on the
     * run. Null when the proposal is stored; otherwise the reason, and then
     * neither a version nor a note is left.
     *
     * The caller decides whether the run may have a stored proposal at all.
     */
    public function store(int $runUid, ToolCall $call, ToolInterface $tool, AiActorContext $actor, int $workspace): ?ProposalRefusal;

    /**
     * Discard what the run stored and clear its column. True when nothing of
     * this run is left to do; versions a person changed since are theirs, so
     * they stay and only the column is cleared. Never throws: a decision
     * stands also when discarding fails.
     *
     * @param bool $asAdministrator whether core's command line user may do it when the run's own user cannot
     */
    public function discard(int $runUid, bool $asAdministrator = false): bool;
}

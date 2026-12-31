<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Proposal;

use Netresearch\NrLlm\Domain\Enum\ProposalRefusal;
use Netresearch\NrLlm\Domain\ValueObject\ToolCall;
use Netresearch\NrLlm\Domain\ValueObject\ToolResult;

/**
 * Publishes a stored proposal instead of running its call again (ADR-327).
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
interface ProposalPublisherInterface
{
    /**
     * Why the stored proposal is not what was shown any more, or null when it
     * is. Asked before anything of an approved turn runs.
     */
    public function lost(int $runUid): ?ProposalRefusal;

    /**
     * Make exactly the stored versions live, or nothing. The result stands for
     * the result of the call.
     */
    public function publish(int $runUid, ToolCall $call): ToolResult;
}

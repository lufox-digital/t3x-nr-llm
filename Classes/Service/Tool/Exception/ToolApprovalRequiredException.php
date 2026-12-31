<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Exception;

use Closure;
use Netresearch\NrLlm\Domain\ValueObject\SuspendedRunState;
use Netresearch\NrLlm\Exception\RuntimeException;

/**
 * Thrown by {@see \Netresearch\NrLlm\Service\Tool\ToolLoopService::runLoop()}
 * when the model calls a tool that requires human approval (ADR-084).
 *
 * It is a control-flow signal, not a failure: it propagates out of the loop
 * (the loop's only catch is for {@see \Netresearch\NrLlm\Exception\BudgetExceededException})
 * carrying the {@see SuspendedRunState} the caller persists to suspend the run.
 * The caller MUST catch this before any generic `catch (Throwable)` so a
 * suspension is not mistaken for a failed run.
 */
final class ToolApprovalRequiredException extends RuntimeException
{
    /**
     * @param (Closure(int): bool)|null $gate whether the pending call at this index would run now, asked of the gates
     *                                        a decided call passes (ADR-327). It throws like they do. Null when nobody
     *                                        can ask them
     */
    public function __construct(
        public readonly SuspendedRunState $state,
        public readonly ?Closure $gate = null,
    ) {
        parent::__construct('Tool loop suspended: a called tool requires human approval.', 1784600100);
    }

    /**
     * Named constructor — thrown via this factory (not `throw new`) so the code
     * is fixed inside the constructor rather than appended at each throw site.
     *
     * @param (Closure(int): bool)|null $gate
     */
    public static function fromState(SuspendedRunState $state, ?Closure $gate = null): self
    {
        return new self($state, $gate);
    }
}

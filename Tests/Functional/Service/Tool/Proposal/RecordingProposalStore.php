<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool\Proposal;

use Closure;
use Netresearch\NrLlm\Domain\Enum\ProposalRefusal;
use Netresearch\NrLlm\Domain\ValueObject\AiActorContext;
use Netresearch\NrLlm\Domain\ValueObject\ToolCall;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalStoreInterface;
use Netresearch\NrLlm\Service\Tool\ToolInterface;

/**
 * The real store, with every call of it noted before it is made.
 */
final class RecordingProposalStore implements ProposalStoreInterface
{
    /** @var list<string> */
    public array $calls = [];

    public bool $cannotDiscard = false;

    /** @var (Closure(int): void)|null */
    public ?Closure $afterStoring = null;

    /** @var (Closure(): void)|null */
    public ?Closure $beforeDiscarding = null;

    public function __construct(private readonly ProposalStoreInterface $store) {}

    public function store(int $runUid, ToolCall $call, ToolInterface $tool, AiActorContext $actor, int $workspace): ?ProposalRefusal
    {
        $this->calls[] = 'store';
        $refusal       = $this->store->store($runUid, $call, $tool, $actor, $workspace);
        if ($this->afterStoring instanceof Closure) {
            ($this->afterStoring)($runUid);
        }

        return $refusal;
    }

    public function discard(int $runUid, bool $asAdministrator = false): bool
    {
        $this->calls[] = 'discard';
        if ($this->beforeDiscarding instanceof Closure) {
            ($this->beforeDiscarding)();
        }

        return !$this->cannotDiscard && $this->store->discard($runUid, $asAdministrator);
    }
}

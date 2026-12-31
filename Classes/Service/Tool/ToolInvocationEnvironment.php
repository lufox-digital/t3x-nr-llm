<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool;

use Closure;
use Netresearch\NrLlm\Domain\Model\LlmConfiguration;
use Netresearch\NrLlm\Domain\ValueObject\SkillToolAllowList;
use Netresearch\NrLlm\Domain\ValueObject\ToolResult;

/**
 * @internal run-local invocation context and policy collaborators; never persisted
 */
final readonly class ToolInvocationEnvironment
{
    public function __construct(
        public LlmConfiguration $configuration,
        public SkillToolAllowList $skillAllowList,
        public ToolExecutionContext $execution,
        public ?RunTrace $trace,
        /** @var (Closure(): ToolResult)|null makes the stored change of the call live, instead of running its tool (ADR-327) */
        public ?Closure $publish = null,
    ) {}
}

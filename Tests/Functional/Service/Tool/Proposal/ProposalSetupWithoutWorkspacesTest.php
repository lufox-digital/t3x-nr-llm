<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool\Proposal;

use Netresearch\NrLlm\Service\Tool\Proposal\ProposalSetup;
use Netresearch\NrLlm\Tests\Functional\AbstractFunctionalTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

/**
 * An installation without the system extension for workspaces (ADR-327).
 */
#[CoversClass(ProposalSetup::class)]
final class ProposalSetupWithoutWorkspacesTest extends AbstractFunctionalTestCase
{
    #[Test]
    public function theModuleNamesTheMissingExtension(): void
    {
        $this->getService(ExtensionConfiguration::class)->set('nr_llm', ['tools' => ['proposalWorkspace' => 1]]);

        self::assertSame(['works' => false, 'sentences' => [['key' => 'proposal.noExtension', 'value' => '']]], $this->getService(ProposalSetup::class)->state());
    }
}

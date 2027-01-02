<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Configuration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The settings form offers the workspace for proposals (ADR-327): off by
 * default, and with the one risk an administrator has to know beforehand.
 */
#[CoversNothing]
final class ProposalWorkspaceSettingTest extends TestCase
{
    #[Test]
    public function theFormOffersItSwitchedOffAndNamesTheRisk(): void
    {
        $template = file_get_contents(dirname(__DIR__, 3) . '/ext_conf_template.txt');
        self::assertIsString($template);

        self::assertSame(1, preg_match('/^# cat=tools; type=int\+; label=Workspace for proposals: (.+)\ntools\.proposalWorkspace = 0$/m', $template, $setting));
        self::assertStringContainsString('before the approval', $setting[1]);
        self::assertStringNotContainsString(';', $setting[1], 'TYPO3 cuts the text there.');
    }
}

<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

use Netresearch\NrLlm\Service\Tool\Proposal\ProposalPreviewAccess;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalWorkspace;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Http\ServerRequest;

/*
 * A page whose plugin prints and ends the request. PHP's own web server runs
 * this file for ProposalPreviewExitTest; the path names the workspace shown.
 */
require_once (string) getenv('AUTOLOAD');

$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nr_llm'] = ['tools' => ['proposalWorkspace' => 1]];

$context = new Context();
$context->setAspect('workspace', new WorkspaceAspect(array_search($_SERVER['REQUEST_URI'], ['/0', '/1', '/2'], true) ?: 0));
$unused = static fn (): never => throw new LogicException('Only the preview address needs this.', 1799990030);

(new ProposalPreviewAccess($context, new ProposalWorkspace(new ExtensionConfiguration(), $context), $unused, $unused))->process(
    new ServerRequest('http://localhost/'),
    new class implements RequestHandlerInterface {
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            echo 'printed';
            exit();
        }
    },
);

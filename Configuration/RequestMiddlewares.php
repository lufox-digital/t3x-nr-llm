<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

use Netresearch\NrLlm\Middleware\McpOAuthCallbackBounce;
use Netresearch\NrLlm\Service\Agent\A2a\Server\A2aServerMiddleware;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalPreviewAccess;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalPreviewHeaders;

return [
    'frontend' => [
        // Spec 051 A2A-SV1: the A2A endpoint and agent card below a site's
        // configured base URL. Before the site is resolved, so an A2A request
        // never reaches page resolution. TYPO3's maintenance mode runs after
        // the site and therefore does not close it; a2a.server.enabled does.
        'netresearch/nr-llm/a2a-server' => [
            'target' => A2aServerMiddleware::class,
            'after'  => [
                'typo3/cms-core/normalized-params-attribute',
            ],
            'before' => [
                'typo3/cms-frontend/site',
            ],
        ],
        // ADR-327: around everything that writes a cache header or a content
        // security policy, so these stand last.
        'netresearch/nr-llm/proposal-preview-headers' => [
            'target' => ProposalPreviewHeaders::class,
            'after'  => [
                'typo3/cms-core/normalized-params-attribute',
            ],
            'before' => [
                'typo3/cms-frontend/eid',
                'typo3/cms-frontend/site',
                'typo3/cms-frontend/backend-user-authentication',
                'typo3/cms-frontend/content-length-headers',
            ],
        ],
        // ADR-327: after a preview link of TYPO3 put its own user in place, and
        // before anything reads the page or the workspace.
        'netresearch/nr-llm/proposal-preview-access' => [
            'target' => ProposalPreviewAccess::class,
            'after'  => [
                'typo3/cms-frontend/site',
                'typo3/cms-frontend/backend-user-authentication',
                'typo3/cms-workspaces/preview',
            ],
            'before' => [
                'typo3/cms-frontend/authentication',
                'typo3/cms-frontend/preview-simulator',
                'typo3/cms-frontend/page-resolver',
            ],
        ],
    ],
    'backend' => [
        // ADR-259: before authentication, because the request it handles is
        // the one that arrives without the backend session cookie; after
        // routing, because it acts on one route only.
        'netresearch/nr-llm/mcp-oauth-callback-bounce' => [
            'target' => McpOAuthCallbackBounce::class,
            'after'  => [
                'typo3/cms-backend/backend-routing',
            ],
            'before' => [
                'typo3/cms-backend/authentication',
            ],
        ],
    ],
];

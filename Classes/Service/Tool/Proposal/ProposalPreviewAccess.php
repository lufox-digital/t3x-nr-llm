<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Proposal;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\UserAspect;
use TYPO3\CMS\Core\Context\WorkspaceAspect;

/**
 * The preview address of a stored proposal (ADR-327): shows the page in the
 * proposal workspace for this one request, to a person who may see it now.
 * Everybody else gets one page that says how to get there and not why it is
 * refused. It is answered here, so no error page of the site replaces it.
 *
 * @internal
 */
final readonly class ProposalPreviewAccess implements MiddlewareInterface
{
    /**
     * Both are built for this address only, never for the page view of a visitor.
     *
     * @param Closure(): ProposalPreview        $preview
     * @param Closure(): ProposalPreviewRefusal $refusal
     */
    public function __construct(
        private Context $context,
        private ProposalWorkspace $workspace,
        #[AutowireServiceClosure(ProposalPreview::class)]
        private Closure $preview,
        #[AutowireServiceClosure(ProposalPreviewRefusal::class)]
        private Closure $refusal,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $query = $request->getQueryParams();
        if (!array_key_exists(ProposalPreview::PARAMETER, $query)) {
            return $this->show($request, $handler);
        }

        $run       = $query[ProposalPreview::PARAMETER];
        $user      = $GLOBALS['BE_USER'] ?? null;
        $workspace = is_string($run) && $user instanceof BackendUserAuthentication ? ($this->preview)()->workspaceFor($run, $user) : 0;
        if ($workspace < 1 || !$user instanceof BackendUserAuthentication || !$user->setTemporaryWorkspace($workspace)) {
            return ($this->refusal)()->answer($request);
        }

        $this->context->setAspect('backend.user', new UserAspect($user));
        $this->context->setAspect('workspace', new WorkspaceAspect($workspace));
        $this->context->setAspect(ProposalWorkspace::ASPECT, new WorkspaceAspect($workspace));

        // The page is the one without the parameter, so it needs no cHash.
        unset($query[ProposalPreview::PARAMETER]);

        return $this->show($request
            ->withQueryParams($query)
            ->withUri($request->getUri()->withQuery(http_build_query($query))), $handler);
    }

    /**
     * From here on it is known which workspace the page shows, also for a member
     * at work and for a preview link of TYPO3.
     */
    private function show(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($this->workspace->isShown()) {
            ProposalPreviewHeaders::sendAhead();
        }

        return $handler->handle($request);
    }
}

<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Proposal;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\ImmediateResponseException;

/**
 * The headers of every page that shows the proposal workspace (ADR-327), and of
 * every answer of the preview address.
 *
 * A template of the site can print a text of the proposal raw, and the page
 * opens in the browser that holds the backend session of the approver. So the
 * browser gives the page an origin of its own, runs no script in it and loads
 * nothing from another host. No cache keeps the answer.
 *
 * It stands around the authentication of the backend user, which writes cache
 * headers of its own for a signed-in user.
 *
 * @internal
 */
final readonly class ProposalPreviewHeaders implements MiddlewareInterface
{
    public const POLICY = "sandbox; default-src 'self' 'unsafe-inline' data:";

    public function __construct(
        private ProposalWorkspace $workspace,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $past = null;
        try {
            $response = $handler->handle($request);
        } catch (ImmediateResponseException $past) {
            // An answer that goes past all middlewares, for example of a plugin.
            $response = $past->getResponse();
        }

        if (!array_key_exists(ProposalPreview::PARAMETER, $request->getQueryParams()) && !$this->workspace->isShown()) {
            return $past instanceof ImmediateResponseException ? throw $past : $response;
        }

        foreach (['Expires', 'Last-Modified', 'Pragma', 'ETag'] as $header) {
            $response = $response->withoutHeader($header);
        }

        return $response
            ->withHeader('Cache-Control', 'no-store')
            // Beside a policy of the site: the browser applies both.
            ->withAddedHeader('Content-Security-Policy', self::POLICY);
    }

    /**
     * For a plugin that prints and ends the request itself, so there is no
     * answer to change. Every other answer replaces these two with its own.
     */
    public static function sendAhead(): void
    {
        if (!headers_sent()) {
            header('Cache-Control: no-store');
            header('Content-Security-Policy: ' . self::POLICY);
        }
    }
}

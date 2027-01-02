<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Middleware;

use ArrayObject;
use Closure;
use Netresearch\NrLlm\Middleware\McpOAuthCallbackBounce;
use Netresearch\NrLlm\Service\Agent\A2a\Client\A2aClientPushSettings;
use Netresearch\NrLlm\Service\Agent\A2a\Client\A2aPushReceiver;
use Netresearch\NrLlm\Service\Agent\A2a\File\A2aFileSettings;
use Netresearch\NrLlm\Service\Agent\A2a\Server\A2aAgentCardBuilder;
use Netresearch\NrLlm\Service\Agent\A2a\Server\A2aFileDownload;
use Netresearch\NrLlm\Service\Agent\A2a\Server\A2aRpcServer;
use Netresearch\NrLlm\Service\Agent\A2a\Server\A2aServerMiddleware;
use Netresearch\NrLlm\Service\Agent\A2a\Server\A2aServerSettings;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalPreviewAccess;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalPreviewHeaders;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalWorkspace;
use Netresearch\NrLlm\Tests\Functional\AbstractFunctionalTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionObject;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Container;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * TYPO3 instantiates every registered middleware on every request of its
 * stack, so what a middleware of this extension takes by constructor is
 * built on every page view, used or not. This reads what the real container
 * built. Included files would not do: another test in the same process may
 * have loaded the classes before.
 */
#[CoversClass(A2aServerMiddleware::class)]
#[CoversClass(McpOAuthCallbackBounce::class)]
#[CoversClass(ProposalPreviewAccess::class)]
#[CoversClass(ProposalPreviewHeaders::class)]
final class RequestMiddlewareInstantiationTest extends AbstractFunctionalTestCase
{
    /**
     * What a request the extension does not answer may instantiate: the
     * objects a middleware takes by constructor, and any class of this
     * extension those bring along.
     */
    private const ALLOWED = [
        A2aServerMiddleware::class => [
            A2aClientPushSettings::class,
            A2aFileSettings::class,
            A2aServerMiddleware::class,
            A2aServerSettings::class,
            ExtensionConfiguration::class,
            SiteFinder::class,
        ],
        McpOAuthCallbackBounce::class => [
            McpOAuthCallbackBounce::class,
        ],
        ProposalPreviewAccess::class => [
            ConnectionPool::class,
            Context::class,
            ProposalPreviewAccess::class,
            ProposalWorkspace::class,
            ExtensionConfiguration::class,
        ],
        ProposalPreviewHeaders::class => [
            ConnectionPool::class,
            Context::class,
            ExtensionConfiguration::class,
            ProposalPreviewHeaders::class,
            ProposalWorkspace::class,
        ],
    ];

    #[Test]
    public function aRequestTheExtensionDoesNotAnswerInstantiatesOnlyTheMiddlewareAndItsSettings(): void
    {
        $targets = $this->registeredMiddlewares();
        self::assertEqualsCanonicalizing(array_keys(self::ALLOWED), $targets, 'a new middleware needs its own entry in ALLOWED');

        foreach ($targets as $target) {
            $before     = $this->sharedServices();
            $middleware = $this->get($target);
            self::assertInstanceOf(MiddlewareInterface::class, $middleware);

            $request  = new ServerRequest('https://site.example.org/a2a', 'POST', 'php://temp', [], ['HTTP_HOST' => 'site.example.org', 'HTTPS' => 'on', 'REMOTE_ADDR' => '203.0.113.5']);
            $response = $middleware->process($request->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request)), $this->passThrough());
            self::assertSame(204, $response->getStatusCode(), $target . ' passes the request on');

            // The properties show a service that something else had built
            // before; the container shows one that was fetched on demand.
            $built = array_unique([...$this->objectsHeldBy($middleware), ...array_diff($this->sharedServices(), $before)]);
            self::assertSame([], array_values(array_diff($built, self::ALLOWED[$target])), $target);
        }
    }

    #[Test]
    public function theContainerHandsTheA2aMiddlewareAFactoryForEachServiceItFetchesOnDemand(): void
    {
        $middleware = $this->getService(A2aServerMiddleware::class);

        foreach (['cards' => A2aAgentCardBuilder::class, 'rpc' => A2aRpcServer::class, 'pushReceiver' => A2aPushReceiver::class, 'download' => A2aFileDownload::class] as $property => $class) {
            $factory = (new ReflectionProperty($middleware, $property))->getValue($middleware);
            self::assertInstanceOf(Closure::class, $factory, $property);
            self::assertInstanceOf($class, $factory(), $property);
        }
    }

    /**
     * The middlewares of this extension in TYPO3's merged registration.
     *
     * @return list<string>
     */
    private function registeredMiddlewares(): array
    {
        $stacks = $this->get('middlewares');
        self::assertInstanceOf(ArrayObject::class, $stacks);

        $targets = [];
        foreach ($stacks as $stack) {
            self::assertIsArray($stack);
            foreach (array_column($stack, 'target') as $target) {
                self::assertIsString($target);
                if (str_starts_with($target, 'Netresearch\\NrLlm\\')) {
                    $targets[] = $target;
                }
            }
        }

        return $targets;
    }

    /**
     * The classes of this extension's services the container holds.
     *
     * @return list<string>
     */
    private function sharedServices(): array
    {
        $container = $this->getContainer();
        self::assertInstanceOf(Container::class, $container);

        $classes = [];
        foreach (['services', 'privates'] as $property) {
            $services = (new ReflectionProperty(Container::class, $property))->getValue($container);
            self::assertIsArray($services);
            foreach ($services as $service) {
                if (is_object($service) && $this->isOurs($service)) {
                    $classes[] = $service::class;
                }
            }
        }

        return $classes;
    }

    /**
     * The class of the object, of each object in its properties, and of every
     * object of this extension reachable from there. A closure is a service
     * not built yet and does not count.
     *
     * @return list<string>
     */
    private function objectsHeldBy(object $root): array
    {
        $seen  = [];
        $queue = [$root];
        while ($queue !== []) {
            $object = array_pop($queue);
            if (isset($seen[spl_object_id($object)])) {
                continue;
            }

            $seen[spl_object_id($object)] = $object::class;
            if ($this->isOurs($object)) {
                array_push($queue, ...$this->objectsInPropertiesOf($object));
            }
        }

        return array_values($seen);
    }

    /**
     * @return list<object>
     */
    private function objectsInPropertiesOf(object $object): array
    {
        $values = [];
        foreach ((new ReflectionObject($object))->getProperties() as $property) {
            if (!$property->isStatic() && $property->isInitialized($object)) {
                $value  = $property->getValue($object);
                $values = [...$values, ...array_values(is_array($value) ? $value : [$value])];
            }
        }

        return array_values(array_filter($values, static fn (mixed $value): bool => is_object($value) && !$value instanceof Closure));
    }

    private function isOurs(object $object): bool
    {
        return str_starts_with($object::class, 'Netresearch\\NrLlm\\') && !str_starts_with($object::class, 'Netresearch\\NrLlm\\Tests\\');
    }

    private function passThrough(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response('php://temp', 204);
            }
        };
    }
}

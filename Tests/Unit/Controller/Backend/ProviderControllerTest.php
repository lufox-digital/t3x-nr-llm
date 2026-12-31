<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Controller\Backend;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Netresearch\NrLlm\Controller\Backend\ProviderController;
use Netresearch\NrLlm\Domain\Model\AdapterType;
use Netresearch\NrLlm\Domain\Model\Provider;
use Netresearch\NrLlm\Domain\Repository\ProviderRepository;
use Netresearch\NrLlm\Provider\ProviderAdapterRegistry;
use Netresearch\NrLlm\Provider\ProviderAdapterRegistryInterface;
use Netresearch\NrVault\Http\SecureHttpClientFactory;
use Netresearch\NrVault\Http\VaultHttpClientInterface;
use Netresearch\NrVault\Service\VaultServiceInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use RuntimeException;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;

/**
 * Unit tests for ProviderController AJAX actions.
 *
 * Tests the PSR-7 AJAX handlers directly without Extbase initialization.
 * Uses reflection to create controller with only the required dependencies.
 */
#[AllowMockObjectsWithoutExpectations]
final class ProviderControllerTest extends TestCase
{
    private ProviderRepository&MockObject $providerRepository;

    private PersistenceManagerInterface&MockObject $persistenceManager;

    private ProviderAdapterRegistryInterface&MockObject $providerAdapterRegistry;

    private ProviderController $subject;

    private mixed $previousBeUser;

    protected function setUp(): void
    {
        parent::setUp();

        // The AJAX actions are guarded by RequiresBackendAdminTrait (ADR-037);
        // provide an admin backend user so these tests reach the action body.
        $this->previousBeUser = $GLOBALS['BE_USER'] ?? null;
        $backendUser          = new BackendUserAuthentication();
        $backendUser->user    = ['uid' => 1, 'admin' => 1];
        $GLOBALS['BE_USER']   = $backendUser;

        $this->providerRepository      = $this->createMock(ProviderRepository::class);
        $this->providerAdapterRegistry = $this->createMock(ProviderAdapterRegistryInterface::class);
        $this->persistenceManager      = $this->createMock(PersistenceManagerInterface::class);

        // Create controller using reflection to inject only required dependencies
        $this->subject = $this->createControllerWithDependencies();
    }

    protected function tearDown(): void
    {
        if ($this->previousBeUser === null) {
            unset($GLOBALS['BE_USER']);
        } else {
            $GLOBALS['BE_USER'] = $this->previousBeUser;
        }

        parent::tearDown();
    }

    /**
     * Create controller instance with only the dependencies needed for AJAX actions.
     * Uses reflection to bypass constructor and set only required properties.
     */
    private function createControllerWithDependencies(?ProviderAdapterRegistryInterface $registry = null): ProviderController
    {
        $reflection = new ReflectionClass(ProviderController::class);
        $controller = $reflection->newInstanceWithoutConstructor();

        // Set only the properties needed for AJAX actions
        $this->setPrivateProperty($controller, 'providerRepository', $this->providerRepository);
        $this->setPrivateProperty($controller, 'providerAdapterRegistry', $registry ?? $this->providerAdapterRegistry);
        $this->setPrivateProperty($controller, 'persistenceManager', $this->persistenceManager);
        // REC #8b: typed catches log via LoggerInterface — NullLogger
        // for unit tests so the property is initialised.
        $this->setPrivateProperty($controller, 'logger', new NullLogger());

        return $controller;
    }

    private function setPrivateProperty(object $object, string $property, mixed $value): void
    {
        $reflection = new ReflectionClass($object);
        $prop       = $reflection->getProperty($property);
        $prop->setValue($object, $value);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function createRequest(array $body): ServerRequest
    {
        // TYPO3's ServerRequest has ($uri, $method) signature, not ($method, $uri)
        return (new ServerRequest('/ajax/test', 'POST'))
            ->withParsedBody($body);
    }

    /**
     * Decode JSON response and assert it's an array.
     *
     * @return array<string, mixed>
     */
    private function decodeJsonResponse(ResponseInterface $response): array
    {
        $data = json_decode((string) $response->getBody(), true);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    private function createProvider(int $uid, bool $isActive): Provider
    {
        $provider    = new Provider();
        $reflection  = new ReflectionClass($provider);
        $uidProperty = $reflection->getProperty('uid');
        $uidProperty->setValue($provider, $uid);

        $provider->setIsActive($isActive);

        return $provider;
    }

    #[Test]
    public function toggleActiveActionActivatesInactiveProvider(): void
    {
        $provider = $this->createProvider(1, false);

        $this->providerRepository
            ->expects(self::once())
            ->method('findByUid')
            ->with(1)
            ->willReturn($provider);

        $this->providerRepository
            ->expects(self::once())
            ->method('update')
            ->with($provider);

        $this->persistenceManager
            ->expects(self::once())
            ->method('persistAll');

        $request  = $this->createRequest(['uid' => 1]);
        $response = $this->subject->toggleActiveAction($request);

        $data = $this->decodeJsonResponse($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($data['success']);
        self::assertTrue($data['isActive']);
        self::assertTrue($provider->isActive());
    }

    #[Test]
    public function toggleActiveActionDeactivatesActiveProvider(): void
    {
        $provider = $this->createProvider(1, true);

        $this->providerRepository
            ->expects(self::once())
            ->method('findByUid')
            ->with(1)
            ->willReturn($provider);

        $this->providerRepository
            ->expects(self::once())
            ->method('update')
            ->with($provider);

        $this->persistenceManager
            ->expects(self::once())
            ->method('persistAll');

        $request  = $this->createRequest(['uid' => 1]);
        $response = $this->subject->toggleActiveAction($request);

        $data = $this->decodeJsonResponse($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($data['success']);
        self::assertFalse($data['isActive']);
        self::assertFalse($provider->isActive());
    }

    #[Test]
    public function toggleActiveActionReturnsErrorForMissingUid(): void
    {
        $this->providerRepository
            ->expects(self::never())
            ->method('findByUid');

        $request  = $this->createRequest([]);
        $response = $this->subject->toggleActiveAction($request);

        $data = $this->decodeJsonResponse($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertArrayHasKey('error', $data);
        self::assertIsString($data['error']);
        self::assertStringContainsString('No provider UID', $data['error']);
    }

    #[Test]
    public function toggleActiveActionReturnsErrorForNonexistentProvider(): void
    {
        $this->providerRepository
            ->expects(self::once())
            ->method('findByUid')
            ->with(99999)
            ->willReturn(null);

        $request  = $this->createRequest(['uid' => 99999]);
        $response = $this->subject->toggleActiveAction($request);

        $data = $this->decodeJsonResponse($response);

        self::assertSame(404, $response->getStatusCode());
        self::assertArrayHasKey('error', $data);
        self::assertIsString($data['error']);
        self::assertStringContainsString('not found', $data['error']);
    }

    #[Test]
    public function toggleActiveActionReturnsErrorOnException(): void
    {
        $provider = $this->createProvider(1, true);

        $this->providerRepository
            ->method('findByUid')
            ->willReturn($provider);

        $this->providerRepository
            ->method('update')
            ->willThrowException(new RuntimeException('Database error'));

        $request  = $this->createRequest(['uid' => 1]);
        $response = $this->subject->toggleActiveAction($request);

        $data = $this->decodeJsonResponse($response);

        self::assertSame(500, $response->getStatusCode());
        self::assertArrayHasKey('error', $data);
        self::assertIsString($data['error']);
        self::assertStringContainsString('See system log', $data['error']);
    }

    #[Test]
    public function testConnectionActionReturnsSuccessForValidProvider(): void
    {
        $provider = $this->createProvider(1, true);

        $this->providerRepository
            ->expects(self::once())
            ->method('findByUid')
            ->with(1)
            ->willReturn($provider);

        $this->providerAdapterRegistry
            ->expects(self::once())
            ->method('testProviderConnection')
            ->with($provider)
            ->willReturn([
                'success' => true,
                'message' => 'Connection successful',
                'models'  => ['gpt-4', 'gpt-3.5-turbo'],
            ]);

        $request  = $this->createRequest(['uid' => 1]);
        $response = $this->subject->testConnectionAction($request);

        $data = $this->decodeJsonResponse($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($data['success']);
        self::assertEquals('Connection successful', $data['message']);
        self::assertIsArray($data['models']);
        self::assertCount(2, $data['models']);
    }

    #[Test]
    public function testConnectionActionReturnsErrorForMissingUid(): void
    {
        $this->providerRepository
            ->expects(self::never())
            ->method('findByUid');

        $request  = $this->createRequest([]);
        $response = $this->subject->testConnectionAction($request);

        $data = $this->decodeJsonResponse($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertArrayHasKey('error', $data);
    }

    #[Test]
    public function testConnectionActionReturnsErrorForNonexistentProvider(): void
    {
        $this->providerRepository
            ->expects(self::once())
            ->method('findByUid')
            ->with(99999)
            ->willReturn(null);

        $request  = $this->createRequest(['uid' => 99999]);
        $response = $this->subject->testConnectionAction($request);

        $data = $this->decodeJsonResponse($response);

        self::assertSame(404, $response->getStatusCode());
        self::assertArrayHasKey('error', $data);
    }

    #[Test]
    public function testConnectionActionReturnsErrorOnException(): void
    {
        $provider = $this->createProvider(1, true);

        $this->providerRepository
            ->method('findByUid')
            ->willReturn($provider);

        $this->providerAdapterRegistry
            ->method('testProviderConnection')
            ->willThrowException(new RuntimeException('Connection failed'));

        $request  = $this->createRequest(['uid' => 1]);
        $response = $this->subject->testConnectionAction($request);

        $data = $this->decodeJsonResponse($response);

        self::assertSame(500, $response->getStatusCode());
        self::assertFalse($data['success']);
        self::assertIsString($data['error']);
        self::assertStringContainsString('See system log', $data['error']);
    }

    /**
     * With the registry and the adapter of production: only the answer of the
     * provider is made up.
     *
     * @param non-empty-string $message
     */
    #[Test]
    #[DataProvider('refusedConnectionTests')]
    public function testConnectionActionSaysWhatToDoAboutUsedUpCredit(AdapterType $adapter, int $status, string $code, string $message): void
    {
        $answer = json_encode(['error' => ['message' => 'Account acct_4711 has no credit', 'code' => $code]], JSON_THROW_ON_ERROR);
        $client = self::createStub(VaultHttpClientInterface::class);
        $client->method('withAuthentication')->willReturn($client);
        $client->method('withReason')->willReturn($client);
        $client->method('withTimeout')->willReturn($client);
        $client->method('sendRequest')->willReturn(new Response($status, [], $answer));
        $vault = self::createStub(VaultServiceInterface::class);
        $vault->method('exists')->willReturn(true);
        $vault->method('http')->willReturn($client);
        $factory  = new HttpFactory();
        $provider = $this->createProvider(1, true);
        $provider->setAdapterTypeEnum($adapter);
        $provider->setApiKey('01938e2a-0000-7000-8000-000000000001');
        $provider->setMaxRetries(0);
        $this->providerRepository->method('findByUid')->willReturn($provider);
        $subject = $this->createControllerWithDependencies(new ProviderAdapterRegistry($factory, $factory, new NullLogger(), $vault, new SecureHttpClientFactory()));

        $data = $this->decodeJsonResponse($subject->testConnectionAction($this->createRequest(['uid' => 1])));

        self::assertFalse($data['success']);
        self::assertIsString($data['message']);
        self::assertStringStartsWith($message, $data['message']);
        self::assertSame($code !== 'insufficient_quota', str_contains($data['message'], 'Connection failed'));
    }

    /**
     * @return iterable<string, array{AdapterType, int, string, non-empty-string}>
     */
    public static function refusedConnectionTests(): iterable
    {
        $todo = 'The credit is used up, or a spending limit is reached. Top up the account or raise the spending limit at the provider.';
        yield 'OpenAI' => [AdapterType::OpenAI, 429, 'insufficient_quota', $todo];
        yield 'Mistral' => [AdapterType::Mistral, 402, 'insufficient_quota', $todo];
        yield 'OpenRouter' => [AdapterType::OpenRouter, 402, 'insufficient_quota', $todo];
        yield 'too many requests' => [AdapterType::OpenAI, 429, 'rate_limit_exceeded', 'Connection failed: '];
    }

    #[Test]
    public function toggleActiveActionWithNonArrayBodyReturnsError(): void
    {
        $request = (new ServerRequest('/ajax/test', 'POST'))
            // @phpstan-ignore-next-line Intentionally passing invalid type to test error handling
            ->withParsedBody('not an array');

        $response = $this->subject->toggleActiveAction($request);

        $data = $this->decodeJsonResponse($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertArrayHasKey('error', $data);
    }

    #[Test]
    public function toggleActiveActionWithNonNumericUidReturnsError(): void
    {
        $request = $this->createRequest(['uid' => 'not-a-number']);

        $response = $this->subject->toggleActiveAction($request);

        $data = $this->decodeJsonResponse($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertArrayHasKey('error', $data);
    }

    #[Test]
    public function testConnectionActionWithNonArrayBodyReturnsError(): void
    {
        $request = (new ServerRequest('/ajax/test', 'POST'))
            // @phpstan-ignore-next-line Intentionally passing invalid type to test error handling
            ->withParsedBody('not an array');

        $response = $this->subject->testConnectionAction($request);

        $data = $this->decodeJsonResponse($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertArrayHasKey('error', $data);
    }

    #[Test]
    public function testConnectionActionReturnsFailureResult(): void
    {
        $provider = $this->createProvider(1, true);

        $this->providerRepository
            ->expects(self::once())
            ->method('findByUid')
            ->with(1)
            ->willReturn($provider);

        $this->providerAdapterRegistry
            ->expects(self::once())
            ->method('testProviderConnection')
            ->with($provider)
            ->willReturn([
                'success' => false,
                'message' => 'Invalid API key',
                'models'  => [],
            ]);

        $request  = $this->createRequest(['uid' => 1]);
        $response = $this->subject->testConnectionAction($request);

        $data = $this->decodeJsonResponse($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($data['success']);
        self::assertEquals('Invalid API key', $data['message']);
    }
}

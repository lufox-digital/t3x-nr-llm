<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\DependencyInjection;

use Netresearch\NrLlm\DependencyInjection\ProviderCompilerPass;
use Netresearch\NrLlm\Provider\AbstractDecisionProvider;
use Netresearch\NrLlm\Provider\Exception\ProviderConfigurationException;
use Netresearch\NrLlm\Provider\OpenAiProvider;
use Netresearch\NrLlm\Provider\ProviderAdapterRegistry;
use Netresearch\NrLlm\Service\LlmServiceManager;
use Netresearch\NrLlm\Tests\Fixtures\Provider\FixtureDecisionProvider;
use Netresearch\NrLlm\Tests\Fixtures\Provider\FixtureOpenAiCompatibleProvider;
use Netresearch\NrLlm\Tests\Unit\AbstractUnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use stdClass;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Yaml\Yaml;

/**
 * The `adapter_type` attribute of the `nr_llm.provider` tag (ADR-335).
 */
#[CoversClass(ProviderCompilerPass::class)]
final class ProviderCompilerPassAdapterTypeTest extends AbstractUnitTestCase
{
    private const ARGUMENT = '$adapterOverrides';

    #[Test]
    public function everyAdapterTypeOfATaggedServiceReachesTheRegistry(): void
    {
        $container = $this->container();
        $container->setParameter('acme.provider.class', FixtureDecisionProvider::class);
        $container->register('acme.provider', '%acme.provider.class%')
            ->addTag('nr_llm.provider', ['adapter_type' => 'acme_eu'])
            ->addTag('nr_llm.provider', ['adapter_type' => 'acme_us']);

        (new ProviderCompilerPass())->process($container);

        self::assertSame(
            ['acme_eu' => FixtureDecisionProvider::class, 'acme_us' => FixtureDecisionProvider::class],
            $container->getDefinition(ProviderAdapterRegistry::class)->getArgument(self::ARGUMENT),
        );
        self::assertCount(1, $container->getDefinition(LlmServiceManager::class)->getMethodCalls());
    }

    /**
     * A site may replace a built-in adapter on the service definition.
     */
    #[Test]
    public function aMapTheSiteSetOnTheRegistryStaysAndWins(): void
    {
        $container = $this->container();
        $container->getDefinition(ProviderAdapterRegistry::class)
            ->setArgument(self::ARGUMENT, ['openai' => OpenAiProvider::class, 'acme_us' => OpenAiProvider::class]);
        $container->register('acme.provider', FixtureDecisionProvider::class)
            ->addTag('nr_llm.provider', ['adapter_type' => 'acme_eu'])
            ->addTag('nr_llm.provider', ['adapter_type' => 'acme_us']);

        (new ProviderCompilerPass())->process($container);

        self::assertSame(
            ['openai' => OpenAiProvider::class, 'acme_us' => OpenAiProvider::class, 'acme_eu' => FixtureDecisionProvider::class],
            $container->getDefinition(ProviderAdapterRegistry::class)->getArgument(self::ARGUMENT),
        );
    }

    #[Test]
    public function aMapOnTheParentOfTheRegistryStaysToo(): void
    {
        $container = $this->container();
        $container->register('site.registry', ProviderAdapterRegistry::class)
            ->setAbstract(true)
            ->setArgument(self::ARGUMENT, ['site_type' => OpenAiProvider::class]);
        $container->setDefinition(ProviderAdapterRegistry::class, new ChildDefinition('site.registry'));
        $container->register('acme.provider', FixtureDecisionProvider::class)
            ->addTag('nr_llm.provider', ['adapter_type' => 'acme_eu']);

        (new ProviderCompilerPass())->process($container);

        self::assertSame(
            ['site_type' => OpenAiProvider::class, 'acme_eu' => FixtureDecisionProvider::class],
            $container->getDefinition(ProviderAdapterRegistry::class)->getArgument(self::ARGUMENT),
        );
    }

    #[Test]
    public function aServiceMayTakeItsClassFromAParentDefinition(): void
    {
        $container = $this->container();
        $container->register('acme.base', FixtureDecisionProvider::class)->setAbstract(true);
        $container->setDefinition('acme.eu', new ChildDefinition('acme.base'))
            ->addTag('nr_llm.provider', ['adapter_type' => 'acme_eu']);

        (new ProviderCompilerPass())->process($container);

        self::assertSame(
            ['acme_eu' => FixtureDecisionProvider::class],
            $container->getDefinition(ProviderAdapterRegistry::class)->getArgument(self::ARGUMENT),
        );
    }

    #[Test]
    public function aTagWithoutAnAdapterTypeLeavesTheRegistryAlone(): void
    {
        $container = $this->container();
        $container->register(FixtureDecisionProvider::class)->addTag('nr_llm.provider', ['priority' => 50]);

        (new ProviderCompilerPass())->process($container);

        self::assertSame([], $container->getDefinition(ProviderAdapterRegistry::class)->getArguments());
        self::assertCount(1, $container->getDefinition(LlmServiceManager::class)->getMethodCalls());
    }

    #[Test]
    #[DataProvider('unusableTypes')]
    public function anUnusableAdapterTypeStopsTheBuild(mixed $adapterType): void
    {
        $container = $this->container();
        $container->register('acme.provider', FixtureDecisionProvider::class)
            ->addTag('nr_llm.provider', ['adapter_type' => $adapterType]);

        $this->expectException(ProviderConfigurationException::class);
        $this->expectExceptionCode(1797379201);

        (new ProviderCompilerPass())->process($container);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unusableTypes(): iterable
    {
        yield 'empty' => [''];
        yield 'not a string' => [true];
        // PHP turns a numeric string key into an integer.
        yield 'digits only' => ['123'];
        yield 'upper case' => ['Acme'];
        yield 'a line break at the end' => ["acme\n"];
        // The column holds 50 characters.
        yield '51 characters' => [str_repeat('a', 51)];
    }

    #[Test]
    public function aTypeAsLongAsTheColumnIsAccepted(): void
    {
        $type      = str_repeat('a', 50);
        $container = $this->container();
        $container->register('acme.provider', FixtureDecisionProvider::class)
            ->addTag('nr_llm.provider', ['adapter_type' => $type]);

        (new ProviderCompilerPass())->process($container);

        self::assertSame(
            [$type => FixtureDecisionProvider::class],
            $container->getDefinition(ProviderAdapterRegistry::class)->getArgument(self::ARGUMENT),
        );
    }

    #[Test]
    public function aBuiltInAdapterTypeCannotBeTaken(): void
    {
        $container = $this->container();
        $container->register('acme.provider', FixtureDecisionProvider::class)
            ->addTag('nr_llm.provider', ['adapter_type' => 'openai']);

        $this->expectException(ProviderConfigurationException::class);
        $this->expectExceptionCode(1797379202);

        (new ProviderCompilerPass())->process($container);
    }

    #[Test]
    public function twoServicesCannotShareAnAdapterType(): void
    {
        $container = $this->container();
        $container->register('acme.provider', FixtureDecisionProvider::class)
            ->addTag('nr_llm.provider', ['adapter_type' => 'acme']);
        $container->register('other.provider', FixtureDecisionProvider::class)
            ->addTag('nr_llm.provider', ['adapter_type' => 'acme']);

        $this->expectException(ProviderConfigurationException::class);
        $this->expectExceptionCode(1797379203);

        (new ProviderCompilerPass())->process($container);
    }

    #[Test]
    public function aClassThatIsNoProviderAdapterStopsTheBuild(): void
    {
        $container = $this->container();
        $container->register('acme.provider', stdClass::class)
            ->addTag('nr_llm.provider', ['adapter_type' => 'acme']);

        $this->expectException(ProviderConfigurationException::class);
        $this->expectExceptionCode(1797379204);

        (new ProviderCompilerPass())->process($container);
    }

    /**
     * @param class-string $class
     */
    #[Test]
    #[DataProvider('classesTheRegistryCannotBuild')]
    public function aClassTheRegistryCannotBuildStopsTheBuild(string $class): void
    {
        $container = $this->container();
        $container->register('acme.provider', $class)
            ->addTag('nr_llm.provider', ['adapter_type' => 'acme']);

        $this->expectException(ProviderConfigurationException::class);
        $this->expectExceptionCode(1797379205);

        (new ProviderCompilerPass())->process($container);
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function classesTheRegistryCannotBuild(): iterable
    {
        yield 'abstract' => [AbstractDecisionProvider::class];
        yield 'a constructor of its own' => [(new class extends OpenAiProvider {
            public function __construct()
            {
                // Only the signature matters: the registry passes its own arguments.
            }
        })::class];
    }

    /**
     * The tag also fills the registry keyed by identifier, where the class
     * would replace the built-in adapter and receive its key.
     */
    #[Test]
    public function aClassThatKeepsABuiltInIdentifierStopsTheBuild(): void
    {
        $container = $this->container();
        $container->register('acme.provider', FixtureOpenAiCompatibleProvider::class)
            ->addTag('nr_llm.provider', ['adapter_type' => 'acme']);

        $this->expectException(ProviderConfigurationException::class);
        $this->expectExceptionCode(1797379206);

        (new ProviderCompilerPass())->process($container);
    }

    /**
     * The manual's example registers what it says it registers.
     */
    #[Test]
    public function theDocumentedTagIsAccepted(): void
    {
        $manual = file_get_contents(dirname(__DIR__, 3) . '/Documentation/Developer/ProviderRegistration.rst');
        self::assertIsString($manual);
        self::assertSame(
            1,
            preg_match('/^\.\. {2}code-block:: yaml\R(?: {4}:[^\r\n]*\R)+\R((?: {4}[^\r\n]*\R|\R)*? {4}[^\r\n]*adapter_type:[^\r\n]*\R)/m', $manual, $matches),
        );
        $services = Yaml::parse(preg_replace('/^ {4}/m', '', $matches[1]) ?? '');
        self::assertIsArray($services);
        self::assertIsArray($services['services']);
        $service = reset($services['services']);
        self::assertIsArray($service);
        self::assertIsArray($service['tags'] ?? null);

        $container  = $this->container();
        $definition = $container->register('acme.provider', FixtureDecisionProvider::class);
        foreach ($service['tags'] as $tag) {
            self::assertIsArray($tag);
            self::assertIsString($tag['name']);
            $definition->addTag($tag['name'], array_diff_key($tag, ['name' => true]));
        }

        (new ProviderCompilerPass())->process($container);

        self::assertSame(
            ['acme_decisions' => FixtureDecisionProvider::class],
            $container->getDefinition(ProviderAdapterRegistry::class)->getArgument(self::ARGUMENT),
        );
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(LlmServiceManager::class, LlmServiceManager::class);
        $container->register(ProviderAdapterRegistry::class, ProviderAdapterRegistry::class);

        return $container;
    }
}

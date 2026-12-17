<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\DependencyInjection;

use Netresearch\NrLlm\Attribute\AsLlmProvider;
use Netresearch\NrLlm\Domain\Model\AdapterType;
use Netresearch\NrLlm\Provider\AbstractProvider;
use Netresearch\NrLlm\Provider\Exception\ProviderConfigurationException;
use Netresearch\NrLlm\Provider\ProviderAdapterRegistry;
use Netresearch\NrLlm\Service\LlmServiceManager;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final class ProviderCompilerPass implements CompilerPassInterface
{
    /**
     * Namespace prefix used to limit the attribute-discovery scan.
     * Third-party providers that sit outside this namespace can still opt
     * in via a manual `nr_llm.provider` tag in their own services.yaml.
     */
    private const SCAN_NAMESPACE_PREFIX = 'Netresearch\\NrLlm\\';

    /** Namespace of the adapters nr_llm ships. */
    private const BUILT_IN_ADAPTER_PREFIX = self::SCAN_NAMESPACE_PREFIX . 'Provider\\';

    /**
     * Optional attribute of the `nr_llm.provider` tag: the adapter type under
     * which provider records use the tagged class (ADR-335).
     */
    private const ADAPTER_TYPE_ATTRIBUTE = 'adapter_type';

    /**
     * Starts with a letter, because PHP turns a numeric string key into an
     * integer; 50 characters, because the column holds no more.
     */
    private const ADAPTER_TYPE_PATTERN = '/^[a-z][a-z0-9_-]{0,49}$/D';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->has(LlmServiceManager::class)) {
            return;
        }

        // Step 1: auto-tag providers that carry #[AsLlmProvider]. Existing
        // services.yaml `tags:` entries keep working and take precedence if
        // both are present (the attribute pass skips already-tagged services).
        $this->autoTagAttributeProviders($container);

        $managerDefinition = $container->findDefinition(LlmServiceManager::class);

        // Step 2: collect every service tagged `nr_llm.provider` (from either
        // the attribute above or a manual yaml tag) and register them.
        $taggedServices = $container->findTaggedServiceIds(AsLlmProvider::TAG_NAME);

        // Sort by priority (higher first)
        uasort($taggedServices, static function (array $a, array $b): int {
            $tagA      = is_array($a[0] ?? null) ? $a[0] : [];
            $tagB      = is_array($b[0] ?? null) ? $b[0] : [];
            $priorityA = is_int($tagA['priority'] ?? null) ? $tagA['priority'] : 0;
            $priorityB = is_int($tagB['priority'] ?? null) ? $tagB['priority'] : 0;

            return $priorityB <=> $priorityA;
        });

        // Add method calls to register each provider
        foreach ($taggedServices as $id => $tags) {
            $managerDefinition->addMethodCall('registerProvider', [new Reference($id)]);
        }

        // Step 3: hand the adapter types the tags name to the registry that
        // serves provider records. Named, so the arguments around it stay
        // autowired (ADR-174).
        $adapterTypes = $this->collectAdapterTypes($container, $taggedServices);
        if ($adapterTypes !== []) {
            // A map the site set on the service itself stays and wins.
            $registry  = $container->findDefinition(ProviderAdapterRegistry::class);
            $overrides = $container->getParameterBag()->resolveValue($this->siteOverrides($container, $registry));
            $registry->setArgument('$adapterOverrides', (is_array($overrides) ? $overrides : []) + $adapterTypes);
        }
    }

    /**
     * The map a site set on the registry's definition or on a `parent:` of it.
     * Symfony merges the two after this pass, and the child's argument wins.
     */
    private function siteOverrides(ContainerBuilder $container, Definition $definition): mixed
    {
        while (!array_key_exists('$adapterOverrides', $definition->getArguments()) && $definition instanceof ChildDefinition) {
            $definition = $container->findDefinition($definition->getParent());
        }

        return $definition->getArguments()['$adapterOverrides'] ?? [];
    }

    /**
     * The class of a service. Symfony resolves `parent:` definitions after
     * this pass, so the class can still stand on the parent.
     */
    private function serviceClass(ContainerBuilder $container, string $id): mixed
    {
        $definition = $container->getDefinition($id);
        while ($definition->getClass() === null && $definition instanceof ChildDefinition) {
            $id         = $definition->getParent();
            $definition = $container->findDefinition($id);
        }

        return $container->getParameterBag()->resolveValue($definition->getClass() ?? $id);
    }

    /**
     * The adapter types the tags name, with the class that serves each
     * (ADR-335). A type that is malformed, built in, taken twice or served by
     * a class the registry cannot build stops the container build: at runtime
     * the record would be served by another adapter.
     *
     * @param array<string, array<mixed>> $taggedServices
     *
     * @return array<string, class-string<AbstractProvider>>
     */
    private function collectAdapterTypes(ContainerBuilder $container, array $taggedServices): array
    {
        $classes  = [];
        $services = [];
        foreach ($taggedServices as $id => $tags) {
            foreach ($tags as $tag) {
                if (!is_array($tag) || !array_key_exists(self::ADAPTER_TYPE_ATTRIBUTE, $tag)) {
                    continue;
                }

                $type = $this->adapterType($id, $tag[self::ADAPTER_TYPE_ATTRIBUTE]);
                if (isset($services[$type])) {
                    throw new ProviderConfigurationException(
                        sprintf('The adapter type "%s" is registered twice, by "%s" and by "%s".', $type, $services[$type], $id),
                        1797379203,
                    );
                }

                $services[$type] = $id;
                $classes[$type]  = $this->adapterClass($container, $id, $type);
            }
        }

        return $classes;
    }

    /**
     * The type a tag names, once it is known to be usable.
     */
    private function adapterType(string $id, mixed $type): string
    {
        if (!is_string($type) || preg_match(self::ADAPTER_TYPE_PATTERN, $type) !== 1) {
            throw new ProviderConfigurationException(
                sprintf('Service "%s": "adapter_type" must start with a lower-case letter and hold at most 50 lower-case letters, digits, "_" or "-".', $id),
                1797379201,
            );
        }

        if (AdapterType::tryFrom($type) instanceof AdapterType) {
            throw new ProviderConfigurationException(
                sprintf('Service "%s" cannot register the adapter type "%s": nr_llm ships it.', $id, $type),
                1797379202,
            );
        }

        return $type;
    }

    /**
     * The class of the service, once the registry is known to be able to build it.
     *
     * @return class-string<AbstractProvider>
     */
    private function adapterClass(ContainerBuilder $container, string $id, string $type): string
    {
        $class = $this->serviceClass($container, $id);
        if (!is_string($class) || !is_subclass_of($class, AbstractProvider::class)) {
            throw new ProviderConfigurationException(
                sprintf('Service "%s" cannot serve the adapter type "%s": its class must extend %s.', $id, $type, AbstractProvider::class),
                1797379204,
            );
        }

        // The registry calls the inherited constructor itself, so a
        // class with its own would fail on the first call.
        $reflection = new ReflectionClass($class);
        if (!$reflection->isInstantiable() || $reflection->getConstructor()?->getDeclaringClass()->getName() !== AbstractProvider::class) {
            throw new ProviderConfigurationException(
                sprintf('Service "%s" cannot serve the adapter type "%s": its class must not be abstract and must keep the constructor of %s.', $id, $type, AbstractProvider::class),
                1797379205,
            );
        }

        // The tag also registers the service under its identifier. With an
        // inherited one it would replace the built-in adapter there and
        // receive that adapter's key.
        if (str_starts_with($reflection->getMethod('getIdentifier')->getDeclaringClass()->getName(), self::BUILT_IN_ADAPTER_PREFIX)) {
            throw new ProviderConfigurationException(
                sprintf('Service "%s" cannot serve the adapter type "%s": its class must declare getIdentifier() itself, not inherit the identifier of a built-in adapter.', $id, $type),
                1797379206,
            );
        }

        return $class;
    }

    /**
     * Scan service definitions whose class lives in the Netresearch\NrLlm\
     * namespace for #[AsLlmProvider] and tag them so the priority-based
     * sorting pass picks them up. Narrowing by namespace keeps the
     * reflection cost bounded: TYPO3 installs have hundreds of container
     * definitions and most of them have nothing to do with LLM providers.
     *
     * Uses ContainerBuilder::getReflectionClass($class, false) to reuse
     * Symfony's reflection cache and container-resource tracking instead
     * of calling `new ReflectionClass()` directly.
     *
     * Services that already carry the `nr_llm.provider` tag (from yaml)
     * are left untouched to avoid double-registration. Attribute-discovered
     * providers stay private: nothing resolves a provider by class name from
     * the container — all access is via `LlmServiceManager::getProvider(string)`
     * — so keeping them private avoids drifting the documented public-service
     * set locked by ADR-028 / `PublicServicesPolicyTest`.
     */
    private function autoTagAttributeProviders(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $serviceId => $definition) {
            if ($definition->hasTag(AsLlmProvider::TAG_NAME)) {
                continue;
            }

            $class = $definition->getClass() ?? $serviceId;
            if (!is_string($class)) {
                continue;
            }

            if ($class === '') {
                continue;
            }

            if (!str_starts_with($class, self::SCAN_NAMESPACE_PREFIX)) {
                continue;
            }

            $reflection = $container->getReflectionClass($class, false);
            if (!$reflection instanceof ReflectionClass) {
                continue;
            }

            $attributes = $reflection->getAttributes(AsLlmProvider::class);
            if ($attributes === []) {
                continue;
            }

            $attribute = $attributes[0]->newInstance();

            $definition->addTag(AsLlmProvider::TAG_NAME, ['priority' => $attribute->priority]);
        }
    }
}

<?php

declare(strict_types=1);

namespace Recorder\Bundle\DependencyInjection;

use Recorder\Bundle\Cache\RecorderCacheAdapter;
use Recorder\Bundle\Security\RecorderAuthenticatorManager;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Wraps the services that exist once per pool or per firewall and therefore cannot be decorated in the bundle's own configuration.
 */
final class InstrumentationPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('recorder') || \Recorder\Recorder::class !== $container->getDefinition('recorder')->getClass()) {
            return;
        }
        if ($container->hasParameter('recorder.instrument.cache') && $container->getParameter('recorder.instrument.cache')) {
            $this->cachePools($container);
        }
        if ($container->hasDefinition('recorder.security')) {
            $this->firewalls($container);
        }
    }

    private function cachePools(ContainerBuilder $container): void
    {
        foreach ($container->findTaggedServiceIds('cache.pool') as $id => $tags) {
            $definition = $container->getDefinition($id);
            if ($definition->isAbstract() || $this->isSystemPool($container, $id)) {
                continue;
            }
            // A tag aware pool wraps another pool. Counting both would count every read twice.
            $class = $this->resolveClass($container, $definition);
            if (null === $class || is_subclass_of($class, TagAwareAdapterInterface::class)) {
                continue;
            }
            $container->register('recorder.cache.'.$id, RecorderCacheAdapter::class)
                ->setDecoratedService($id)
                ->setArguments([new Reference('.inner'), new Reference('recorder'), $tags[0]['name'] ?? $id]);
        }
    }

    /**
     * Pools on "cache.system" hold compiled metadata (validator, serializer, annotations). They are read on every request and say nothing about the application.
     */
    private function isSystemPool(ContainerBuilder $container, string $id): bool
    {
        for ($i = 0; $i < 10; ++$i) {
            if ('cache.system' === $id || 'cache.adapter.system' === $id) {
                return true;
            }
            $definition = $container->hasDefinition($id) ? $container->getDefinition($id) : null;
            if (!$definition instanceof ChildDefinition) {
                return false;
            }
            $id = $definition->getParent();
        }

        return false;
    }

    private function resolveClass(ContainerBuilder $container, Definition $definition): ?string
    {
        for ($i = 0; $i < 10; ++$i) {
            if (null !== $definition->getClass()) {
                return $container->getParameterBag()->resolveValue($definition->getClass());
            }
            if (!$definition instanceof ChildDefinition || !$container->hasDefinition($definition->getParent())) {
                return null;
            }
            $definition = $container->getDefinition($definition->getParent());
        }

        return null;
    }

    private function firewalls(ContainerBuilder $container): void
    {
        $prefix = 'security.authenticator.manager.';
        foreach (array_keys($container->getDefinitions()) as $id) {
            if (!str_starts_with($id, $prefix)) {
                continue;
            }
            $container->register('recorder.security.manager.'.substr($id, \strlen($prefix)), RecorderAuthenticatorManager::class)
                ->setDecoratedService($id)
                ->setArguments([new Reference('.inner'), new Reference('recorder.security'), substr($id, \strlen($prefix))]);
        }
    }
}

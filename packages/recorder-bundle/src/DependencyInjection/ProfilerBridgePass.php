<?php

declare(strict_types=1);

namespace Recorder\Bundle\DependencyInjection;

use Recorder\Bundle\Profiler\RecorderProfilerStorage;
use Recorder\Bundle\Profiler\SpanDebugDataHolder;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Stage A: profiler.storage becomes RecorderProfilerStorage.
 * Stage B for Doctrine: the DoctrineBundle debug middleware is dropped, so no query is measured twice,
 * and the debug data holder reads the query spans.
 */
final class ProfilerBridgePass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('profiler.storage') || !$container->hasDefinition('recorder') || \Recorder\Recorder::class !== $container->getDefinition('recorder')->getClass()) {
            return;
        }
        $holder = null;
        $doctrineCollector = null;
        if ($container->hasDefinition('doctrine.debug_data_holder') && $container->hasDefinition('data_collector.doctrine')) {
            $container->getDefinition('doctrine.dbal.debug_middleware')->clearTag('doctrine.middleware');
            $backtraceConnections = $container->getDefinition('doctrine.debug_data_holder')->getArgument(0);
            $container->setDefinition('doctrine.debug_data_holder', new Definition(SpanDebugDataHolder::class, [new Reference('recorder'), $backtraceConnections]));
            $holder = new Reference('doctrine.debug_data_holder');
            $doctrineCollector = new Reference('data_collector.doctrine');
        }
        $container->setDefinition('profiler.storage', new Definition(RecorderProfilerStorage::class, [
            new Reference('recorder'),
            new \Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument(new Reference('recorder.store')),
            $doctrineCollector,
            $holder,
        ]));
    }
}

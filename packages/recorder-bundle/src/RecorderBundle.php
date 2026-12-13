<?php

declare(strict_types=1);

namespace Recorder\Bundle;

use Recorder\Bundle\Command\TraceCommand;
use Recorder\Bundle\Command\TracesCommand;
use Recorder\Bundle\DependencyInjection\ProfilerBridgePass;
use Recorder\Bundle\Doctrine\RecorderMiddleware;
use Recorder\Bundle\Doctrine\StatementCounter;
use Recorder\Bundle\EventListener\RequestListener;
use Recorder\Bundle\HttpClient\RecorderHttpClient;
use Recorder\Cli\Commands;
use Recorder\Finding\FindingsDetector;
use Recorder\Level;
use Recorder\NullRecorder;
use Recorder\Recorder;
use Recorder\RecorderInterface;
use Recorder\Sampler;
use Recorder\Store\StoreFactory;
use Recorder\Store\StoreInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;

final class RecorderBundle extends AbstractBundle
{
    public function build(ContainerBuilder $container): void
    {
        // Before DoctrineBundle's MiddlewaresPass, so the debug middleware is gone when middlewares are collected.
        $container->addCompilerPass(new ProfilerBridgePass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->booleanNode('enabled')->defaultTrue()->end()
                ->scalarNode('dsn')->defaultValue('file://%kernel.project_dir%/var/recorder')->end()
                ->enumNode('level')->values(['minimal', 'full'])->defaultValue('minimal')->end()
                ->integerNode('max_spans')->defaultValue(1000)->end()
                ->integerNode('db_text_limit')->defaultValue(2048)->end()
                ->integerNode('caller_after_repetitions')->defaultValue(3)->end()
                ->integerNode('n_plus_one_threshold')->defaultValue(5)->end()
                ->scalarNode('service_name')->defaultValue('app')->end()
                ->arrayNode('sampling')->addDefaultsIfNotSet()->children()
                    ->floatNode('rate')->defaultValue(1.0)->min(0.0)->max(1.0)->end()
                    ->floatNode('slow_threshold_ms')->defaultValue(0.0)->min(0.0)->end()
                ->end()->end()
                ->arrayNode('ignore_paths')->scalarPrototype()->end()->defaultValue(['#^/(_wdt|_profiler)(/|$)#'])->end()
            ->end();
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();

        $services->set('recorder.store', StoreInterface::class)
            ->factory([StoreFactory::class, 'fromDsn'])
            ->args([$config['dsn']]);
        $services->alias(StoreInterface::class, 'recorder.store');
        $services->set('recorder.findings', FindingsDetector::class)->args([$config['n_plus_one_threshold']]);
        $services->set('recorder.commands', Commands::class)->args([service('recorder.store'), service('recorder.findings')]);
        $services->set('recorder.command.traces', TracesCommand::class)->args([service('recorder.commands')])->tag('console.command');
        $services->set('recorder.command.trace', TraceCommand::class)->args([service('recorder.commands')])->tag('console.command');

        if (!$config['enabled']) {
            $services->set('recorder', NullRecorder::class);
            $services->alias(RecorderInterface::class, 'recorder');
            $services->set('recorder.statement_counter', StatementCounter::class)->tag('kernel.reset', ['method' => 'reset']);
            $services->set('recorder.doctrine.middleware', RecorderMiddleware::class)
                ->args([service('recorder'), service('recorder.statement_counter'), $config['db_text_limit'], $config['caller_after_repetitions']])
                ->tag('doctrine.middleware');

            return;
        }

        $services->set('recorder', Recorder::class)
            ->args([Level::from($config['level']), $config['max_spans'], ['service.name' => $config['service_name'], 'deployment.environment.name' => '%kernel.environment%']])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->alias(RecorderInterface::class, 'recorder');
        $services->set('recorder.sampler', Sampler::class)->args([$config['sampling']['rate'], $config['sampling']['slow_threshold_ms']]);
        $services->set('recorder.statement_counter', StatementCounter::class)->tag('kernel.reset', ['method' => 'reset']);
        $services->set('recorder.listener', RequestListener::class)
            ->args([service('recorder'), service_closure('recorder.store'), service('logger')->nullOnInvalid(), service('recorder.sampler'), $config['ignore_paths']])
            ->autoconfigure();
        $services->set('recorder.doctrine.middleware', RecorderMiddleware::class)
            ->args([service('recorder'), service('recorder.statement_counter'), $config['db_text_limit'], $config['caller_after_repetitions']])
            ->tag('doctrine.middleware');
        $this->registerHttpClient($services);
    }

    private function registerHttpClient(\Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator $services): void
    {
        if (!trait_exists(\Symfony\Component\HttpClient\AsyncDecoratorTrait::class)) {
            return;
        }
        $services->set('recorder.http_client', RecorderHttpClient::class)
            ->decorate('http_client', null, 0, ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
            ->args([service('recorder.http_client.inner'), service('recorder')]);
    }
}

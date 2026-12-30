<?php

declare(strict_types=1);

namespace Recorder\Bundle;

use Recorder\Bridge\Otlp\OtlpExporterFactory;
use Recorder\Bridge\Redis\RedisStoreFactory;
use Recorder\Bundle\Command\TraceCommand;
use Recorder\Bundle\Command\TracesCommand;
use Recorder\Bundle\Console\ConsoleListener;
use Recorder\Bundle\DependencyInjection\InstrumentationPass;
use Recorder\Bundle\DependencyInjection\ProfilerBridgePass;
use Recorder\Bundle\Doctrine\RecorderMiddleware;
use Recorder\Bundle\Doctrine\StatementCounter;
use Recorder\Bundle\EventListener\RequestListener;
use Recorder\Bundle\Export\ExportDispatcher;
use Recorder\Bundle\Export\ExportTraceHandler;
use Recorder\Bundle\HttpClient\RecorderHttpClient;
use Recorder\Bundle\Mailer\RecorderTransport;
use Recorder\Bundle\Message\ExportTraceMessage;
use Recorder\Bundle\Messenger\RecorderMiddleware as RecorderMessengerMiddleware;
use Recorder\Bundle\Security\SecurityRecorder;
use Recorder\Bundle\Twig\RecorderTwigExtension;
use Recorder\Cli\Commands;
use Recorder\Export\ExporterFactory;
use Recorder\Export\ExporterFactoryInterface;
use Recorder\Export\ExporterInterface;
use Recorder\Finding\FindingsDetector;
use Recorder\Level;
use Recorder\NullRecorder;
use Recorder\Recorder;
use Recorder\RecorderInterface;
use Recorder\Sampler;
use Recorder\Store\FilesystemStoreFactory;
use Recorder\Store\StoreFactory;
use Recorder\Store\StoreFactoryInterface;
use Recorder\Store\StoreInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

final class RecorderBundle extends AbstractBundle
{
    public function build(ContainerBuilder $container): void
    {
        // Before DoctrineBundle's MiddlewaresPass, so the debug middleware is gone when middlewares are collected.
        $container->addCompilerPass(new ProfilerBridgePass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
        $container->addCompilerPass(new InstrumentationPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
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
                ->arrayNode('exporters')->info('DSNs of backends that get every kept trace, for example otlp://127.0.0.1:4318')->scalarPrototype()->end()->end()
                ->scalarNode('message_bus')->info('Bus that carries the export, as in framework.mailer.message_bus. Null uses the default bus if Messenger is there, false exports inside the request.')->defaultNull()->end()
                ->arrayNode('instrument')->info('What records by itself, next to requests, Doctrine and HttpClient. Each one only when its component is installed.')->addDefaultsIfNotSet()->children()
                    ->booleanNode('console')->defaultTrue()->end()
                    ->booleanNode('messenger')->defaultTrue()->end()
                    ->booleanNode('cache')->defaultTrue()->end()
                    ->booleanNode('mailer')->defaultTrue()->end()
                    ->booleanNode('twig')->defaultTrue()->end()
                    ->booleanNode('security')->defaultTrue()->end()
                ->end()->end()
                ->arrayNode('ignore_commands')->scalarPrototype()->end()->defaultValue(['#^(messenger:consume|recorder:|cache:|list$|help$|_complete$|completion$)#'])->end()
                ->arrayNode('ignore_messages')->scalarPrototype()->end()->defaultValue([])->end()
                ->arrayNode('ignore_paths')->scalarPrototype()->end()->defaultValue(['#^/(_wdt|_profiler)(/|$)#'])->end()
            ->end();
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();

        // A package that brings a store or an exporter only has to register its factory: the interface carries the tag.
        $builder->registerForAutoconfiguration(StoreFactoryInterface::class)->addTag('recorder.store_factory');
        $builder->registerForAutoconfiguration(ExporterFactoryInterface::class)->addTag('recorder.exporter_factory');
        $services->set('recorder.store_factory.filesystem', FilesystemStoreFactory::class)->tag('recorder.store_factory');
        if (class_exists(RedisStoreFactory::class)) {
            $services->set('recorder.store_factory.redis', RedisStoreFactory::class)->tag('recorder.store_factory');
        }
        $services->set('recorder.store_factory', StoreFactory::class)->args([tagged_iterator('recorder.store_factory')]);
        $services->set('recorder.store', StoreInterface::class)
            ->factory([service('recorder.store_factory'), 'createStore'])
            ->args([$config['dsn']]);
        $services->alias(StoreInterface::class, 'recorder.store');
        $services->set('recorder.findings', FindingsDetector::class)->args([$config['n_plus_one_threshold']]);
        $services->set('recorder.commands', Commands::class)->args([service('recorder.store'), service('recorder.findings')]);
        $services->set('recorder.command.traces', TracesCommand::class)->args([service('recorder.commands')])->tag('console.command');
        $services->set('recorder.command.trace', TraceCommand::class)->args([service('recorder.commands')])->tag('console.command');

        if (!$config['enabled']) {
            $services->set('recorder', NullRecorder::class);
            $services->alias(RecorderInterface::class, 'recorder');
            // No middleware and no listener: a disabled Recorder must not wrap a single statement.

            return;
        }

        $services->set('recorder', Recorder::class)
            ->args([Level::from($config['level']), $config['max_spans'], ['service.name' => $config['service_name'], 'deployment.environment.name' => '%kernel.environment%']])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->alias(RecorderInterface::class, 'recorder');
        $services->set('recorder.sampler', Sampler::class)->args([$config['sampling']['rate'], $config['sampling']['slow_threshold_ms']]);
        $services->set('recorder.statement_counter', StatementCounter::class)->tag('kernel.reset', ['method' => 'reset']);
        $exports = $this->registerExporters($config, $services);
        $services->set('recorder.listener', RequestListener::class)
            ->args([service('recorder'), service_closure('recorder.store'), service('logger')->nullOnInvalid(), service('recorder.sampler'), $config['ignore_paths'], $exports])
            ->autoconfigure();
        $services->set('recorder.writer', TraceWriter::class)
            ->args([service_closure('recorder.store'), service('logger')->nullOnInvalid(), service('recorder.sampler'), $exports]);
        $this->registerInstrumentations($config, $services, $builder);
        $services->set('recorder.doctrine.middleware', RecorderMiddleware::class)
            ->args([service('recorder'), service('recorder.statement_counter'), $config['db_text_limit'], $config['caller_after_repetitions']])
            ->tag('doctrine.middleware');
        $this->registerHttpClient($services);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerExporters(array $config, \Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator $services): ?\Symfony\Component\DependencyInjection\Loader\Configurator\ReferenceConfigurator
    {
        if ([] === $config['exporters']) {
            return null;
        }
        if (class_exists(OtlpExporterFactory::class)) {
            // A client of its own: the application's "http_client" is decorated by Recorder and has the application's defaults.
            $services->set('recorder.export.http_client', HttpClientInterface::class)->factory([HttpClient::class, 'create']);
            $services->set('recorder.exporter_factory.otlp', OtlpExporterFactory::class)
                ->args([service('recorder.export.http_client')])
                ->tag('recorder.exporter_factory');
        }
        $services->set('recorder.exporter_factory', ExporterFactory::class)->args([tagged_iterator('recorder.exporter_factory')]);
        $exporters = [];
        foreach (array_values($config['exporters']) as $i => $dsn) {
            $services->set($id = 'recorder.exporter.'.$i, ExporterInterface::class)
                ->factory([service('recorder.exporter_factory'), 'createExporter'])
                ->args([$dsn]);
            $exporters[] = service($id);
        }
        $bus = match (true) {
            false === $config['message_bus'] || !interface_exists(MessageBusInterface::class) => null,
            null === $config['message_bus'] => service('messenger.default_bus')->nullOnInvalid(),
            default => service($config['message_bus']),
        };
        $services->set('recorder.export.dispatcher', ExportDispatcher::class)->args([$exporters, $bus]);
        $services->set('recorder.export.handler', ExportTraceHandler::class)
            ->args([service('recorder.export.dispatcher'), service_closure('recorder.store')])
            ->tag('messenger.message_handler', ['handles' => ExportTraceMessage::class]);

        return service('recorder.export.dispatcher');
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerInstrumentations(array $config, \Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator $services, ContainerBuilder $builder): void
    {
        $on = $config['instrument'];
        if ($on['console']) {
            $services->set('recorder.console.listener', ConsoleListener::class)
                ->args([service('recorder'), service('recorder.writer'), $config['ignore_commands']])
                ->autoconfigure();
        }
        if ($on['messenger'] && interface_exists(MessageBusInterface::class)) {
            // "*" puts it on every bus. Recorder's own export message is never traced: its handling would produce a trace that is exported again.
            $services->set('recorder.messenger.middleware', RecorderMessengerMiddleware::class)
                ->args([service('recorder'), service('recorder.writer'), [ExportTraceMessage::class, ...$config['ignore_messages']]])
                ->tag('messenger.middleware', ['bus' => '*']);
        }
        $builder->setParameter('recorder.instrument.cache', $on['cache'] && interface_exists(\Symfony\Component\Cache\Adapter\AdapterInterface::class));
        if ($on['mailer'] && interface_exists(\Symfony\Component\Mailer\Transport\TransportInterface::class)) {
            $services->set('recorder.mailer.transport', RecorderTransport::class)
                ->decorate('mailer.transports', null, 0, ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
                ->args([service('recorder.mailer.transport.inner'), service('recorder')]);
        }
        if ($on['twig'] && class_exists(\Twig\Extension\ProfilerExtension::class)) {
            $services->set('recorder.twig.extension', RecorderTwigExtension::class)
                ->args([service('recorder')])
                ->tag('twig.extension')
                ->tag('kernel.reset', ['method' => 'reset']);
        }
        if ($on['security'] && class_exists(\Symfony\Component\Security\Http\Event\LoginSuccessEvent::class)) {
            $services->set('recorder.security', SecurityRecorder::class)
                ->args([service('recorder')])
                ->autoconfigure()
                ->tag('kernel.reset', ['method' => 'reset']);
        }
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

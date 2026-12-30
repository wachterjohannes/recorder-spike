<?php

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

// Benchmark variants (findings plan): A bundle not installed, B disabled, C minimal and keeps nothing,
// D minimal to the filesystem, E minimal to Redis, F full to the filesystem. Without RECORDER_VARIANT: normal use.
// DN is D without the six newer instrumentations. DX is D plus an exporter whose message goes to an in-memory transport.
return static function (ContainerConfigurator $container, \Symfony\Component\DependencyInjection\ContainerBuilder $builder): void {
    $variant = $_SERVER['RECORDER_VARIANT'] ?? '';
    if ('A' === $variant) {
        return;
    }
    $env = $builder->getParameter('kernel.environment');
    $config = [
        'dsn' => '%env(resolve:RECORDER_DSN)%',
        'level' => 'dev' === $env ? 'full' : 'minimal',
        'service_name' => 'recorder-demo',
        // The defaults plus the schema tools and the seed: they are setup, not application work.
        'ignore_commands' => ['#^(messenger:consume|recorder:|cache:|doctrine:|dbal:|app:seed$|list$|help$|_complete$|completion$)#'],
    ];
    if ('dev' === $env) {
        $config['dsn'] = 'file://%kernel.project_dir%/var/recorder-dev';
    }
    $config = match ($variant) {
        'B' => ['enabled' => false] + $config,
        'C' => ['sampling' => ['rate' => 0.0]] + $config,
        'D' => ['dsn' => 'file://%kernel.project_dir%/var/recorder-bench'] + $config,
        'E' => ['dsn' => $_SERVER['RECORDER_REDIS_DSN'] ?? 'redis://127.0.0.1:36261?ttl=600&prefix=bench:'] + $config,
        'E2' => ['dsn' => $_SERVER['RECORDER_REDIS_DSN'] ?? 'redis://127.0.0.1:36261?ttl=600&prefix=bench:&persistent=1'] + $config,
        'F' => ['level' => 'full', 'dsn' => 'file://%kernel.project_dir%/var/recorder-bench'] + $config,
        'DN' => ['dsn' => 'file://%kernel.project_dir%/var/recorder-bench', 'instrument' => array_fill_keys(['console', 'messenger', 'cache', 'mailer', 'twig', 'security'], false)] + $config,
        // The endpoint is never called: the message is routed to a transport and no worker runs. This measures the dispatch alone.
        'DX' => ['dsn' => 'file://%kernel.project_dir%/var/recorder-bench', 'exporters' => ['otlp://127.0.0.1:9']] + $config,
        default => $config,
    };
    // Exporter demo (bench/demo/run-grafana.sh). With a transport the export leaves the request, as mails do with the Mailer.
    if (isset($_SERVER['RECORDER_OTLP_DSN'])) {
        $config['exporters'] = [$_SERVER['RECORDER_OTLP_DSN']];
    }
    if ('DX' === $variant) {
        $_SERVER['RECORDER_EXPORT_TRANSPORT'] = 'in-memory://';
    }
    if (isset($_SERVER['RECORDER_EXPORT_TRANSPORT'])) {
        $container->extension('framework', ['messenger' => [
            'transports' => ['recorder_export' => $_SERVER['RECORDER_EXPORT_TRANSPORT']],
            'routing' => [\Recorder\Bundle\Message\ExportTraceMessage::class => 'recorder_export'],
        ]]);
    }
    $container->extension('recorder', $config);
};

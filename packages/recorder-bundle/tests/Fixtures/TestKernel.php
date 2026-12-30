<?php

declare(strict_types=1);

namespace Recorder\Bundle\Tests\Fixtures;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Recorder\Bundle\RecorderBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param list<string>       $exporters
     * @param list<class-string> $services  registered with autoconfiguration, as an application or a bridge would
     */
    public function __construct(private readonly string $varDir, private readonly ?string $dsn = null, private readonly bool $enabled = true, private readonly bool $profiler = false, private readonly bool $withRecorder = true, string $environment = 'test', private readonly array $exporters = [], private readonly array $services = [])
    {
        parent::__construct($environment, $profiler);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        if ($this->profiler) {
            yield new \Symfony\Bundle\TwigBundle\TwigBundle();
            yield new \Symfony\Bundle\WebProfilerBundle\WebProfilerBundle();
        }
        if ($this->withRecorder) {
            yield new RecorderBundle();
        }
    }

    public function getProjectDir(): string
    {
        return $this->varDir;
    }

    public function getCacheDir(): string
    {
        return $this->varDir.'/cache/'.md5(var_export([$this->dsn, $this->enabled, $this->profiler, $this->withRecorder, $this->exporters, $this->services], true));
    }

    public function getLogDir(): string
    {
        return $this->varDir.'/log';
    }

    protected function configureContainer(ContainerBuilder $container, LoaderInterface $loader): void
    {
        $container->loadFromExtension('framework', ['secret' => 'test', 'test' => true, 'http_method_override' => false, 'handle_all_throwables' => true, 'php_errors' => ['log' => false], 'http_client' => []]);
        $container->loadFromExtension('doctrine', ['dbal' => ['url' => 'sqlite:///:memory:']]);
        if ($this->withRecorder) {
            $container->loadFromExtension('recorder', ['enabled' => $this->enabled, 'dsn' => $this->dsn ?? 'file://'.$this->varDir.'/recorder', 'level' => $this->profiler ? 'full' : 'minimal', 'exporters' => $this->exporters]);
        }
        if ($this->profiler) {
            $container->loadFromExtension('framework', ['profiler' => ['enabled' => true, 'collect' => true]]);
            $container->loadFromExtension('twig', ['default_path' => __DIR__]);
            $container->loadFromExtension('web_profiler', ['toolbar' => true]);
        }
        foreach ($this->services as $class) {
            $container->register($class)->setAutoconfigured(true);
        }
        if ($this->withRecorder) {
            $container->setAlias('test.store', 'recorder.store')->setPublic(true);
        }
        $container->setAlias('test.http_client', 'http_client')->setPublic(true);
        $container->register(TestController::class)->setAutowired(true)->setAutoconfigured(true)->setPublic(true);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(TestController::class, 'attribute');
        if ($this->profiler) {
            $routes->import('@WebProfilerBundle/Resources/config/routing/wdt.php')->prefix('/_wdt');
            $routes->import('@WebProfilerBundle/Resources/config/routing/profiler.php')->prefix('/_profiler');
        }
    }
}

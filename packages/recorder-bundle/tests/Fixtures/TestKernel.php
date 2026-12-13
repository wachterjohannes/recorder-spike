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

    public function __construct(private readonly string $varDir, private readonly ?string $dsn = null, private readonly bool $enabled = true, string $environment = 'prod')
    {
        parent::__construct($environment, false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new RecorderBundle();
    }

    public function getProjectDir(): string
    {
        return $this->varDir;
    }

    public function getCacheDir(): string
    {
        return $this->varDir.'/cache/'.md5(var_export([$this->dsn, $this->enabled], true));
    }

    public function getLogDir(): string
    {
        return $this->varDir.'/log';
    }

    protected function configureContainer(ContainerBuilder $container, LoaderInterface $loader): void
    {
        $container->loadFromExtension('framework', ['secret' => 'test', 'test' => true, 'http_method_override' => false, 'handle_all_throwables' => true, 'php_errors' => ['log' => false]]);
        $container->loadFromExtension('doctrine', ['dbal' => ['url' => 'sqlite:///:memory:']]);
        $container->loadFromExtension('recorder', ['enabled' => $this->enabled, 'dsn' => $this->dsn ?? 'file://'.$this->varDir.'/recorder']);
        $container->register(TestController::class)->setAutowired(true)->setAutoconfigured(true)->setPublic(true);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(TestController::class, 'attribute');
    }
}

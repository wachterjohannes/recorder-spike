<?php

declare(strict_types=1);

namespace Recorder\Bundle\Tests\Fixtures;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Recorder\Bundle\RecorderBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * An application with everything Recorder instruments: Console, Messenger, Cache, Mailer, Twig and Security.
 */
final class InstrumentedKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, bool> $instrument
     */
    public function __construct(private readonly string $varDir, private readonly string $level = 'minimal', private readonly array $instrument = [])
    {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new TwigBundle();
        yield new SecurityBundle();
        yield new RecorderBundle();
    }

    public function getProjectDir(): string
    {
        return $this->varDir;
    }

    public function getCacheDir(): string
    {
        return $this->varDir.'/cache/'.md5(var_export([$this->level, $this->instrument], true));
    }

    public function getLogDir(): string
    {
        return $this->varDir.'/log';
    }

    protected function configureContainer(ContainerBuilder $container, LoaderInterface $loader): void
    {
        $container->loadFromExtension('framework', [
            'secret' => 'test', 'test' => true, 'http_method_override' => false, 'handle_all_throwables' => true, 'php_errors' => ['log' => false],
            'cache' => ['app' => 'cache.adapter.array'],
            'mailer' => ['dsn' => 'null://null'],
            'messenger' => ['transports' => ['async' => 'in-memory://'], 'routing' => [PingMessage::class => 'async']],
        ]);
        $container->loadFromExtension('doctrine', ['dbal' => ['url' => 'sqlite:///:memory:']]);
        $container->loadFromExtension('twig', ['default_path' => __DIR__.'/templates']);
        $container->loadFromExtension('security', [
            'password_hashers' => [InMemoryUser::class => 'plaintext'],
            'providers' => ['users' => ['memory' => ['users' => [
                'admin' => ['password' => 'pw', 'roles' => ['ROLE_ADMIN']],
                'member' => ['password' => 'pw', 'roles' => ['ROLE_USER']],
            ]]]],
            'firewalls' => ['main' => ['stateless' => true, 'http_basic' => true, 'provider' => 'users']],
            'access_control' => [['path' => '^/admin', 'roles' => 'ROLE_ADMIN'], ['path' => '^/member', 'roles' => 'ROLE_USER']],
        ]);
        $container->loadFromExtension('recorder', ['dsn' => 'file://'.$this->varDir.'/recorder', 'level' => $this->level, 'instrument' => $this->instrument]);
        foreach ([InstrumentedController::class, PingHandler::class, PingCommand::class] as $class) {
            $container->register($class)->setAutowired(true)->setAutoconfigured(true)->setPublic(true);
        }
        $container->setAlias('test.bus', 'messenger.default_bus')->setPublic(true);
        $container->setAlias('test.async', 'messenger.transport.async')->setPublic(true);
        $container->setAlias('test.cache.app', 'cache.app')->setPublic(true);
        $container->setAlias('test.cache.system', 'cache.system')->setPublic(true);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(InstrumentedController::class, 'attribute');
    }
}

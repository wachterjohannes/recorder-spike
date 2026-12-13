<?php

declare(strict_types=1);

namespace Recorder\Bundle\EventListener;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Recorder\RecorderInterface;
use Recorder\SpanInterface;
use Recorder\Store\StoreInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RouterInterface;

/**
 * One root span per main request. The trace is written once, on kernel.terminate.
 */
final class RequestListener
{
    private ?SpanInterface $rootSpan = null;

    public function __construct(
        private readonly RecorderInterface $recorder,
        private readonly StoreInterface $store,
        private readonly ?RouterInterface $router = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 1024)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $this->rootSpan = $this->recorder->startTrace('http', $request->getMethod().' '.$request->getPathInfo(), [
            'http.request.method' => $request->getMethod(),
            'url.path' => $request->getPathInfo(),
            'url.scheme' => $request->getScheme(),
            'server.address' => $request->getHost(),
        ]);
    }

    #[AsEventListener(event: KernelEvents::CONTROLLER, priority: -1024)]
    public function onController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->recorder->isRecording()) {
            return;
        }
        $controller = $event->getController();
        $name = match (true) {
            \is_array($controller) => (\is_object($controller[0]) ? $controller[0]::class : $controller[0]).'::'.$controller[1],
            \is_object($controller) && !$controller instanceof \Closure => $controller::class.'::__invoke',
            \is_string($controller) => $controller,
            default => 'Closure',
        };
        $this->root()?->setAttribute('code.function.name', $name);
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 1024)]
    public function onException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $this->root()?->recordException($event->getThrowable());
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -1024)]
    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $status = $event->getResponse()->getStatusCode();
        $root = $this->root();
        $root?->setAttribute('http.response.status_code', $status);
        if ($status >= 500) {
            $root?->setError();
        }
        $root?->end();
    }

    #[AsEventListener(event: KernelEvents::TERMINATE, priority: 1024)]
    public function onTerminate(TerminateEvent $event): void
    {
        if (!$this->recorder->isRecording()) {
            return;
        }
        try {
            $route = $event->getRequest()->attributes->get('_route');
            $root = $this->root();
            if (\is_string($route)) {
                $root?->setAttribute('symfony.route.name', $route);
                $path = $this->router?->getRouteCollection()->get($route)?->getPath();
                if (null !== $path) {
                    $root?->setAttribute('http.route', $path);
                }
            }
            $trace = $this->recorder->finish();
            if (null !== $trace) {
                $this->store->write($trace);
            }
        } catch (\Throwable $e) {
            $this->recorder->finish();
            $this->logger->error('Recorder failed to write a trace: '.$e->getMessage());
        } finally {
            $this->rootSpan = null;
        }
    }

    private function root(): ?SpanInterface
    {
        return $this->rootSpan;
    }
}

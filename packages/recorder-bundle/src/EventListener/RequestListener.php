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
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * One root span per main request. The trace is written once, on kernel.terminate.
 * Nothing in here may break the request: every handler catches and logs.
 */
final class RequestListener
{
    private ?SpanInterface $rootSpan = null;

    /**
     * @param \Closure(): StoreInterface $store resolved late, so a bad DSN cannot break the request
     */
    public function __construct(
        private readonly RecorderInterface $recorder,
        private readonly \Closure $store,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 1024)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $this->guard(function () use ($event): void {
            $request = $event->getRequest();
            // The raw path can carry tokens and ids. The name is replaced by the route name on terminate.
            $this->rootSpan = $this->recorder->startTrace('http', $request->getMethod(), [
                'http.request.method' => $request->getMethod(),
                'url.scheme' => $request->getScheme(),
                'server.address' => $request->getHost(),
            ]);
        });
    }

    #[AsEventListener(event: KernelEvents::CONTROLLER, priority: -1024)]
    public function onController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $this->guard(function () use ($event): void {
            $controller = $event->getController();
            $name = match (true) {
                \is_array($controller) => (\is_object($controller[0]) ? $controller[0]::class : $controller[0]).'::'.$controller[1],
                \is_object($controller) && !$controller instanceof \Closure => $controller::class.'::__invoke',
                \is_string($controller) => $controller,
                default => 'Closure',
            };
            $this->rootSpan?->setAttribute('code.function.name', $name);
        });
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 1024)]
    public function onException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $this->guard(function () use ($event): void {
            $exception = $event->getThrowable();
            // 404, 403 and other client errors are answers, not failures of the application.
            if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500) {
                return;
            }
            $this->rootSpan?->recordException($exception);
        });
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -1024)]
    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $this->guard(function () use ($event): void {
            $status = $event->getResponse()->getStatusCode();
            $this->rootSpan?->setAttribute('http.response.status_code', $status);
            if ($status >= 500) {
                $this->rootSpan?->setError();
            }
        });
    }

    #[AsEventListener(event: KernelEvents::TERMINATE, priority: 1024)]
    public function onTerminate(TerminateEvent $event): void
    {
        if (!$this->recorder->isRecording()) {
            return;
        }
        try {
            $route = $event->getRequest()->attributes->get('_route');
            if (\is_string($route)) {
                $this->rootSpan?->setAttribute('symfony.route.name', $route);
                $this->rootSpan?->setName($event->getRequest()->getMethod().' '.$route);
            }
            // Ended here, not on kernel.response, so streamed responses keep their queries under the root.
            $this->rootSpan?->end();
            $trace = $this->recorder->finish();
            if (null !== $trace) {
                ($this->store)()->write($trace);
            }
        } catch (\Throwable $e) {
            $this->recorder->finish();
            $this->logger->error('Recorder failed to write a trace: '.$e->getMessage());
        } finally {
            $this->rootSpan = null;
        }
    }

    private function guard(\Closure $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            $this->logger->error('Recorder failed: '.$e->getMessage());
        }
    }
}

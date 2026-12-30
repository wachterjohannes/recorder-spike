<?php

declare(strict_types=1);

namespace Recorder\Bundle\EventListener;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Recorder\Bundle\Export\ExportDispatcher;
use Recorder\Level;
use Recorder\RecorderInterface;
use Recorder\Sampler;
use Recorder\SpanInterface;
use Recorder\Store\Gate;
use Recorder\Store\StoreInterface;
use Recorder\Trace;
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
    private const SKIPPED_HEADERS = ['authorization', 'cookie', 'set-cookie', 'proxy-authorization', 'x-api-key'];

    private ?SpanInterface $rootSpan = null;
    private static bool $shutdownRegistered = false;

    /**
     * @param \Closure(): StoreInterface $store       resolved late, so a bad DSN cannot break the request
     * @param list<string>               $ignorePaths regular expressions, matched against the path. A match gets no recording at all.
     */
    public function __construct(
        private readonly RecorderInterface $recorder,
        private readonly \Closure $store,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly Sampler $sampler = new Sampler(),
        private readonly array $ignorePaths = [],
        private readonly ?ExportDispatcher $exports = null,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 1024)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $this->guard(function () use ($event): void {
            // HttpCache and ESI re-enter the kernel as a main request. Starting again would drop the running trace.
            if ($this->recorder->isRecording()) {
                return;
            }
            $request = $event->getRequest();
            foreach ($this->ignorePaths as $pattern) {
                if (1 === preg_match($pattern, $request->getPathInfo())) {
                    return;
                }
            }
            if (!self::$shutdownRegistered) {
                self::$shutdownRegistered = true;
                register_shutdown_function($this->onShutdown(...));
            }
            // The raw path can carry tokens and ids. The name is replaced by the route name on terminate.
            $this->rootSpan = $this->recorder->startTrace('http', $request->getMethod(), [
                'http.request.method' => $request->getMethod(),
                'url.scheme' => $request->getScheme(),
                'server.address' => $request->getHost(),
            ]);
            if (Level::Full === $this->recorder->level()) {
                $this->rootSpan->setAttribute('url.query', $request->getQueryString());
                foreach ($request->headers->all() as $name => $values) {
                    if (!\in_array($name, self::SKIPPED_HEADERS, true)) {
                        $this->rootSpan->setAttribute('http.request.header.'.$name, implode(', ', $values));
                    }
                }
            }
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
            $this->rootSpan?->recordException($exception, withMessage: Level::Full === $this->recorder->level());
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

    // After the profiler (priority -1024): its storage adds snapshots to the running trace first.
    #[AsEventListener(event: KernelEvents::TERMINATE, priority: -2048)]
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
            if (null !== $trace && $this->sampler->keep($trace)) {
                $this->persist($trace, 'Recorder failed to write a trace: ');
            }
        } catch (\Throwable $e) {
            $this->recorder->finish();
            $this->logFailure('Recorder failed to write a trace: '.$e->getMessage());
        } finally {
            $this->rootSpan = null;
        }
    }

    /**
     * A fatal error or exit() skips kernel.terminate. The trace of such a request is the one an agent wants most.
     *
     * @internal
     */
    public function onShutdown(): void
    {
        if (!$this->recorder->isRecording()) {
            return;
        }
        try {
            $error = error_get_last();
            $fatal = null !== $error && (\E_ERROR | \E_CORE_ERROR | \E_COMPILE_ERROR | \E_PARSE) & $error['type'];
            $this->rootSpan?->setAttribute('recorder.incomplete', true);
            if ($fatal) {
                // The message is left out: it can carry data. The type and the place are enough.
                $this->rootSpan?->setAttribute('exception.type', 'php.fatal_error');
                $this->rootSpan?->setAttribute('code.file.path', $error['file']);
                $this->rootSpan?->setAttribute('code.line.number', $error['line']);
                $this->rootSpan?->setError();
            }
            $this->rootSpan?->end();
            $trace = $this->recorder->finish();
            if (null !== $trace && $this->sampler->keep($trace)) {
                $this->persist($trace, 'Recorder failed to write a trace at shutdown: ');
            }
        } catch (\Throwable $e) {
            $this->logFailure('Recorder failed to write a trace at shutdown: '.$e->getMessage());
        }
    }

    /**
     * The store first, then the exporters. A failing store does not stop the export, and the other way round.
     */
    private function persist(Trace $trace, string $storeFailure): void
    {
        try {
            ($this->store)()->write($trace);
        } catch (\Throwable $e) {
            $this->logFailure($storeFailure.$e->getMessage());
        }
        if (null === $this->exports) {
            return;
        }
        try {
            $this->exports->dispatch($trace);
        } catch (\Throwable $e) {
            $this->logFailure('Recorder failed to export a trace: '.$e->getMessage());
        }
    }

    private function guard(\Closure $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            $this->logFailure('Recorder failed: '.$e->getMessage());
        }
    }

    /**
     * At most one log line a minute per process. A dead store must not turn into a flood of log lines.
     */
    private function logFailure(string $message): void
    {
        // php-fpm starts every request in a fresh process: the throttle has to live outside of it.
        if (Gate::isTripped('log', 60)) {
            return;
        }
        Gate::trip('log');
        $this->logger->error($message);
    }
}

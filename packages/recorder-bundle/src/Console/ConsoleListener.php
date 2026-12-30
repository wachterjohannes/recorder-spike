<?php

declare(strict_types=1);

namespace Recorder\Bundle\Console;

use Recorder\Bundle\TraceWriter;
use Recorder\Level;
use Recorder\RecorderInterface;
use Recorder\SpanInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * One trace per command. The root span is named after the command, never after its arguments.
 */
final class ConsoleListener
{
    private ?SpanInterface $rootSpan = null;

    /**
     * @param list<string> $ignoreCommands regular expressions, matched against the command name
     */
    public function __construct(
        private readonly RecorderInterface $recorder,
        private readonly TraceWriter $writer,
        private readonly array $ignoreCommands = [],
    ) {
    }

    #[AsEventListener(event: ConsoleEvents::COMMAND, priority: 1024)]
    public function onCommand(ConsoleCommandEvent $event): void
    {
        try {
            // A command that runs inside a request or inside another command stays part of that trace.
            if ($this->recorder->isRecording()) {
                return;
            }
            $name = (string) $event->getCommand()?->getName();
            foreach ($this->ignoreCommands as $pattern) {
                if (1 === preg_match($pattern, $name)) {
                    return;
                }
            }
            $this->rootSpan = $this->recorder->startTrace('console', $name, ['symfony.console.command' => $name]);
            if (Level::Full === $this->recorder->level()) {
                $this->rootSpan->setAttribute('process.command_line', (string) $event->getInput());
            }
        } catch (\Throwable $e) {
            $this->writer->logFailure('Recorder failed: '.$e->getMessage());
        }
    }

    #[AsEventListener(event: ConsoleEvents::ERROR, priority: 1024)]
    public function onError(ConsoleErrorEvent $event): void
    {
        try {
            $this->rootSpan?->recordException($event->getError(), withMessage: Level::Full === $this->recorder->level());
        } catch (\Throwable $e) {
            $this->writer->logFailure('Recorder failed: '.$e->getMessage());
        }
    }

    #[AsEventListener(event: ConsoleEvents::TERMINATE, priority: -2048)]
    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        if (null === $this->rootSpan) {
            return;
        }
        try {
            $this->rootSpan->setAttribute('process.exit.code', $event->getExitCode());
            if (0 !== $event->getExitCode()) {
                $this->rootSpan->setError();
            }
            $this->rootSpan->end();
            $this->writer->write($this->recorder->finish());
        } catch (\Throwable $e) {
            $this->recorder->finish();
            $this->writer->logFailure('Recorder failed to write a trace: '.$e->getMessage());
        } finally {
            $this->rootSpan = null;
        }
    }
}

<?php

declare(strict_types=1);

namespace Recorder\Bundle\Messenger;

use Recorder\Bundle\TraceWriter;
use Recorder\Level;
use Recorder\RecorderInterface;
use Recorder\Span;
use Recorder\SpanInterface;
use Recorder\SpanKind;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\SentStamp;

/**
 * Two cases. A message that is dispatched inside a running trace becomes a span of that trace.
 * A message that a worker received becomes a trace of its own, linked to the span that dispatched it.
 */
final class RecorderMiddleware implements MiddlewareInterface
{
    /**
     * @param list<class-string> $ignoreMessages messages that are neither traced nor linked, such as Recorder's own export message
     */
    public function __construct(
        private readonly RecorderInterface $recorder,
        private readonly TraceWriter $writer,
        private readonly array $ignoreMessages = [],
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $class = $envelope->getMessage()::class;
        if (\in_array($class, $this->ignoreMessages, true)) {
            return $stack->next()->handle($envelope, $stack);
        }
        $received = $envelope->last(ReceivedStamp::class);
        if (null !== $received && !$this->recorder->isRecording()) {
            return $this->consume($envelope, $stack, $class, $received->getTransportName());
        }
        if (!$this->recorder->isRecording()) {
            return $stack->next()->handle($envelope, $stack);
        }

        $span = $this->recorder->startSpan((null !== $received ? 'process ' : 'dispatch ').$class, null !== $received ? SpanKind::Consumer : SpanKind::Producer, [
            'messaging.system' => 'symfony_messenger',
            'messaging.operation.type' => null !== $received ? 'process' : 'send',
            'symfony.messenger.message' => $class,
        ]);
        $traceId = $this->recorder->traceId();
        if (null === $received && $span instanceof Span && null !== $traceId) {
            $envelope = $envelope->with(new TraceLinkStamp($traceId, $span->spanId));
        }
        try {
            $envelope = $stack->next()->handle($envelope, $stack);
            $sent = $envelope->last(SentStamp::class);
            if (null !== $sent) {
                $span->setAttribute('messaging.destination.name', $sent->getSenderAlias() ?? $sent->getSenderClass());
            }
            $span->setAttribute('symfony.messenger.handled', null !== $envelope->last(HandledStamp::class));

            return $envelope;
        } catch (\Throwable $e) {
            $this->fail($span, $e);
            throw $e;
        } finally {
            $span->end();
        }
    }

    private function consume(Envelope $envelope, StackInterface $stack, string $class, string $transport): Envelope
    {
        $root = null;
        try {
            $root = $this->recorder->startTrace('messenger', 'process '.$class, [
                'messaging.system' => 'symfony_messenger',
                'messaging.operation.type' => 'process',
                'messaging.destination.name' => $transport,
                'symfony.messenger.message' => $class,
            ]);
            $link = $envelope->last(TraceLinkStamp::class);
            if (null !== $link) {
                $root->setAttributes(['recorder.link.trace_id' => $link->traceId, 'recorder.link.span_id' => $link->spanId]);
            }
        } catch (\Throwable $e) {
            $this->writer->logFailure('Recorder failed: '.$e->getMessage());
        }
        try {
            return $stack->next()->handle($envelope, $stack);
        } catch (\Throwable $e) {
            if (null !== $root) {
                $this->fail($root, $e);
            }
            throw $e;
        } finally {
            try {
                $root?->end();
                $this->writer->write($this->recorder->finish());
            } catch (\Throwable $e) {
                $this->writer->logFailure('Recorder failed to write a trace: '.$e->getMessage());
            }
        }
    }

    private function fail(SpanInterface $span, \Throwable $e): void
    {
        // Messenger wraps what the handler threw. The wrapper says nothing, the first cause does.
        if ($e instanceof WrappedExceptionsInterface) {
            $e = array_values($e->getWrappedExceptions())[0] ?? $e;
        }
        $span->recordException($e, withMessage: Level::Full === $this->recorder->level());
    }
}

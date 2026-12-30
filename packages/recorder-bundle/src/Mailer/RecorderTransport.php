<?php

declare(strict_types=1);

namespace Recorder\Bundle\Mailer;

use Recorder\Level;
use Recorder\RecorderInterface;
use Recorder\SpanKind;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * One client span per mail that really leaves, wherever that happens: in the request or in a Messenger worker.
 * At minimal neither addresses nor the subject are recorded.
 */
final class RecorderTransport implements TransportInterface
{
    public function __construct(private readonly TransportInterface $transport, private readonly RecorderInterface $recorder)
    {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (!$this->recorder->isRecording()) {
            return $this->transport->send($message, $envelope);
        }
        $attributes = ['recorder.mailer.transport' => (string) $this->transport];
        if ($message instanceof Email) {
            $attributes['recorder.mailer.recipients'] = \count($message->getTo()) + \count($message->getCc()) + \count($message->getBcc());
            if (Level::Full === $this->recorder->level()) {
                $attributes['recorder.mailer.subject'] = $message->getSubject();
                $attributes['recorder.mailer.to'] = implode(', ', array_map(static fn ($a): string => $a->getAddress(), $message->getTo()));
            }
        }
        $span = $this->recorder->startSpan('send mail', SpanKind::Client, $attributes);
        try {
            $sent = $this->transport->send($message, $envelope);
            if (null !== $sent) {
                $span->setAttribute('recorder.mailer.message_id', $sent->getMessageId());
            }

            return $sent;
        } catch (\Throwable $e) {
            // Transport messages quote addresses and server replies.
            $span->recordException($e, withMessage: Level::Full === $this->recorder->level(), withTrace: false);
            throw $e;
        } finally {
            $span->end();
        }
    }

    /**
     * The framework closes the SMTP connections of "mailer.transports" at shutdown. The tag moves to this decorator.
     */
    public function close(): void
    {
        if (method_exists($this->transport, 'close')) {
            $this->transport->close();
        }
    }

    public function __toString(): string
    {
        return (string) $this->transport;
    }
}

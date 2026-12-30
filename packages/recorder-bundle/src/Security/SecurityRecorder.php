<?php

declare(strict_types=1);

namespace Recorder\Bundle\Security;

use Recorder\Level;
use Recorder\RecorderInterface;
use Recorder\SpanInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Says how the authentication ended and whether access was denied. The user identifier is only kept at full.
 * The reason of a failure is recorded as the exception class: its message can repeat the user name.
 */
final class SecurityRecorder implements ResetInterface
{
    private ?SpanInterface $span = null;

    public function __construct(private readonly RecorderInterface $recorder)
    {
    }

    /**
     * @internal called by RecorderAuthenticatorManager
     */
    public function begin(string $firewall): SpanInterface
    {
        return $this->span = $this->recorder->startSpan('authenticate', attributes: ['symfony.security.firewall' => $firewall]);
    }

    /**
     * @internal
     */
    public function end(): void
    {
        $this->span?->end();
        $this->span = null;
    }

    #[AsEventListener]
    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $target = $this->target();
        $target?->setAttributes([
            'symfony.security.firewall' => $event->getFirewallName(),
            'symfony.security.authenticator' => $event->getAuthenticator()::class,
            'recorder.security.result' => 'success',
        ]);
        if (Level::Full === $this->recorder->level()) {
            $target?->setAttribute('user.id', $event->getUser()->getUserIdentifier());
        }
    }

    #[AsEventListener]
    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $this->target()?->setAttributes([
            'symfony.security.firewall' => $event->getFirewallName(),
            'symfony.security.authenticator' => $event->getAuthenticator()::class,
            'recorder.security.result' => 'failure',
            'recorder.security.failure' => $event->getException()::class,
        ]);
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 1024)]
    public function onKernelException(ExceptionEvent $event): void
    {
        if ($event->isMainRequest() && $event->getThrowable() instanceof AccessDeniedException) {
            ($this->recorder->spans()[0] ?? null)?->setAttribute('recorder.security.access_denied', true);
        }
    }

    public function reset(): void
    {
        $this->span = null;
    }

    private function target(): ?SpanInterface
    {
        return $this->span ?? $this->recorder->spans()[0] ?? null;
    }
}

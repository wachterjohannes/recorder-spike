<?php

declare(strict_types=1);

namespace Recorder\Bundle\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticatorManagerInterface;
use Symfony\Component\Security\Http\Authentication\UserAuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;

/**
 * One span around the authentication of a request. It is only called when an authenticator supports the request,
 * so anonymous requests get no span. Password hashing shows up here as duration.
 */
final class RecorderAuthenticatorManager implements AuthenticatorManagerInterface, UserAuthenticatorInterface
{
    public function __construct(
        private readonly AuthenticatorManagerInterface&UserAuthenticatorInterface $manager,
        private readonly SecurityRecorder $security,
        private readonly string $firewall,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        return $this->manager->supports($request);
    }

    public function authenticateRequest(Request $request): ?Response
    {
        $this->security->begin($this->firewall);
        try {
            return $this->manager->authenticateRequest($request);
        } finally {
            $this->security->end();
        }
    }

    public function authenticateUser(UserInterface $user, AuthenticatorInterface $authenticator, Request $request, array $badges = [], array $attributes = []): ?Response
    {
        return $this->manager->authenticateUser($user, $authenticator, $request, $badges, $attributes);
    }
}

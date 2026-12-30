<?php

declare(strict_types=1);

namespace Recorder\Bundle\Tests\Fixtures;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\CacheInterface;
use Twig\Environment;

final class InstrumentedController
{
    #[Route('/cache', name: 'cache')]
    public function cache(CacheInterface $cache): Response
    {
        $cache->get('user.4711.secret', static fn (): string => 'computed');
        $cache->get('user.4711.secret', static fn (): string => 'computed');

        return new Response('ok');
    }

    #[Route('/mail', name: 'mail')]
    public function mail(MailerInterface $mailer): Response
    {
        $mailer->send((new Email())->from('shop@example.com')->to('secret@example.com')->subject('Secret subject')->text('hello'));

        return new Response('ok');
    }

    #[Route('/render', name: 'render')]
    public function render(Environment $twig): Response
    {
        return new Response($twig->render('page.html.twig', ['title' => 'Hi']));
    }

    #[Route('/dispatch', name: 'dispatch')]
    public function dispatch(MessageBusInterface $bus): Response
    {
        $bus->dispatch(new PingMessage());

        return new Response('ok');
    }

    #[Route('/admin/page', name: 'admin')]
    public function admin(): Response
    {
        return new Response('admin');
    }

    #[Route('/member/page', name: 'member')]
    public function member(): Response
    {
        return new Response('member');
    }
}

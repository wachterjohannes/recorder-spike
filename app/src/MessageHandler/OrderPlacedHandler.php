<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\OrderPlaced;
use Doctrine\DBAL\Connection;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;
use Twig\Environment;

/**
 * Runs in the worker: one query, one template, one mail.
 */
#[AsMessageHandler]
final class OrderPlacedHandler
{
    public function __construct(
        private readonly Connection $connection,
        private readonly Environment $twig,
        private readonly MailerInterface $mailer,
    ) {
    }

    public function __invoke(OrderPlaced $message): void
    {
        $title = $this->connection->fetchOne('SELECT title FROM article WHERE id = ?', [$message->articleId]);
        if (false === $title) {
            throw new \RuntimeException('Article not found');
        }
        $this->mailer->send((new Email())
            ->from('shop@example.com')
            ->to($message->email)
            ->subject('Your order: '.$title)
            ->html($this->twig->render('mail/order.html.twig', ['title' => $title])));
    }
}

<?php

declare(strict_types=1);

namespace App\Controller;

use App\Message\OrderPlaced;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\CacheInterface;
use Twig\Environment;

/**
 * Demo routes for cache, Twig, Messenger, Mailer and Security. The benchmark routes live in DemoController and do not touch these.
 */
final class ShopController
{
    public function __construct(
        private readonly Connection $connection,
        private readonly CacheInterface $cache,
        private readonly Environment $twig,
        private readonly MessageBusInterface $bus,
    ) {
    }

    /**
     * Reads the shipping rate from the cache (ten keys, so the first requests miss), renders a page with an include
     * and hands the confirmation mail to a worker. Article 999 does not exist: its message fails in the worker.
     */
    #[Route('/checkout/{id}', name: 'checkout', requirements: ['id' => '\d+'])]
    public function checkout(int $id): Response
    {
        $rate = $this->cache->get('shipping.rate.'.($id % 10), function () use ($id): float {
            // Stands in for a slow lookup.
            $comments = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM comment WHERE article_id = ?', [$id]);

            return 4.9 + $comments;
        });
        $title = $this->connection->fetchOne('SELECT title FROM article WHERE id = ?', [$id]);
        $this->bus->dispatch(new OrderPlaced($id, 'customer'.$id.'@example.com'));

        return new Response($this->twig->render('checkout.html.twig', ['title' => $title ?: 'Unknown article', 'rate' => $rate]));
    }

    #[Route('/admin/orders', name: 'admin_orders')]
    public function orders(): JsonResponse
    {
        return new JsonResponse(['articles' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM article')]);
    }
}

<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Article;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Twig\Environment;
use Symfony\Component\Routing\Attribute\Route;

final class DemoController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Environment $twig,
        private readonly Connection $connection,
        private readonly HttpClientInterface $http,
    )
    {
    }

    #[Route('/empty', name: 'empty')]
    public function empty(): JsonResponse
    {
        return new JsonResponse(['ok' => true]);
    }

    /**
     * Deliberate N+1: one query for the articles, then one lazy query per article for its comments.
     */
    #[Route('/nplus1', name: 'nplus1')]
    public function nPlusOne(): JsonResponse
    {
        $result = [];
        foreach ($this->em->getRepository(Article::class)->findAll() as $article) {
            $result[] = ['title' => $article->getTitle(), 'comments' => $article->getComments()->count()];
        }

        return new JsonResponse($result);
    }

    /**
     * Same N+1 as an HTML page, so the profiler toolbar has something to show in dev.
     */
    #[Route('/articles', name: 'articles')]
    public function articles(): Response
    {
        return new Response($this->twig->render('articles.html.twig', ['articles' => $this->em->getRepository(Article::class)->findAll()]));
    }

    /**
     * Benchmark route: 10 queries and one outgoing HTTP call. The number for the RFC.
     */
    #[Route('/typical', name: 'typical')]
    public function typical(): JsonResponse
    {
        $rows = [];
        for ($i = 1; $i <= 10; ++$i) {
            $rows[] = $this->connection->fetchAssociative('SELECT id, title FROM article WHERE id = ?', [$i]);
        }
        // A Unix socket in the benchmark: one new TCP connection per request would exhaust the ephemeral ports at 2000 req/s.
        if (!isset($_SERVER['STUB_URL'])) {
            return new JsonResponse(['rows' => $rows, 'upstream' => null]);
        }
        $options = isset($_SERVER['STUB_SOCKET']) ? ['bindto' => $_SERVER['STUB_SOCKET']] : [];
        $upstream = $this->http->request('GET', $_SERVER['STUB_URL'] ?? 'http://stub.local/', $options)->toArray();

        return new JsonResponse(['rows' => $rows, 'upstream' => $upstream]);
    }

    /**
     * Benchmark route: 5000 queries. Span cap and memory.
     */
    #[Route('/heavy', name: 'heavy')]
    public function heavy(): JsonResponse
    {
        $sum = 0;
        for ($i = 0; $i < 5000; ++$i) {
            $sum += (int) $this->connection->fetchOne('SELECT id FROM article WHERE id = ?', [($i % 200) + 1]);
        }

        return new JsonResponse(['sum' => $sum]);
    }

    #[Route('/fail', name: 'fail')]
    public function fail(): never
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->connection->fetchOne('SELECT id FROM article WHERE id = ?', [$i]);
        }
        throw new \RuntimeException('Demo failure');
    }
}

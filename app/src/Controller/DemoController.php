<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Article;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Symfony\Component\Routing\Attribute\Route;

final class DemoController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Environment $twig)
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

    #[Route('/fail', name: 'fail')]
    public function fail(): never
    {
        $this->em->getRepository(Article::class)->findOneBy(['title' => 'x']);
        throw new \RuntimeException('Demo failure');
    }
}

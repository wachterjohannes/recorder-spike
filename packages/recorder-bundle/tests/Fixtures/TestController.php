<?php

declare(strict_types=1);

namespace Recorder\Bundle\Tests\Fixtures;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class TestController
{
    public function __construct(private readonly Connection $connection)
    {
    }

    #[Route('/nplus1', name: 'nplus1')]
    public function nPlusOne(): Response
    {
        $this->connection->executeStatement('CREATE TABLE article (id INTEGER PRIMARY KEY, title TEXT)');
        $this->connection->executeStatement('CREATE TABLE comment (id INTEGER PRIMARY KEY, article_id INTEGER, body TEXT)');
        for ($i = 1; $i <= 8; ++$i) {
            $this->connection->executeStatement('INSERT INTO article (id, title) VALUES (?, ?)', [$i, 'a'.$i]);
        }
        $count = 0;
        foreach ($this->connection->fetchAllAssociative('SELECT id, title FROM article') as $article) {
            $count += \count($this->connection->fetchAllAssociative('SELECT * FROM comment WHERE article_id = ?', [$article['id']]));
        }

        return new Response('comments: '.$count);
    }

    #[Route('/boom', name: 'boom')]
    public function boom(): Response
    {
        $this->connection->fetchOne('SELECT 1');
        throw new \LogicException('boom');
    }
}

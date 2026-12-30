<?php

declare(strict_types=1);

namespace Recorder\Bundle\Tests\Fixtures;

use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class PingHandler
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function __invoke(PingMessage $message): void
    {
        $this->connection->executeQuery('SELECT 1');
        if ($message->fail) {
            throw new \DomainException('handler failed for secret@example.com');
        }
    }
}

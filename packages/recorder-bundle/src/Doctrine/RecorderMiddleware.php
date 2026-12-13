<?php

declare(strict_types=1);

namespace Recorder\Bundle\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Middleware\ConnectionNameAwareInterface;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Recorder\RecorderInterface;

final class RecorderMiddleware implements Middleware, ConnectionNameAwareInterface
{
    private string $connectionName = 'default';

    public function __construct(
        private readonly RecorderInterface $recorder,
        private readonly StatementCounter $counter,
        private readonly int $textLimit = 2048,
        private readonly int $callerAfter = 3,
    ) {
    }

    public function setConnectionName(string $name): void
    {
        $this->connectionName = $name;
    }

    public function wrap(Driver $driver): Driver
    {
        return new RecorderDriver($driver, $this->recorder, $this->counter, $this->textLimit, $this->callerAfter, $this->connectionName);
    }
}

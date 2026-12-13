<?php

declare(strict_types=1);

namespace Recorder\Bundle\Doctrine;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Recorder\RecorderInterface;

final class RecorderDriver extends AbstractDriverMiddleware
{
    public function __construct(
        Driver $driver,
        private readonly RecorderInterface $recorder,
        private readonly StatementCounter $counter,
        private readonly int $textLimit,
        private readonly int $callerAfter,
        private readonly string $connectionName = 'default',
    ) {
        parent::__construct($driver);
    }

    public function connect(#[\SensitiveParameter] array $params): Connection
    {
        $system = match ($params['driver'] ?? '') {
            'pdo_sqlite', 'sqlite3' => 'sqlite',
            'pdo_mysql', 'mysqli' => 'mysql',
            'pdo_pgsql', 'pgsql' => 'postgresql',
            default => 'other_sql',
        };

        return new RecorderConnection(parent::connect($params), $this->recorder, $this->counter, $system, $this->textLimit, $this->callerAfter, $this->connectionName);
    }
}

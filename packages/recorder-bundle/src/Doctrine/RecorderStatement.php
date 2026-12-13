<?php

declare(strict_types=1);

namespace Recorder\Bundle\Doctrine;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final class RecorderStatement extends AbstractStatementMiddleware
{
    public function __construct(Statement $statement, private readonly RecorderConnection $connection, private readonly string $sql)
    {
        parent::__construct($statement);
    }

    public function execute(): Result
    {
        $span = $this->connection->start($this->sql);
        try {
            return parent::execute();
        } catch (\Throwable $e) {
            $span->recordException($e);
            throw $e;
        } finally {
            $span->end();
        }
    }
}

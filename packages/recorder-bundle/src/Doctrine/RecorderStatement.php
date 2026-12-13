<?php

declare(strict_types=1);

namespace Recorder\Bundle\Doctrine;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;

final class RecorderStatement extends AbstractStatementMiddleware
{
    public function __construct(Statement $statement, private readonly RecorderConnection $connection, private readonly string $sql)
    {
        parent::__construct($statement);
    }

    /** @var array<int|string, mixed> */
    private array $params = [];
    /** @var array<int|string, ParameterType> */
    private array $types = [];

    public function bindValue(int|string $param, mixed $value, ParameterType $type): void
    {
        $this->params[$param] = $value;
        $this->types[$param] = $type;
        parent::bindValue($param, $value, $type);
    }

    public function execute(): Result
    {
        $span = $this->connection->start($this->sql, false, $this->params, $this->types);
        try {
            return parent::execute();
        } catch (\Throwable $e) {
            // Driver messages carry values ("Duplicate entry 'x@y'"), so no message, same as in RecorderConnection.
            $span->recordException($e, withMessage: false, withTrace: false);
            throw $e;
        } finally {
            $span->end();
        }
    }
}

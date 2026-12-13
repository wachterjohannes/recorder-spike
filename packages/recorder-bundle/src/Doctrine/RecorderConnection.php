<?php

declare(strict_types=1);

namespace Recorder\Bundle\Doctrine;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Recorder\RecorderInterface;
use Recorder\SpanInterface;
use Recorder\SpanKind;

final class RecorderConnection extends AbstractConnectionMiddleware
{
    public function __construct(
        Connection $connection,
        private readonly RecorderInterface $recorder,
        private readonly StatementCounter $counter,
        private readonly string $system,
        private readonly int $textLimit,
        private readonly int $callerAfter,
    ) {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        return new RecorderStatement(parent::prepare($sql), $this, $sql);
    }

    public function query(string $sql): Result
    {
        $span = $this->start($sql);
        try {
            return parent::query($sql);
        } catch (\Throwable $e) {
            $span->recordException($e);
            throw $e;
        } finally {
            $span->end();
        }
    }

    public function exec(string $sql): int|string
    {
        $span = $this->start($sql);
        try {
            return parent::exec($sql);
        } catch (\Throwable $e) {
            $span->recordException($e);
            throw $e;
        } finally {
            $span->end();
        }
    }

    /**
     * @internal
     */
    public function start(string $sql): SpanInterface
    {
        if (!$this->recorder->isRecording()) {
            return $this->recorder->startSpan('');
        }
        $operation = strtoupper(strtok(ltrim($sql), " \t\n\r(") ?: 'QUERY');
        $attributes = [
            'db.system.name' => $this->system,
            'db.operation.name' => $operation,
            'db.query.text' => \strlen($sql) > $this->textLimit ? substr($sql, 0, $this->textLimit).'…' : $sql,
        ];
        if ($this->counter->increment($sql) === $this->callerAfter) {
            $attributes += $this->caller();
        }

        return $this->recorder->startSpan($operation, SpanKind::Client, $attributes);
    }

    /**
     * The call site in application code: the first frame whose file is outside Doctrine and Recorder.
     * The function that contains the call site is the callee of the next frame.
     *
     * @return array<string, string|int>
     */
    private function caller(): array
    {
        $frames = debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 40);
        foreach ($frames as $i => $frame) {
            $file = $frame['file'] ?? null;
            if (null === $file || str_contains($file, '/doctrine/') || str_starts_with($file, \dirname(__DIR__)) || str_starts_with($file, \dirname((string) (new \ReflectionClass(\Recorder\Recorder::class))->getFileName()))) {
                continue;
            }
            $function = $frames[$i + 1] ?? null;
            $name = null === $function ? '{main}' : (isset($function['class']) ? $function['class'].'::' : '').$function['function'];

            return [
                'code.function.name' => $name,
                'code.file.path' => $file,
                'code.line.number' => $frame['line'] ?? 0,
            ];
        }

        return [];
    }
}

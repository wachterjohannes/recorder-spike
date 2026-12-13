<?php

declare(strict_types=1);

namespace Recorder\Bundle\Doctrine;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;
use Recorder\Finding\SqlNormalizer;
use Recorder\Level;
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
        private readonly string $connectionName = 'default',
    ) {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        return new RecorderStatement(parent::prepare($sql), $this, $sql);
    }

    public function query(string $sql): Result
    {
        $span = $this->start($sql, true);
        try {
            return parent::query($sql);
        } catch (\Throwable $e) {
            $span->recordException($e, withMessage: false, withTrace: false);
            throw $e;
        } finally {
            $span->end();
        }
    }

    public function exec(string $sql): int|string
    {
        $span = $this->start($sql, true);
        try {
            return parent::exec($sql);
        } catch (\Throwable $e) {
            $span->recordException($e, withMessage: false, withTrace: false);
            throw $e;
        } finally {
            $span->end();
        }
    }

    /**
     * @param array<int|string, mixed>         $params only collected at level full
     * @param array<int|string, ParameterType> $types
     *
     * @internal
     */
    public function start(string $sql, bool $inline = false, array $params = [], array $types = []): SpanInterface
    {
        if (!$this->recorder->isRecording()) {
            return $this->recorder->startSpan('');
        }
        $operation = 1 === preg_match('/^\s*\(?\s*([A-Za-z]+)/', $sql, $m) ? strtoupper($m[1]) : 'QUERY';
        // query() and exec() carry inline values. Prepared statements have none.
        if ($inline) {
            $sql = SqlNormalizer::normalize($sql);
        }
        $attributes = [
            'db.system.name' => $this->system,
            'db.operation.name' => $operation,
            'db.query.text' => \strlen($sql) > $this->textLimit ? substr($sql, 0, $this->textLimit).'…' : $sql,
        ];
        if ('default' !== $this->connectionName) {
            $attributes['recorder.db.connection'] = $this->connectionName;
        }
        if (Level::Full === $this->recorder->level()) {
            foreach ($params as $key => $value) {
                $attributes['db.query.parameter.'.$key] = \is_scalar($value) || null === $value ? $value : '['.get_debug_type($value).']';
            }
            foreach ($types as $key => $type) {
                $attributes['recorder.db.parameter_type.'.$key] = $type->name;
            }
            $attributes['recorder.db.backtrace'] = $this->backtrace();
        }
        if ($this->counter->increment($sql) === $this->callerAfter) {
            $attributes += $this->caller();
        }

        return $this->recorder->startSpan($operation, SpanKind::Client, $attributes);
    }

    /**
     * Frames above the middleware, without arguments, as the Doctrine panel shows them.
     */
    private function backtrace(): string
    {
        $frames = [];
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 60) as $frame) {
            if (isset($frame['file']) && str_starts_with($frame['file'], \dirname(__DIR__))) {
                continue;
            }
            $frames[] = $frame;
        }

        return json_encode($frames, \JSON_PARTIAL_OUTPUT_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]';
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
            if (null === $file || str_contains($file, '/vendor/doctrine/') || str_starts_with($file, \dirname(__DIR__)) || str_starts_with($file, \dirname((string) (new \ReflectionClass(\Recorder\Recorder::class))->getFileName()))) {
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

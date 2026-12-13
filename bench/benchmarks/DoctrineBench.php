<?php

declare(strict_types=1);

namespace Recorder\Bench;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PhpBench\Attributes as Bench;
use Recorder\Bundle\Doctrine\RecorderMiddleware;
use Recorder\Bundle\Doctrine\StatementCounter;
use Recorder\NullRecorder;
use Recorder\Recorder;
use Recorder\RecorderInterface;

/**
 * One rev is 100 executions of one prepared SELECT ... WHERE id = ? on SQLite in memory.
 * The Recorder variant runs inside one trace per rev and calls finish() at the end.
 * Divide the time by 100 for the cost per query.
 */
#[Bench\Warmup(1), Bench\Iterations(15), Bench\Revs(100), Bench\OutputTimeUnit('microseconds')]
final class DoctrineBench
{
    private const QUERIES = 100;
    private const SQL = 'SELECT id, name FROM item WHERE id = ?';

    private Connection $conn;
    private ?RecorderInterface $recorder = null;
    private StatementCounter $counter;

    private function connect(?RecorderInterface $recorder): void
    {
        $config = new Configuration();
        $this->counter = new StatementCounter();
        $this->recorder = $recorder;
        if (null !== $recorder) {
            $config->setMiddlewares([new RecorderMiddleware($recorder, $this->counter)]);
        }
        $this->conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $this->conn->executeStatement('CREATE TABLE item (id INTEGER PRIMARY KEY, name TEXT)');
        for ($i = 1; $i <= self::QUERIES; ++$i) {
            $this->conn->executeStatement('INSERT INTO item (id, name) VALUES (?, ?)', [$i, 'name'.$i]);
        }
    }

    public function setUpPlain(): void
    {
        $this->connect(null);
    }

    public function setUpNull(): void
    {
        $this->connect(new NullRecorder());
    }

    public function setUpRecorder(): void
    {
        $this->connect(new Recorder(maxSpans: self::QUERIES + 10));
    }

    private function run(): void
    {
        $stmt = $this->conn->prepare(self::SQL);
        for ($i = 1; $i <= self::QUERIES; ++$i) {
            $stmt->bindValue(1, $i);
            $stmt->executeQuery()->fetchAssociative();
        }
    }

    #[Bench\BeforeMethods('setUpPlain')]
    public function benchWithoutMiddleware(): void
    {
        $this->run();
    }

    #[Bench\BeforeMethods('setUpNull')]
    public function benchMiddlewareNullRecorder(): void
    {
        $this->run();
    }

    #[Bench\BeforeMethods('setUpRecorder')]
    public function benchMiddlewareRecorder(): void
    {
        $this->counter->reset();
        $this->recorder->startTrace('cli', 'bench');
        $this->run();
        $this->recorder->finish();
    }
}

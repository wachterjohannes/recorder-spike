<?php

declare(strict_types=1);

namespace Recorder\Bundle\Tests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Recorder\Bundle\Doctrine\RecorderMiddleware;
use Recorder\Bundle\Doctrine\StatementCounter;
use Recorder\Recorder;
use Recorder\Sampler;

/**
 * Database faults of the findings plan, against a real Postgres (devbox compose, port from RECORDER_TEST_PG_PORT).
 */
final class PostgresFaultTest extends TestCase
{
    private Connection $connection;
    private Recorder $recorder;

    protected function setUp(): void
    {
        $this->recorder = new Recorder();
        $config = new Configuration();
        $config->setMiddlewares([new RecorderMiddleware($this->recorder, new StatementCounter())]);
        try {
            $this->connection = DriverManager::getConnection([
                'driver' => 'pdo_pgsql', 'host' => '127.0.0.1', 'port' => (int) (getenv('RECORDER_TEST_PG_PORT') ?: 36260),
                'user' => 'postgres', 'password' => 'recorder', 'dbname' => 'recorder',
            ], $config);
            $this->connection->executeQuery('SELECT 1')->fetchOne();
        } catch (\Throwable $e) {
            self::markTestSkipped('Postgres not reachable: '.$e->getMessage());
        }
        $this->recorder->finish();
    }

    public function testSlowQueryKeepsItsRealDurationAndIsKeptBySampling(): void
    {
        $root = $this->recorder->startTrace('http', 'GET slow');
        $this->connection->fetchOne('SELECT pg_sleep(0.3)');
        $root->end();
        $trace = $this->recorder->finish();
        self::assertNotNull($trace);

        self::assertGreaterThan(290, $trace->spans[1]->durationNs() / 1e6);
        self::assertTrue((new Sampler(0.0, 200.0))->keep($trace), 'kept by the slow threshold although the rate is 0');
        self::assertFalse((new Sampler(0.0, 2000.0))->keep($trace));
    }

    public function testQueryTimeoutEndsWithAnErrorAndTheRealDuration(): void
    {
        $this->connection->executeStatement('SET statement_timeout = 100');
        $root = $this->recorder->startTrace('http', 'GET timeout');
        try {
            $this->connection->fetchOne('SELECT pg_sleep(2)');
            self::fail('Expected a timeout.');
        } catch (\Throwable) {
        }
        $root->end();
        $trace = $this->recorder->finish();
        self::assertNotNull($trace);

        self::assertSame('error', $trace->toArray()['spans'][1]['status']);
        $ms = $trace->spans[1]->durationNs() / 1e6;
        self::assertGreaterThan(90, $ms);
        self::assertLessThan(1000, $ms);
        self::assertArrayNotHasKey('recorder.unclosed', $trace->spans[1]->attributes());
        $this->connection->executeStatement('SET statement_timeout = 0');
    }

    public function testUniqueViolationIsAnErrorSpanAndTheTraceContinues(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS rec_fault');
        $this->connection->executeStatement('CREATE TABLE rec_fault (id int primary key, email text)');
        $this->connection->executeStatement('INSERT INTO rec_fault VALUES (1, ?)', ['a@example.com']);
        $root = $this->recorder->startTrace('http', 'GET dup');
        try {
            $this->connection->executeStatement('INSERT INTO rec_fault VALUES (1, ?)', ['secret@example.com']);
            self::fail('Expected a unique violation.');
        } catch (\Throwable) {
        }
        $this->connection->fetchOne('SELECT 1');
        $root->end();
        $trace = $this->recorder->finish();
        self::assertNotNull($trace);
        $data = $trace->toArray();

        self::assertSame('error', $data['spans'][1]['status']);
        self::assertSame('ok', $data['spans'][2]['status']);
        self::assertStringNotContainsString('secret@example.com', json_encode($data, \JSON_THROW_ON_ERROR), 'the driver message carries the value and is not recorded');
        $this->connection->executeStatement('DROP TABLE rec_fault');
    }

    public function testInvalidSqlIsAnErrorSpan(): void
    {
        $root = $this->recorder->startTrace('http', 'GET bad');
        try {
            $this->connection->executeQuery('SELEC nothing');
        } catch (\Throwable) {
        }
        $root->end();

        self::assertSame('error', $this->recorder->finish()?->toArray()['spans'][1]['status']);
    }
}

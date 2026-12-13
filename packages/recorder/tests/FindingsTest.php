<?php

declare(strict_types=1);

namespace Recorder\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Recorder\Finding\FindingsDetector;
use Recorder\Finding\SqlNormalizer;

final class FindingsTest extends TestCase
{
    #[DataProvider('statements')]
    public function testNormalize(string $in, string $out): void
    {
        self::assertSame($out, SqlNormalizer::normalize($in));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function statements(): iterable
    {
        yield 'numbers' => ['SELECT * FROM c WHERE a = 12', 'SELECT * FROM c WHERE a = ?'];
        yield 'strings' => ["SELECT * FROM c WHERE n = 'it''s'", 'SELECT * FROM c WHERE n = ?'];
        yield 'in list' => ['SELECT 1 FROM c WHERE id IN (1, 2, 3)', 'SELECT ? FROM c WHERE id IN (?)'];
        yield 'whitespace' => ["SELECT *\n  FROM c", 'SELECT * FROM c'];
        yield 'placeholder' => ['SELECT * FROM c WHERE a = ?', 'SELECT * FROM c WHERE a = ?'];
    }

    public function testFindsNPlusOneUnderOneParent(): void
    {
        $spans = [$this->span('r', null, 'GET /', null)];
        for ($i = 1; $i <= 6; ++$i) {
            $spans[] = $this->span('q'.$i, 'r', 'SELECT', 'SELECT * FROM comment WHERE article_id = '.$i, 1_000_000);
        }
        $spans[] = $this->span('x', 'r', 'SELECT', 'SELECT * FROM article', 1_000_000);
        $spans[2]['attributes']['code.function.name'] = 'App\\C::list';
        $spans[2]['attributes']['code.line.number'] = 42;

        $findings = (new FindingsDetector())->detect(['spans' => $spans]);

        self::assertSame('n_plus_one', $findings[0]['type']);
        self::assertSame(6, $findings[0]['repetitions']);
        self::assertSame('SELECT * FROM comment WHERE article_id = ?', $findings[0]['query']);
        self::assertSame('App\\C::list', $findings[0]['caller']['code.function.name']);
    }

    public function testNoFindingBelowTheThreshold(): void
    {
        $spans = [$this->span('r', null, 'GET /', null)];
        for ($i = 1; $i <= 4; ++$i) {
            $spans[] = $this->span('q'.$i, 'r', 'SELECT', 'SELECT 1 WHERE a = '.$i, 1);
        }

        $types = array_column((new FindingsDetector())->detect(['spans' => $spans]), 'type');

        self::assertNotContains('n_plus_one', $types);
    }

    /**
     * @return array<string, mixed>
     */
    private function span(string $id, ?string $parent, string $name, ?string $sql, int $duration = 10_000_000): array
    {
        return [
            'spanId' => $id, 'parentId' => $parent, 'name' => $name, 'kind' => 'internal', 'start' => 0,
            'duration' => $duration, 'status' => 'ok',
            'attributes' => null === $sql ? [] : ['db.query.text' => $sql],
        ];
    }
}

<?php

declare(strict_types=1);

namespace Recorder\Tests;

use PHPUnit\Framework\TestCase;
use Recorder\Level;
use Recorder\Recorder;
use Recorder\SpanKind;

final class RecorderTest extends TestCase
{
    public function testBuildsATreeWithW3cIds(): void
    {
        $recorder = new Recorder();
        $root = $recorder->startTrace('http', 'GET /');
        $a = $recorder->startSpan('A', SpanKind::Client);
        $b = $recorder->startSpan('B');
        $b->end();
        $a->end();
        $root->end();
        $data = $recorder->finish()?->toArray();

        self::assertNotNull($data);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $data['traceId']);
        self::assertCount(3, $data['spans']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $data['spans'][0]['spanId']);
        self::assertNull($data['spans'][0]['parentId']);
        self::assertSame($data['spans'][0]['spanId'], $data['spans'][1]['parentId']);
        self::assertSame($data['spans'][1]['spanId'], $data['spans'][2]['parentId']);
        self::assertSame('minimal', $data['level']);
    }

    public function testSpanCapCountsDroppedSpans(): void
    {
        $recorder = new Recorder(Level::Minimal, 3);
        $recorder->startTrace('http', 'GET /');
        for ($i = 0; $i < 10; ++$i) {
            $recorder->startSpan('q')->end();
        }
        $data = $recorder->finish()?->toArray();

        self::assertNotNull($data);
        self::assertCount(3, $data['spans']);
        self::assertSame(8, $data['droppedSpans']);
    }

    public function testUnclosedSpansAreClosedAndMarked(): void
    {
        $recorder = new Recorder();
        $recorder->startTrace('http', 'GET /')->end();
        $recorder->startSpan('never ended');
        $data = $recorder->finish()?->toArray();

        self::assertNotNull($data);
        self::assertTrue($data['spans'][1]['attributes']['recorder.unclosed']);
    }

    public function testExceptionMarksTheTraceAsError(): void
    {
        $recorder = new Recorder();
        $root = $recorder->startTrace('http', 'GET /');
        $root->recordException(new \RuntimeException('boom'));
        $root->end();
        $data = $recorder->finish()?->toArray();

        self::assertNotNull($data);
        self::assertSame('error', $data['status']);
        self::assertSame(\RuntimeException::class, $data['spans'][0]['attributes']['exception.type']);
        self::assertArrayHasKey('exception.stacktrace', $data['spans'][0]['attributes']);
    }

    public function testNoStateLeaksIntoTheNextTrace(): void
    {
        $recorder = new Recorder();
        $recorder->startTrace('http', 'one');
        $recorder->startSpan('x');
        $recorder->reset();
        self::assertFalse($recorder->isRecording());
        $recorder->startTrace('http', 'two')->end();
        $data = $recorder->finish()?->toArray();

        self::assertNotNull($data);
        self::assertCount(1, $data['spans']);
    }

    public function testSpansOutsideATraceAreNull(): void
    {
        $recorder = new Recorder();
        $recorder->startSpan('x')->setAttribute('a', 1)->end();

        self::assertNull($recorder->finish());
    }
}

<?php

declare(strict_types=1);

namespace Recorder\Tests;

use PHPUnit\Framework\TestCase;
use Recorder\Recorder;
use Recorder\Sampler;
use Recorder\Trace;

final class SamplerTest extends TestCase
{
    public function testErrorsAreAlwaysKept(): void
    {
        $sampler = new Sampler(0.0);

        self::assertTrue($sampler->keep($this->trace(error: true)));
        self::assertFalse($sampler->keep($this->trace()));
    }

    public function testSlowTracesAreKept(): void
    {
        $sampler = new Sampler(0.0, 5.0);

        self::assertTrue($sampler->keep($this->trace(sleepMs: 8)));
        self::assertFalse($sampler->keep($this->trace()));
    }

    public function testRateIsRoughlyHonoured(): void
    {
        mt_srand(42);
        $sampler = new Sampler(0.25);
        $trace = $this->trace();
        $kept = 0;
        for ($i = 0; $i < 4000; ++$i) {
            $kept += $sampler->keep($trace) ? 1 : 0;
        }

        self::assertEqualsWithDelta(1000, $kept, 120);
        self::assertTrue((new Sampler(1.0))->keep($trace));
    }

    private function trace(bool $error = false, int $sleepMs = 0): Trace
    {
        $recorder = new Recorder();
        $root = $recorder->startTrace('http', 'GET');
        if ($error) {
            $root->setError();
        }
        if ($sleepMs > 0) {
            usleep($sleepMs * 1000);
        }
        $root->end();
        $trace = $recorder->finish();
        self::assertInstanceOf(Trace::class, $trace);

        return $trace;
    }
}

<?php

declare(strict_types=1);

namespace Recorder\Bench;

use PhpBench\Attributes as Bench;
use Recorder\NullRecorder;
use Recorder\Recorder;
use Recorder\SpanKind;
use Recorder\Store\FilesystemStore;
use Recorder\Trace;

require_once __DIR__.'/bench-support.php';

/**
 * One rev is one whole trace with N spans. Divide the time by N for the cost per span.
 */
#[Bench\Warmup(1), Bench\Iterations(15), Bench\OutputTimeUnit('microseconds')]
final class RecorderBench
{
    private Trace $trace;
    private string $dir = '';
    private FilesystemStore $store;

    /**
     * @return \Generator<string, array{spans: int}>
     */
    public function provideSpans(): \Generator
    {
        yield '100' => ['spans' => 100];
        yield '1000' => ['spans' => 1000];
        yield '10000' => ['spans' => 10000];
    }

    /** @param array{spans: int} $p */
    #[Bench\ParamProviders('provideSpans'), Bench\Revs(20)]
    public function benchRecorderSpans(array $p): void
    {
        // maxSpans above N, otherwise the default of 1000 would turn spans into NullSpan.
        $recorder = new Recorder(maxSpans: $p['spans'] + 10);
        $recorder->startTrace('cli', 'bench');
        for ($i = 0; $i < $p['spans']; ++$i) {
            $recorder->startSpan('span', SpanKind::Internal, bench_attributes($i))->end();
        }
        $recorder->finish();
    }

    /** @param array{spans: int} $p */
    #[Bench\ParamProviders('provideSpans'), Bench\Revs(20)]
    public function benchNullRecorderSpans(array $p): void
    {
        $recorder = new NullRecorder();
        $recorder->startTrace('cli', 'bench');
        for ($i = 0; $i < $p['spans']; ++$i) {
            $recorder->startSpan('span', SpanKind::Internal, bench_attributes($i))->end();
        }
        $recorder->finish();
    }

    /** @param array{spans: int} $p */
    public function setUpTrace(array $p): void
    {
        $recorder = new Recorder(maxSpans: $p['spans'] + 10);
        $recorder->startTrace('cli', 'bench');
        for ($i = 0; $i < $p['spans']; ++$i) {
            $recorder->startSpan('span', SpanKind::Internal, bench_attributes($i))->end();
        }
        $this->trace = $recorder->finish();
    }

    /** @param array{spans: int} $p */
    #[Bench\BeforeMethods('setUpTrace'), Bench\ParamProviders('provideSpans'), Bench\Revs(20)]
    public function benchToArrayJsonEncode(array $p): void
    {
        json_encode($this->trace->toArray(), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }

    /** @param array{spans: int} $p */
    #[Bench\BeforeMethods('setUpTrace'), Bench\ParamProviders('provideSpans'), Bench\Revs(20)]
    public function benchToArrayOnly(array $p): void
    {
        $this->trace->toArray();
    }

    /** @param array{spans: int} $p */
    public function setUpStore(array $p): void
    {
        $this->setUpTrace($p);
        $this->dir = sys_get_temp_dir().'/recorder-bench-'.bin2hex(random_bytes(4));
        $this->store = new FilesystemStore($this->dir);
    }

    public function tearDownStore(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    /** @param array{spans: int} $p */
    #[Bench\BeforeMethods('setUpStore'), Bench\AfterMethods('tearDownStore'), Bench\ParamProviders('provideSpans'), Bench\Revs(10)]
    public function benchFilesystemStoreWrite(array $p): void
    {
        $this->store->write($this->trace);
    }
}

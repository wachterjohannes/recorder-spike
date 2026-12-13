<?php

declare(strict_types=1);

namespace Recorder\Bundle\Tests;

use PHPUnit\Framework\TestCase;
use Recorder\Bundle\Profiler\RecorderProfilerStorage;
use Recorder\Level;
use Recorder\Recorder;
use Recorder\Sampler;
use Recorder\Store\FilesystemStore;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;
use Symfony\Component\HttpKernel\Profiler\Profile;

final class MinimalPrivacyTest extends TestCase
{
    public function testMinimalKeepsNoCollectorDumpNoQueryNoIp(): void
    {
        $recorder = new Recorder(Level::Minimal);
        $recorder->startTrace('http', 'GET x');
        $storage = new RecorderProfilerStorage($recorder, static fn () => new FilesystemStore(sys_get_temp_dir().'/rec-min-'.bin2hex(random_bytes(3))));
        $profile = new Profile('abc123');
        $profile->setIp('203.0.113.9');
        $profile->setMethod('POST');
        $profile->setUrl('http://x.test/reset?token=SECRET');
        $collector = new class extends DataCollector {
            public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
            {
                $this->data = ['password' => 'hunter2'];
            }

            public function getName(): string
            {
                return 'leaky';
            }
        };
        $collector->collect(new Request(), new Response());
        $profile->addCollector($collector);

        self::assertTrue($storage->write($profile));
        $trace = $recorder->finish();
        self::assertNotNull($trace);
        $json = json_encode($trace->toArray(), \JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString('SECRET', $json);
        self::assertStringNotContainsString('203.0.113.9', $json);
        self::assertStringNotContainsString('hunter2', $json);
        self::assertStringNotContainsString(base64_encode('hunter2'), $json);
        self::assertSame(['profile'], array_column($trace->snapshots, 'type'));
    }

    public function testTraceWithAProfileTokenSurvivesSampling(): void
    {
        $recorder = new Recorder();
        $recorder->startTrace('http', 'GET x')->end();
        $recorder->addSnapshot('profile', ['token' => 't']);
        $trace = $recorder->finish();
        self::assertNotNull($trace);

        self::assertTrue((new Sampler(0.0))->keep($trace));
    }
}

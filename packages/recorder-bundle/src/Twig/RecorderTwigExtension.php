<?php

declare(strict_types=1);

namespace Recorder\Bundle\Twig;

use Recorder\RecorderInterface;
use Recorder\SpanInterface;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\ProfilerExtension;
use Twig\Profiler\Profile;

/**
 * One span per rendered template, includes and parents too. Blocks and macros are left out.
 * Twig calls enter() and leave() from the compiled templates. The profile tree of the parent class is not built:
 * it would grow for the whole life of a worker.
 */
final class RecorderTwigExtension extends ProfilerExtension implements ResetInterface
{
    /** @var \SplObjectStorage<Profile, SpanInterface> */
    private \SplObjectStorage $spans;

    public function __construct(private readonly RecorderInterface $recorder)
    {
        parent::__construct(new Profile());
        $this->spans = new \SplObjectStorage();
    }

    public function enter(Profile $profile): void
    {
        if ($profile->isTemplate() && $this->recorder->isRecording()) {
            $this->spans[$profile] = $this->recorder->startSpan('render '.$profile->getName(), attributes: ['recorder.twig.template' => $profile->getName()]);
        }
    }

    public function leave(Profile $profile): void
    {
        if (isset($this->spans[$profile])) {
            $this->spans[$profile]->end();
            unset($this->spans[$profile]);
        }
    }

    public function reset(): void
    {
        $this->spans = new \SplObjectStorage();
    }
}

<?php

declare(strict_types=1);

namespace Recorder;

/**
 * Tail sampling: the decision is made when the trace is finished.
 * Errors are always kept. Slow traces are kept. The rest by rate.
 */
final class Sampler
{
    /**
     * @param float $rate            share of ordinary traces to keep, 0.0 to 1.0
     * @param float $slowThresholdMs traces at or above this duration are always kept, 0 switches it off
     */
    public function __construct(
        private readonly float $rate = 1.0,
        private readonly float $slowThresholdMs = 0.0,
    ) {
    }

    public function keep(Trace $trace): bool
    {
        if ($trace->error) {
            return true;
        }
        // The toolbar shows a token for this trace. Dropping it would leave a link to a missing profile.
        foreach ($trace->snapshots as $snapshot) {
            if ('profile' === $snapshot['type']) {
                return true;
            }
        }
        if ($this->slowThresholdMs > 0.0 && $trace->durationNs / 1e6 >= $this->slowThresholdMs) {
            return true;
        }
        if ($this->rate >= 1.0) {
            return true;
        }
        if ($this->rate <= 0.0) {
            return false;
        }

        return mt_rand() / mt_getrandmax() < $this->rate;
    }
}

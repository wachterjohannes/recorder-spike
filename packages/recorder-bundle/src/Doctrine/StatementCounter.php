<?php

declare(strict_types=1);

namespace Recorder\Bundle\Doctrine;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Counts repetitions of the same SQL text inside one trace. Used to take one caller frame from the n-th repetition.
 */
final class StatementCounter implements ResetInterface
{
    /** @var array<string, int> */
    private array $counts = [];

    public function increment(string $sql): int
    {
        return $this->counts[$sql] = ($this->counts[$sql] ?? 0) + 1;
    }

    public function reset(): void
    {
        $this->counts = [];
    }
}

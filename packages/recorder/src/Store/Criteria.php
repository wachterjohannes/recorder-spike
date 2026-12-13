<?php

declare(strict_types=1);

namespace Recorder\Store;

final class Criteria
{
    public function __construct(
        public readonly ?string $type = null,
        public readonly ?string $route = null,
        public readonly ?string $status = null,
        public readonly ?float $slowerThanMs = null,
        public readonly ?\DateTimeImmutable $since = null,
        public readonly int $limit = 20,
        public readonly ?string $profileToken = null,
    ) {
    }
}

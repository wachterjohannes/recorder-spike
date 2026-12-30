<?php

declare(strict_types=1);

namespace App\Message;

final class OrderPlaced
{
    public function __construct(public readonly int $articleId, public readonly string $email)
    {
    }
}

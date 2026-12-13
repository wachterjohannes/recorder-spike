<?php

declare(strict_types=1);

/**
 * Four short string attributes, built per call so that no constant array is shared between spans.
 *
 * @return array<string, string>
 */
function bench_attributes(int $i): array
{
    return [
        'db.system' => 'sqlite',
        'http.method' => 'GET',
        'route' => 'r'.$i,
        'user' => 'u'.($i % 50),
    ];
}

<?php

declare(strict_types=1);

namespace App\Tus;

final readonly class TusResponse
{
    /** @param  array<non-empty-string, string>  $headers */
    public function __construct(public int $status, public array $headers = [], public string $body = '') {}
}

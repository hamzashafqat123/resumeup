<?php

declare(strict_types=1);

namespace App\Tus;

use App\Uploads\Body;

/** A request body that PHP offers as a stream, such as php://input. Reading from one cannot be interrupted. */
final class StreamBody implements Body
{
    private int $received = 0;

    /** @param  resource  $stream */
    public function __construct(private readonly mixed $stream, private readonly ?int $length) {}

    public function read(?float $patience = null): ?string
    {
        $bytes = fread($this->stream, 65_536);
        if ($bytes === false || $bytes === '') {
            return null;
        }
        $this->received += strlen($bytes);

        return $bytes;
    }

    public function isComplete(): bool
    {
        return $this->length === null || $this->received === $this->length;
    }
}

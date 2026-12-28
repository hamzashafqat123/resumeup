<?php

declare(strict_types=1);

namespace App\Uploads;

/**
 * A file lock of the operating system. It is freed when the process ends in any way, including kill -9,
 * so nobody has to guess whether its owner is still alive.
 */
final readonly class Lock
{
    /** @param  resource  $handle */
    public function __construct(private mixed $handle) {}

    public function release(): void
    {
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
    }
}

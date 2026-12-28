<?php

declare(strict_types=1);

namespace App\Uploads;

/** Passes everything on to another disk. For disks that differ in one thing. */
abstract readonly class DiskAround implements Disk
{
    public function __construct(protected Disk $disk) {}

    public function create(string $id): void
    {
        $this->disk->create($id);
    }

    public function lock(string $id): ?Lock
    {
        return $this->disk->lock($id);
    }

    public function using(string $id): ?Lock
    {
        return $this->disk->using($id);
    }

    public function ifUnused(string $id): Lock|false|null
    {
        return $this->disk->ifUnused($id);
    }

    public function open(string $id): mixed
    {
        return $this->disk->open($id);
    }

    public function write(mixed $file, int $at, string $bytes): void
    {
        $this->disk->write($file, $at, $bytes);
    }

    public function sync(mixed $file): void
    {
        $this->disk->sync($file);
    }

    public function sha256(string $id, int $length): ?string
    {
        return $this->disk->sha256($id, $length);
    }

    public function path(string $id): string
    {
        return $this->disk->path($id);
    }

    public function remove(string $id): bool
    {
        return $this->disk->remove($id);
    }

    public function free(): float
    {
        return $this->disk->free();
    }
}

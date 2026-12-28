<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Uploads\Disk;
use App\Uploads\DiskAround;
use App\Uploads\Lock;
use Closure;

/** The real disk, which says what it is about to do and what it has done. Writes come in two halves. */
final readonly class ObservedDisk extends DiskAround
{
    /** @param  Closure(string): void  $step */
    public function __construct(Disk $disk, private Closure $step)
    {
        parent::__construct($disk);
    }

    public function lock(string $id): ?Lock
    {
        ($this->step)('before lock');
        $lock = $this->disk->lock($id);
        ($this->step)('after lock');

        return $lock;
    }

    public function write(mixed $file, int $at, string $bytes): void
    {
        $half = intdiv(strlen($bytes), 2);
        ($this->step)('before write');
        $this->disk->write($file, $at, substr($bytes, 0, $half));
        ($this->step)('half a write');
        $this->disk->write($file, $at + $half, substr($bytes, $half));
        ($this->step)('after write');
    }

    public function sync(mixed $file): void
    {
        $this->disk->sync($file);
        ($this->step)('after sync');
    }

    public function sha256(string $id, int $length): ?string
    {
        $hash = $this->disk->sha256($id, $length);
        ($this->step)('after hash');

        return $hash;
    }

    public function remove(string $id): bool
    {
        ($this->step)('before remove');
        $removed = $this->disk->remove($id);
        ($this->step)('after remove');

        return $removed;
    }
}

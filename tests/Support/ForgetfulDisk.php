<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Uploads\Disk;
use App\Uploads\DiskAround;
use ArrayObject;

/**
 * A disk that forgets what was not synced when the power goes, which is the worst that a real one may do.
 * Killing a process cannot show this: the system still writes its bytes.
 */
final readonly class ForgetfulDisk extends DiskAround
{
    /** @var ArrayObject<string, string> what would still be there */
    private ArrayObject $synced;

    public function __construct(Disk $disk)
    {
        parent::__construct($disk);
        /** @var ArrayObject<string, string> $nothing */
        $nothing = new ArrayObject;
        $this->synced = $nothing;
    }

    public function sync(mixed $file): void
    {
        parent::sync($file);
        $path = stream_get_meta_data($file)['uri'] ?? '';
        $this->synced[$path] = (string) file_get_contents($path);
    }

    /** The file has its length already, but zeros where bytes were not synced. */
    public function cutThePower(string $id): void
    {
        $path = $this->path($id);
        file_put_contents($path, str_pad($this->synced[$path] ?? '', (int) filesize($path), "\0"));
    }
}

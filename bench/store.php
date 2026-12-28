<?php

declare(strict_types=1);

/* Stores one upload in this process and prints the seconds. Usage: php bench/store.php <bytes> <sync|no sync|check> */

use App\Uploads\Body;
use App\Uploads\Creator;
use App\Uploads\Disk;
use App\Uploads\DiskAround;
use App\Uploads\Metadata;
use App\Uploads\Receiver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

require __DIR__.'/../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[$size, $how] = [(int) $argv[1], $argv[2]];

/** The real disk without fsync. And without the final check, so that only the storing is measured. */
final readonly class HastyDisk extends DiskAround
{
    public function __construct(Disk $disk, private bool $sync)
    {
        parent::__construct($disk);
    }

    public function sync(mixed $file): void
    {
        $this->sync && parent::sync($file);
    }

    public function sha256(string $id, int $length): string
    {
        return str_repeat('0', 64);
    }
}
$real = $app->make(Disk::class);
$app->instance(Disk::class, new HastyDisk($real, $how !== 'no sync'));

$body = new class($size) implements Body
{
    private string $block;

    public function __construct(private int $left)
    {
        $this->block = random_bytes(65_536);
    }

    public function read(?float $patience = null): ?string
    {
        if ($this->left === 0) {
            return null;
        }
        $bytes = substr($this->block, 0, $this->left);
        $this->left -= strlen($bytes);

        return $bytes;
    }

    public function isComplete(): bool
    {
        return $this->left === 0;
    }
};
$upload = $app->make(Creator::class)->create($size, Metadata::parse(''), 'bench');
$start = hrtime(true);
$app->make(Receiver::class)->receive($upload->id, 0, $body, $size);
if ($how === 'check') {
    $start = hrtime(true);
    $real->sha256($upload->id, $size);
}
echo (hrtime(true) - $start) / 1e9;

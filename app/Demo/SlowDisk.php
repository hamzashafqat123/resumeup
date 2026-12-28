<?php

declare(strict_types=1);

namespace App\Demo;

use App\Uploads\Disk;
use App\Uploads\DiskAround;

use function Amp\delay;

/** The real disk, slowed down so that people can watch. On request, the server dies between a write and its record. */
final readonly class SlowDisk extends DiskAround
{
    private const SECONDS_PER_WRITE = 0.12;

    private string $order;

    private string $report;

    public function __construct(Disk $disk, string $directory)
    {
        parent::__construct($disk);
        $this->order = $directory.'/demo-kill.order';
        $this->report = $directory.'/demo-kill.json';
    }

    public function orderKill(): void
    {
        touch($this->order);
    }

    /** @return ?array{upload: string, from: int, to: int} */
    public function lastKill(): ?array
    {
        return is_file($this->report) ? json_decode((string) file_get_contents($this->report), true) : null;
    }

    public function write(mixed $file, int $at, string $bytes): void
    {
        $this->disk->write($file, $at, $bytes);
        delay(self::SECONDS_PER_WRITE);
        if (is_file($this->order)) {
            unlink($this->order);
            $id = basename(stream_get_meta_data($file)['uri'] ?? '');
            file_put_contents($this->report, json_encode(['upload' => $id, 'from' => $at, 'to' => $at + strlen($bytes)], JSON_THROW_ON_ERROR));
            $this->killThisProcess();
        }
    }

    /** No shutdown functions, no destructors, no goodbye to PostgreSQL. */
    private function killThisProcess(): never
    {
        PHP_OS_FAMILY === 'Windows' ? exec('taskkill /F /PID '.getmypid()) : posix_kill((int) getmypid(), 9);
        sleep(10);
        exit(1);
    }
}

<?php

declare(strict_types=1);

namespace App\Uploads;

use RuntimeException;

use function Amp\delay;

/**
 * Three files for each upload: the data, and two empty ones that are only there to be locked.
 * Names come from our own random ids, never from the client.
 */
final readonly class LocalDisk implements Disk
{
    private const BLOCK = 1_048_576;

    public function __construct(private string $directory) {}

    public function create(string $id): void
    {
        is_dir($this->directory) || @mkdir($this->directory, 0o750, true) || is_dir($this->directory) || throw new RuntimeException('Could not create the upload directory.');
        foreach (['.lock', '.use', ''] as $suffix) {
            $file = @fopen($this->path($id).$suffix, 'x') ?: throw new RuntimeException('Could not create the files of an upload.');
            fclose($file);
        }
    }

    public function lock(string $id): ?Lock
    {
        return $this->acquire($this->path($id).'.lock', LOCK_EX);
    }

    public function using(string $id): ?Lock
    {
        return $this->acquire($this->path($id).'.use', LOCK_SH);
    }

    public function ifUnused(string $id): Lock|false|null
    {
        $handle = $this->openLock($this->path($id).'.use');
        if ($handle === null) {
            return null;
        }
        if (flock($handle, LOCK_EX | LOCK_NB)) {
            return new Lock($handle);
        }
        fclose($handle);

        return false;
    }

    public function open(string $id): mixed
    {
        // r+ never creates a file, so a removed upload cannot come back.
        $file = @fopen($this->path($id), 'r+b') ?: throw Refusal::gone('its file is missing');
        // One fwrite is one write to the system, and nothing stays in a buffer of PHP.
        stream_set_write_buffer($file, 0);

        return $file;
    }

    public function write(mixed $file, int $at, string $bytes): void
    {
        fseek($file, $at) === 0 || throw new RuntimeException("Could not seek to {$at}.");
        while ($bytes !== '') {
            $written = @fwrite($file, $bytes);
            if ($written === false || $written === 0) {
                throw Refusal::diskFull();
            }
            $bytes = substr($bytes, $written);
        }
    }

    public function sync(mixed $file): void
    {
        fsync($file) || throw new RuntimeException('The disk did not confirm the write.');
    }

    public function sha256(string $id, int $length): ?string
    {
        $file = @fopen($this->path($id), 'rb');
        if ($file === false) {
            return null;
        }
        $hash = hash_init('sha256');
        $read = 0;
        while (($bytes = fread($file, self::BLOCK)) !== false && $bytes !== '') {
            hash_update($hash, $bytes);
            $read += strlen($bytes);
            delay(0); // lets other requests of this process run; a plain wait anywhere else
        }
        fclose($file);

        return $read === $length ? hash_final($hash) : null;
    }

    public function path(string $id): string
    {
        preg_match('/^[0-9a-f]{32}$/D', $id) || throw Refusal::unknown();

        return $this->directory.DIRECTORY_SEPARATOR.$id;
    }

    public function remove(string $id): bool
    {
        $removed = true;
        foreach (['', '.use', '.lock'] as $suffix) {
            $file = $this->path($id).$suffix;
            $removed = (! file_exists($file) || @unlink($file)) && $removed;
        }

        return $removed;
    }

    public function free(): float
    {
        is_dir($this->directory) || @mkdir($this->directory, 0o750, true);

        return (float) disk_free_space($this->directory);
    }

    /** @param  1|2  $kind  LOCK_SH or LOCK_EX */
    private function acquire(string $path, int $kind): ?Lock
    {
        $handle = $this->openLock($path);
        if ($handle === null) {
            return null;
        }
        // Asking again and again, because a plain flock() would stop every other upload of this process.
        while (! flock($handle, $kind | LOCK_NB)) {
            delay(0.005);
        }

        return new Lock($handle);
    }

    /** @return ?resource */
    private function openLock(string $path): mixed
    {
        return @fopen($path, 'r+') ?: null;
    }
}

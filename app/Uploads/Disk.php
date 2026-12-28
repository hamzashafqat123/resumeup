<?php

declare(strict_types=1);

namespace App\Uploads;

/** Where the bytes are. Nothing here knows which of them count: that is recorded in the Ledger. */
interface Disk
{
    public function create(string $id): void;

    /**
     * Only one process or request at a time gets the lock of an upload. The others wait.
     *
     * @return ?Lock null if the files of this upload are gone
     */
    public function lock(string $id): ?Lock;

    /**
     * Marks an upload as in use. Any number of requests can do this together.
     *
     * @return ?Lock null if the files of this upload are gone
     */
    public function using(string $id): ?Lock;

    /** @return Lock|false|null false if a request is using the upload, null if its files are gone */
    public function ifUnused(string $id): Lock|false|null;

    /** @return resource */
    public function open(string $id): mixed;

    /** @param  resource  $file */
    public function write(mixed $file, int $at, string $bytes): void;

    /**
     * Returns when the bytes are on the disk itself, where they survive a power cut.
     *
     * @param  resource  $file
     */
    public function sync(mixed $file): void;

    /** @return ?string the SHA-256 in hex, or null if the file does not have this length */
    public function sha256(string $id, int $length): ?string;

    public function path(string $id): string;

    /** @return bool false if a file is still open somewhere and could not be removed */
    public function remove(string $id): bool;

    public function free(): float;
}

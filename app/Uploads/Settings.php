<?php

declare(strict_types=1);

namespace App\Uploads;

/** Sizes are in bytes, times in seconds. */
final readonly class Settings
{
    public function __construct(
        public int $maxSize = 5_368_709_120,
        public int $openPerClient = 20,
        /** Free disk space that no new upload may plan to use. */
        public int $keepFree = 268_435_456,
        /** This much is written, synced and recorded at once. It is also the memory that one request needs. */
        public int $piece = 1_048_576,
        /** Bytes of a slow or silent client are stored after this time, even if the piece is not full. */
        public float $saveAfter = 0.5,
        /** An unfinished upload is removed when nothing has been stored for this long. */
        public int $expireAfter = 86_400,
        /** How long a removed upload is answered with 410 instead of 404. */
        public int $rememberFor = 604_800,
    ) {}
}

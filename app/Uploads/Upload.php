<?php

declare(strict_types=1);

namespace App\Uploads;

final readonly class Upload
{
    public function __construct(
        public string $id,
        public int $length,
        /** The number of bytes that are safely stored. */
        public int $offset,
        public State $state,
        /** The Upload-Metadata header, as the client sent it. */
        public string $metadata,
        public ?string $expectedSha256,
        /** Of the stored file. Only known once the upload is finished. */
        public ?string $sha256,
        public int $expiresAt,
    ) {}
}

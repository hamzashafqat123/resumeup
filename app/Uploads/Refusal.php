<?php

declare(strict_types=1);

namespace App\Uploads;

use RuntimeException;

/** Something that the client did, or can do something about. The status codes are those of the tus protocol. */
final class Refusal extends RuntimeException
{
    private function __construct(
        public readonly string $reason,
        public readonly int $status,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function invalid(string $message): self
    {
        return new self('invalid-request', 400, $message);
    }

    public static function unknown(): self
    {
        return new self('unknown-upload', 404, 'There is no such upload.');
    }

    public static function gone(string $why): self
    {
        return new self('upload-gone', 410, "This upload is no longer here: {$why}. Start a new one.");
    }

    public static function wrongOffset(int $offset): self
    {
        return new self('wrong-offset', 409, "The upload stands at byte {$offset}. Ask with HEAD and continue from there.");
    }

    public static function takenOver(): self
    {
        return new self('taken-over', 409, 'A newer request has taken over this upload.');
    }

    public static function tooLarge(int $maximum): self
    {
        return new self('too-large', 413, "Uploads can have at most {$maximum} bytes.");
    }

    public static function pastTheEnd(int $length): self
    {
        return new self('past-the-end', 413, "The upload was announced with {$length} bytes, and this would be more.");
    }

    public static function wrongType(): self
    {
        return new self('wrong-content-type', 415, 'PATCH needs the content type application/offset+octet-stream.');
    }

    public static function tooManyOpen(int $limit): self
    {
        return new self('too-many-uploads', 429, "You have {$limit} unfinished uploads. Finish or delete one first.");
    }

    public static function checksumMismatch(string $what): self
    {
        return new self('checksum-mismatch', 460, "The {$what} does not match its checksum.");
    }

    public static function diskFull(): self
    {
        return new self('disk-full', 507, 'There is not enough disk space.');
    }
}

<?php

declare(strict_types=1);

namespace App\Uploads;

/** The Upload-Checksum header: an algorithm, a space, and the Base64 of the hash. */
final readonly class Checksum
{
    /** Names as in the tus protocol. PHP uses the same ones. */
    public const ALGORITHMS = ['sha1', 'sha256', 'md5'];

    private function __construct(public string $algorithm, public string $hash) {}

    public static function parse(string $header): self
    {
        $parts = explode(' ', $header);
        if (! in_array($parts[0], self::ALGORITHMS, true)) {
            throw Refusal::invalid('Upload-Checksum: use one of '.implode(', ', self::ALGORITHMS).'.');
        }
        $hash = base64_decode($parts[1] ?? '', true);
        if (count($parts) !== 2 || $hash === false || strlen($hash) !== strlen(hash($parts[0], '', true))) {
            throw Refusal::invalid('Upload-Checksum: this is not the Base64 of such a hash.');
        }

        return new self($parts[0], $hash);
    }
}

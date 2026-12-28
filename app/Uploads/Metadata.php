<?php

declare(strict_types=1);

namespace App\Uploads;

/**
 * The Upload-Metadata header: "key base64,key base64,key". It is kept and sent back as it came.
 * Nothing in it is ever used as a path or as a header of its own.
 */
final readonly class Metadata
{
    private const MAX_LENGTH = 4096;

    /** @param  array<string, string>  $values */
    private function __construct(public string $header, private array $values) {}

    public static function parse(string $header): self
    {
        if (strlen($header) > self::MAX_LENGTH) {
            throw Refusal::invalid('Upload-Metadata is longer than '.self::MAX_LENGTH.' bytes.');
        }
        $values = [];
        foreach ($header === '' ? [] : explode(',', $header) as $pair) {
            // Visible ASCII only, so that sending it back cannot smuggle in another header.
            if (! preg_match('~^([\x21-\x2b\x2d-\x7e]+)(?: ([A-Za-z0-9+/]*={0,2}))?$~D', $pair, $match)) {
                throw Refusal::invalid('Upload-Metadata must be a list of "key base64" pairs, separated by commas.');
            }
            $value = base64_decode($match[2] ?? '', true);
            if ($value === false || array_key_exists($match[1], $values)) {
                throw Refusal::invalid("Upload-Metadata: '{$match[1]}' is there twice or is not Base64.");
            }
            $values[$match[1]] = $value;
        }

        $metadata = new self($header, $values);
        if (isset($values['sha256']) && $metadata->sha256() === null) {
            throw Refusal::invalid("Upload-Metadata: 'sha256' must be the 64 hex digits of the hash of the whole file.");
        }

        return $metadata;
    }

    /** For people to read. It may contain anything, so never build a path from it. */
    public function filename(): string
    {
        $name = mb_substr(mb_scrub($this->values['filename'] ?? $this->values['name'] ?? ''), 0, 255);

        return str_replace("\0", '', $name);
    }

    /** What the client says the whole file hashes to, in lower case hex. The tus protocol has no field for this. */
    public function sha256(): ?string
    {
        $hash = strtolower($this->values['sha256'] ?? '');

        return preg_match('/^[0-9a-f]{64}$/D', $hash) ? $hash : null;
    }
}

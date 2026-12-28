<?php

declare(strict_types=1);

namespace App\Uploads;

/**
 * Turns an upload with all its bytes into a finished file. Any process may call this at any time and as often as it
 * likes: the last PATCH does, a HEAD does, and so does the worker if both never came. Only the first one has an effect.
 */
final readonly class Finisher
{
    public function __construct(private Ledger $ledger, private Disk $disk) {}

    /** @throws Refusal if the file is not what the client announced */
    public function finish(string $id): Upload
    {
        $lock = $this->disk->lock($id) ?? throw $this->ledger->whyNot($id);
        try {
            $upload = $this->ledger->get($id);
            if ($upload->state !== State::Received) {
                return $upload; // somebody else did it while we waited
            }
            // From the disk, not from the bytes that went by: this is about the file that others will read.
            $sha256 = $this->disk->sha256($id, $upload->length);
            $right = $sha256 !== null && hash_equals($upload->expectedSha256 ?? $sha256, $sha256);
            if ($right) {
                $this->ledger->finish($id, $sha256);

                return $this->ledger->get($id);
            }
            $this->ledger->giveUp($id, 'the file did not match its checksum');
        } finally {
            $lock->release();
        }
        if ($this->disk->remove($id)) {
            $this->ledger->filesRemoved($id);
        }

        throw Refusal::checksumMismatch('file');
    }
}

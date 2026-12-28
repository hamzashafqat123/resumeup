<?php

declare(strict_types=1);

namespace App\Uploads;

/**
 * Stores the bytes of one PATCH request. This is the core of the project.
 *
 * Three rules keep a file whole, whatever breaks and however many requests arrive for it:
 *
 * 1. The offset in the ledger moves only after the bytes before it are synced to disk. Whatever lies in the file
 *    behind the offset does not count, and the next request writes over it.
 * 2. A request first claims the upload. The newest claim wins, at once, even if the older request still hangs.
 * 3. Before each write a request takes the lock of the upload and checks that its claim still holds. The lock is
 *    never held while waiting for the network, so a dead connection cannot block anybody.
 */
final readonly class Receiver
{
    public function __construct(private Ledger $ledger, private Disk $disk, private Finisher $finisher, private Settings $settings) {}

    /**
     * @param  int  $offset  where the client wants to continue
     * @param  ?int  $announced  the number of bytes in the request, if the client said so
     */
    public function receive(string $id, int $offset, Body $body, ?int $announced = null, ?Checksum $checksum = null): Upload
    {
        $upload = $this->ledger->get($id);
        if ($offset !== $upload->offset) {
            throw Refusal::wrongOffset($upload->offset);
        }
        if ($offset + ($announced ?? 0) > $upload->length) {
            throw Refusal::pastTheEnd($upload->length);
        }
        if ($upload->state !== State::Open) {
            return $this->finisher->finish($id); // nothing left to send
        }

        // Keeps the cleaner away for as long as this request lives.
        $use = $this->disk->using($id) ?? throw $this->ledger->whyNot($id);
        try {
            $writer = bin2hex(random_bytes(8));
            if (! $this->ledger->claim($id, $offset, $writer)) {
                throw Refusal::wrongOffset($this->ledger->get($id)->offset);
            }
            $file = $this->disk->open($id);
            try {
                $checksum === null
                    ? $this->storeInPieces($upload, $writer, $file, $body)
                    : $this->storeAllOrNothing($upload, $writer, $file, $body, $checksum);
            } finally {
                fclose($file);
            }
        } finally {
            $use->release();
        }

        $upload = $this->ledger->get($id);

        return $upload->state === State::Open ? $upload : $this->finisher->finish($id);
    }

    /**
     * Each piece counts as soon as it is stored, so a connection that breaks loses nothing that arrived.
     *
     * @param  resource  $file
     */
    private function storeInPieces(Upload $upload, string $writer, mixed $file, Body $body): void
    {
        $offset = $upload->offset;
        foreach ($this->pieces($upload, $body) as $piece) {
            $end = $offset + strlen($piece);
            $this->whileWriter($upload->id, $writer, function () use ($upload, $writer, $file, $offset, $piece, $end): void {
                $this->disk->write($file, $offset, $piece);
                $this->record($upload->id, $writer, $file, $offset, $end);
            });
            $offset = $end;
        }
    }

    /**
     * With a checksum, the protocol wants the whole request or nothing. The bytes are written behind the offset,
     * and count only if the checksum is right.
     *
     * @param  resource  $file
     */
    private function storeAllOrNothing(Upload $upload, string $writer, mixed $file, Body $body, Checksum $checksum): void
    {
        $offset = $upload->offset;
        $hash = hash_init($checksum->algorithm);
        foreach ($this->pieces($upload, $body) as $piece) {
            hash_update($hash, $piece);
            $this->whileWriter($upload->id, $writer, fn () => $this->disk->write($file, $offset, $piece));
            $offset += strlen($piece);
        }
        if (! $body->isComplete()) {
            throw Refusal::invalid('The request ended early, so its checksum could not be verified. Nothing was stored.');
        }
        if (! hash_equals($checksum->hash, hash_final($hash, true))) {
            throw Refusal::checksumMismatch('request');
        }
        if ($offset > $upload->offset) {
            $this->whileWriter($upload->id, $writer, fn () => $this->record($upload->id, $writer, $file, $upload->offset, $offset));
        }
    }

    /**
     * First the disk, then the ledger. The other way round, a power cut could leave an offset without its bytes.
     *
     * @param  resource  $file
     */
    private function record(string $id, string $writer, mixed $file, int $from, int $to): void
    {
        $this->disk->sync($file);
        if (! $this->ledger->advance($id, $writer, $from, $to)) {
            throw $this->outOfTheGame($id);
        }
    }

    private function whileWriter(string $id, string $writer, callable $store): void
    {
        $lock = $this->disk->lock($id) ?? throw $this->ledger->whyNot($id);
        try {
            if (! $this->ledger->isWriter($id, $writer)) {
                throw $this->outOfTheGame($id);
            }
            $store();
        } finally {
            $lock->release();
        }
    }

    private function outOfTheGame(string $id): Refusal
    {
        return $this->ledger->find($id) === null ? $this->ledger->whyNot($id) : Refusal::takenOver();
    }

    /**
     * Collects what arrives until it is worth a write. A slow or silent client does not have to wait for that.
     *
     * @return iterable<string>
     */
    private function pieces(Upload $upload, Body $body): iterable
    {
        $left = $upload->length - $upload->offset;
        $waiting = '';
        $since = 0.0;
        do {
            $bytes = $body->read($waiting === '' ? null : $this->settings->saveAfter);
            $since = $waiting === '' ? microtime(true) : $since;
            $waiting .= $bytes;
            $left -= strlen((string) $bytes);
            if ($left < 0) {
                throw Refusal::pastTheEnd($upload->length);
            }
            while (strlen($waiting) >= $this->settings->piece) {
                yield substr($waiting, 0, $this->settings->piece);
                $waiting = substr($waiting, $this->settings->piece);
            }
            $isOver = $bytes === null || $bytes === ''; // the end, or a silence
            if ($waiting !== '' && ($isOver || microtime(true) - $since >= $this->settings->saveAfter)) {
                yield $waiting;
                $waiting = '';
            }
        } while ($bytes !== null);
    }
}

<?php

declare(strict_types=1);

namespace App\Uploads;

/** Removes uploads. First they are marked as gone, then their files are deleted, and a second try is always possible. */
final readonly class Cleaner
{
    public function __construct(private Ledger $ledger, private Disk $disk, private Finisher $finisher) {}

    public function terminate(string $id): void
    {
        $this->ledger->get($id);
        if (! $this->ledger->giveUp($id, 'it was deleted')) {
            throw $this->ledger->whyNot($id);
        }
        $this->removeFiles($id);
    }

    /** @return array{finished: int, expired: int} */
    public function run(): array
    {
        $finished = $expired = 0;
        foreach ($this->ledger->received() as $id) {
            try {
                $this->finisher->finish($id);
                $finished++;
            } catch (Refusal) {
                // Damaged or deleted, and marked as such.
                $this->ledger->find($id)?->state === State::Received && $this->ledger->giveUp($id, 'its file is missing');
            }
        }
        foreach ($this->ledger->expired() as $id) {
            // A slow request may be waiting for its next byte. As long as it lives, the upload stays.
            $alone = $this->disk->ifUnused($id);
            if ($alone === false) {
                continue;
            }
            $expired += (int) $this->ledger->expire($id);
            $alone?->release();
        }
        array_map($this->removeFiles(...), $this->ledger->goneWithFiles());
        $this->ledger->forgetOld();

        return ['finished' => $finished, 'expired' => $expired];
    }

    private function removeFiles(string $id): void
    {
        // Wait for a write that has already begun. Later ones see that the upload is gone.
        $this->disk->lock($id)?->release();
        if ($this->disk->remove($id)) {
            $this->ledger->filesRemoved($id);
        }
    }
}

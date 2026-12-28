<?php

declare(strict_types=1);

namespace App\Uploads;

final readonly class Creator
{
    public function __construct(private Ledger $ledger, private Disk $disk, private Finisher $finisher, private Settings $settings) {}

    public function create(int $length, Metadata $metadata, string $client): Upload
    {
        if ($length > $this->settings->maxSize) {
            throw Refusal::tooLarge($this->settings->maxSize);
        }
        $id = $this->ledger->add($length, $metadata, $client, $this->disk->free());
        // If the process dies here, there is an upload without files. Nobody knows its id, and it expires.
        $this->disk->create($id);

        return $length === 0 ? $this->finisher->finish($id) : $this->ledger->get($id);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Support;

/** What the protocol promises, without files, locks, pieces or a database. */
final class Model
{
    /** @var array<string, array{length: int, bytes: string, state: string}> */
    public array $uploads = [];

    /** @var list<string> */
    public array $announced = [];

    public function create(string $id, int $length): void
    {
        $this->uploads[$id] = ['length' => $length, 'bytes' => '', 'state' => 'open'];
        $this->finishIfComplete($id);
    }

    public function delete(string $id): int
    {
        if ($this->uploads[$id]['state'] === 'gone') {
            return 410;
        }
        $this->uploads[$id]['state'] = 'gone';

        return 204;
    }

    public function expire(string $id): void
    {
        if ($this->uploads[$id]['state'] === 'open') {
            $this->uploads[$id]['state'] = 'gone';
        }
    }

    /** @param  ?int  $announced  the Content-Length; more than there are bytes if the connection breaks */
    public function send(string $id, int $offset, string $bytes, ?int $announced, ?string $checksum): int
    {
        $upload = $this->uploads[$id];
        if ($upload['state'] === 'gone') {
            return 410;
        }
        if ($offset !== strlen($upload['bytes'])) {
            return 409;
        }
        if ($offset + max($announced ?? 0, strlen($bytes)) > $upload['length']) {
            return $upload['state'] === 'finished' && $announced === null ? 204 : 413;
        }
        if ($upload['state'] === 'finished') {
            return 204;
        }
        if ($checksum !== null && $announced !== null && $announced > strlen($bytes)) {
            return 400;
        }
        if ($checksum === 'wrong') {
            return 460;
        }
        $this->uploads[$id]['bytes'] .= $bytes;
        $this->finishIfComplete($id);

        return 204;
    }

    public function any(): string
    {
        return (string) array_rand($this->uploads);
    }

    public function open(): int
    {
        return count(array_filter($this->uploads, fn (array $upload): bool => $upload['state'] === 'open'));
    }

    private function finishIfComplete(string $id): void
    {
        if (strlen($this->uploads[$id]['bytes']) === $this->uploads[$id]['length']) {
            $this->uploads[$id]['state'] = 'finished';
            $this->announced[] = $id;
        }
    }
}

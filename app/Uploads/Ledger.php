<?php

declare(strict_types=1);

namespace App\Uploads;

use Illuminate\Database\Connection;
use stdClass;

/**
 * What PostgreSQL knows about uploads. Its offset is the truth: bytes count when it says so, and not before.
 * Every change names the state it expects, so a request that comes too late changes nothing.
 */
final readonly class Ledger
{
    public function __construct(private Connection $db, private Settings $settings) {}

    public function find(string $id): ?Upload
    {
        $row = $this->row($id);

        return $row === null || $row->state === State::Gone->value ? null : new Upload(
            $row->id, $row->length, $row->stored, State::from($row->state), $row->metadata,
            $row->expected_sha256, $row->sha256, (int) $row->expires,
        );
    }

    /** @throws Refusal if there is no such upload, or not any more */
    public function get(string $id): Upload
    {
        return $this->find($id) ?? throw $this->whyNot($id);
    }

    /** The answer for an upload that cannot be used. */
    public function whyNot(string $id): Refusal
    {
        $row = $this->row($id);

        return match (true) {
            $row === null => Refusal::unknown(),
            $row->state === State::Gone->value => Refusal::gone($row->gone_because ?? 'removed'),
            default => Refusal::gone('its file is missing'),
        };
    }

    /** Checks the limits and adds the upload in one step, so that requests at the same time cannot share the last place. */
    public function add(int $length, Metadata $metadata, string $client, float $freeSpace): string
    {
        $id = bin2hex(random_bytes(16));
        $this->db->transaction(function () use ($id, $length, $metadata, $client, $freeSpace): void {
            $this->db->select("SELECT pg_advisory_xact_lock(hashtext('uploads.add'))");
            $open = $this->db->selectOne(
                "SELECT count(*) FILTER (WHERE client = ?) AS mine, coalesce(sum(length - stored), 0) AS promised FROM uploads WHERE state = 'open'",
                [$client],
            );
            if ($open->mine >= $this->settings->openPerClient) {
                throw Refusal::tooManyOpen($this->settings->openPerClient);
            }
            if ($open->promised + $length + $this->settings->keepFree > $freeSpace) {
                throw Refusal::diskFull();
            }
            $this->db->insert(<<<'SQL'
                INSERT INTO uploads (id, length, state, metadata, expected_sha256, client, expires_at)
                VALUES (?, ?, ?, ?, ?, ?, now() + make_interval(secs => ?))
                SQL, [$id, $length, ($length === 0 ? State::Received : State::Open)->value, $metadata->header, $metadata->sha256(), $client, $this->settings->expireAfter]);
        });

        return $id;
    }

    /** From here on only this writer may store bytes. Whoever was writing before is out. */
    public function claim(string $id, int $offset, string $writer): bool
    {
        return $this->db->update(<<<'SQL'
            UPDATE uploads SET writer = ?, expires_at = now() + make_interval(secs => ?)
            WHERE id = ? AND stored = ? AND state = 'open'
            SQL, [$writer, $this->settings->expireAfter, $id, $offset]) === 1;
    }

    public function isWriter(string $id, string $writer): bool
    {
        return $this->db->selectOne("SELECT 1 FROM uploads WHERE id = ? AND writer = ? AND state = 'open'", [$id, $writer]) !== null;
    }

    /** The bytes up to $to are on the disk. The last ones also close the upload for writing. */
    public function advance(string $id, string $writer, int $from, int $to): bool
    {
        return $this->db->update(<<<'SQL'
            UPDATE uploads SET stored = ?, state = CASE WHEN length = ? THEN 'received' ELSE 'open' END,
                expires_at = now() + make_interval(secs => ?), changed_at = now()
            WHERE id = ? AND writer = ? AND stored = ? AND state = 'open'
            SQL, [$to, $to, $this->settings->expireAfter, $id, $writer, $from]) === 1;
    }

    /** Finished and announced in one commit: there is never one without the other. */
    public function finish(string $id, string $sha256): void
    {
        $this->db->transaction(function () use ($id, $sha256): void {
            $row = $this->db->selectOne(
                "UPDATE uploads SET state = 'finished', sha256 = ?, writer = NULL, changed_at = now() WHERE id = ? AND state = 'received' RETURNING length, metadata",
                [$sha256, $id], useReadPdo: false,
            );
            if ($row !== null) {
                $this->db->insert(
                    'INSERT INTO events (upload_id, name, size, sha256) VALUES (?, ?, ?, ?)',
                    [$id, Metadata::parse($row->metadata)->filename(), $row->length, $sha256],
                );
            }
        });
    }

    /** @return bool false if somebody else removed it before */
    public function giveUp(string $id, string $because): bool
    {
        return $this->db->update(
            "UPDATE uploads SET state = 'gone', gone_because = ?, writer = NULL, changed_at = now() WHERE id = ? AND state <> 'gone'",
            [$because, $id],
        ) === 1;
    }

    public function expire(string $id): bool
    {
        return $this->db->update(
            "UPDATE uploads SET state = 'gone', gone_because = 'it expired', writer = NULL, changed_at = now() WHERE id = ? AND state = 'open' AND expires_at < now()",
            [$id],
        ) === 1;
    }

    public function filesRemoved(string $id): void
    {
        $this->db->update("UPDATE uploads SET files_removed = true WHERE id = ? AND state = 'gone'", [$id]);
    }

    /** @return list<string> */
    public function expired(): array
    {
        return $this->ids("state = 'open' AND expires_at < now()");
    }

    /** @return list<string> uploads that nobody has checked, usually because a process died just before */
    public function received(): array
    {
        return $this->ids("state = 'received'");
    }

    /** @return list<string> */
    public function goneWithFiles(): array
    {
        return $this->ids("state = 'gone' AND NOT files_removed");
    }

    public function forgetOld(): int
    {
        return $this->db->delete(
            "DELETE FROM uploads WHERE state = 'gone' AND files_removed AND changed_at < now() - make_interval(secs => ?)",
            [$this->settings->rememberFor],
        );
    }

    /** @return list<string> */
    private function ids(string $condition): array
    {
        return array_column($this->db->select("SELECT id FROM uploads WHERE {$condition} ORDER BY changed_at LIMIT 100"), 'id');
    }

    private function row(string $id): ?stdClass
    {
        if (! preg_match('/^[0-9a-f]{32}$/D', $id)) {
            return null;
        }

        return $this->db->selectOne('SELECT *, extract(epoch FROM expires_at) AS expires FROM uploads WHERE id = ?', [$id]);
    }
}

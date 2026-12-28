<?php

declare(strict_types=1);

namespace App\Uploads;

use Closure;
use Illuminate\Database\Connection;
use stdClass;
use Throwable;

/** Takes finished uploads out of the outbox, one at a time, and hands them on. */
final readonly class Announcer
{
    public function __construct(private Connection $db) {}

    /**
     * What the handler does in this database and the mark that it is done are one commit, so it counts once.
     * Effects elsewhere may be repeated after a crash; the id of the event is the same then.
     *
     * @param  Closure(stdClass): void  $handler
     * @return bool false if there was nothing to do
     */
    public function announceNext(Closure $handler): bool
    {
        $event = null;
        try {
            return $this->db->transaction(function () use ($handler, &$event): bool {
                $event = $this->db->selectOne(
                    'SELECT * FROM events WHERE delivered_at IS NULL AND retry_at <= now() ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED',
                );
                if ($event === null) {
                    return false;
                }
                $handler($event);
                $this->db->update('UPDATE events SET delivered_at = now() WHERE id = ?', [$event->id]);

                return true;
            });
        } catch (Throwable $e) {
            if ($event !== null) {
                // Others get their turn first. Waits 1, 4, 9 ... seconds, at most five minutes.
                $this->db->update(
                    'UPDATE events SET attempts = attempts + 1, retry_at = now() + make_interval(secs => least((attempts + 1) ^ 2, 300)) WHERE id = ? AND delivered_at IS NULL',
                    [$event->id],
                );
            }
            throw $e;
        }
    }
}

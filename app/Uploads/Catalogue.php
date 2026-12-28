<?php

declare(strict_types=1);

namespace App\Uploads;

use Illuminate\Database\Connection;
use stdClass;

/** Stands for the application behind this service: it writes down every file that has arrived. */
final readonly class Catalogue
{
    public function __construct(private Connection $db) {}

    public function add(stdClass $event): void
    {
        $this->db->insert(
            'INSERT INTO files (event_id, upload_id, name, size, sha256) VALUES (?, ?, ?, ?, ?)',
            [$event->id, $event->upload_id, $event->name, $event->size, $event->sha256],
        );
    }

    /** @return list<stdClass> */
    public function latest(): array
    {
        return array_values($this->db->select('SELECT upload_id, name, size, sha256, arrived_at FROM files ORDER BY id DESC LIMIT 20'));
    }
}

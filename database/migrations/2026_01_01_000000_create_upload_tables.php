<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE uploads (
                id              text PRIMARY KEY,
                length          bigint NOT NULL CHECK (length >= 0),
                stored          bigint NOT NULL DEFAULT 0 CHECK (stored BETWEEN 0 AND length), -- the offset: synced bytes
                state           text NOT NULL CHECK (state IN ('open', 'received', 'finished', 'gone')),
                writer          text,          -- the request that may store bytes; the newest claim wins
                metadata        text NOT NULL,
                expected_sha256 text,
                sha256          text,
                client          text NOT NULL,
                gone_because    text,
                files_removed   boolean NOT NULL DEFAULT false,
                expires_at      timestamptz NOT NULL,
                changed_at      timestamptz NOT NULL DEFAULT now(),
                CHECK (state NOT IN ('received', 'finished') OR stored = length),
                CHECK (state <> 'finished' OR sha256 IS NOT NULL)
            );
            CREATE INDEX uploads_unsettled ON uploads (state, client) WHERE state IN ('open', 'received');
            CREATE INDEX uploads_gone ON uploads (changed_at) WHERE state = 'gone';

            -- The outbox. A row is written in the same commit that finishes the upload.
            CREATE TABLE events (
                id           bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                upload_id    text NOT NULL UNIQUE,
                name         text NOT NULL,
                size         bigint NOT NULL,
                sha256       text NOT NULL,
                attempts     int NOT NULL DEFAULT 0,
                retry_at     timestamptz NOT NULL DEFAULT now(),
                delivered_at timestamptz
            );
            CREATE INDEX events_waiting ON events (id) WHERE delivered_at IS NULL;

            -- What the application behind the service has been told. On purpose without a unique constraint:
            -- a file that is announced twice would be here twice.
            CREATE TABLE files (
                id         bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                event_id   bigint NOT NULL,
                upload_id  text NOT NULL,
                name       text NOT NULL,
                size       bigint NOT NULL,
                sha256     text NOT NULL,
                arrived_at timestamptz NOT NULL DEFAULT now()
            );
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE files, events, uploads');
    }
};

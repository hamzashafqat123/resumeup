<?php

return [
    'directory' => env('UPLOAD_DIR', storage_path('uploads')),

    // In bytes: the largest upload, and the free disk space that uploads must leave.
    'max_size' => (int) env('UPLOAD_MAX_SIZE', 5 * 1024 ** 3),
    'keep_free' => (int) env('UPLOAD_KEEP_FREE', 256 * 1024 ** 2),

    // Unfinished uploads per IP address.
    'open_per_client' => (int) env('UPLOAD_OPEN_PER_CLIENT', 20),

    // So many bytes are written, synced and recorded at once. Each running request needs this much memory.
    'piece' => (int) env('UPLOAD_PIECE', 1024 ** 2),

    // In seconds: when bytes of a slow client are stored although the piece is not full, when a connection
    // without a byte is closed, when unfinished uploads expire, and how long they are remembered after that.
    'save_after' => (float) env('UPLOAD_SAVE_AFTER', 0.5),
    'silence' => (int) env('UPLOAD_SILENCE', 60),
    'expire_after' => (int) env('UPLOAD_EXPIRE_AFTER', 86_400),
    'remember_for' => (int) env('UPLOAD_REMEMBER_FOR', 7 * 86_400),

    // The demo page can slow the disk down and kill the server. Never switch this on anywhere else.
    'demo' => (bool) env('UPLOAD_DEMO', false),
];

<?php

return [
    'default' => 'pgsql',

    'connections' => [
        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL', 'postgresql://postgres@127.0.0.1:5432/resumeup'),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => env('DB_SCHEMA', 'public'),
            'application_name' => 'resumeup',
            // Sent when the connection opens, so they cost no extra round trip.
            'server_options' => [
                // Row locks are held for a moment only. Waiting longer means that something is wrong: answer 503.
                'lock_timeout' => env('DB_LOCK_TIMEOUT', '5s'),
                'idle_in_transaction_session_timeout' => env('DB_IDLE_TRANSACTION_TIMEOUT', '10s'),
            ],
        ],
    ],

    'migrations' => ['table' => 'migrations', 'update_date_on_publish' => false],
];

<?php

declare(strict_types=1);

use Local\LocalPostgres;

require __DIR__.'/../vendor/autoload.php';

// CI gives the address of its PostgreSQL 16 container. Otherwise the tests start one of their own.
$url = getenv('RESUMEUP_TEST_DB_URL');
if ($url === false) {
    $postgres = LocalPostgres::start('test');
    register_shutdown_function($postgres->stop(...));
    $url = $postgres->url;
}

foreach ([
    'DB_URL' => $url,
    'APP_ENV' => 'testing',
    'APP_DEBUG' => 'true',
    'LOG_CHANNEL' => '"null"', // in quotes, or Laravel reads it as no value
    // Tests stop processes in the middle, for as long as a slow machine needs to start others.
    'DB_LOCK_TIMEOUT' => '120s',
    'DB_IDLE_TRANSACTION_TIMEOUT' => '300s',
    // Small pieces, so that small files have many of them.
    'UPLOAD_PIECE' => '10',
    'UPLOAD_KEEP_FREE' => '0',
    // A silent connection must not be closed during a test, or it would prove nothing.
    'UPLOAD_SILENCE' => '600',
] as $name => $value) {
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

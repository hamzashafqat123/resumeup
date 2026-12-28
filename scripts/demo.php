<?php

declare(strict_types=1);

/*
 * Starts everything the demo needs: PostgreSQL, the upload server and a worker. Ctrl+C stops them again.
 * Set DB_URL to use a PostgreSQL server of your own instead of the local copy.
 */

use Local\LocalPostgres;
use Symfony\Component\Process\Process;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';

$port = (int) (getenv('PORT') ?: 8306);
$children = [];
$stopping = false;
$stop = function () use (&$stopping): void {
    $stopping = true;
};
if (function_exists('sapi_windows_set_ctrl_handler')) {
    sapi_windows_set_ctrl_handler($stop);
} elseif (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGINT, $stop);
    pcntl_signal(SIGTERM, $stop);
}

if (@fsockopen('127.0.0.1', $port, timeout: 1)) {
    fwrite(STDERR, "Port {$port} is already in use. Choose another one with the PORT environment variable.\n");
    exit(1);
}

$postgres = getenv('DB_URL') ? null : LocalPostgres::start('demo');
try {
    // Small pieces and a slow disk, so that an upload can be watched and killed.
    $environment = ['APP_ENV' => 'local', 'LOG_CHANNEL' => 'stderr', 'UPLOAD_DEMO' => 'true', 'UPLOAD_PIECE' => '524288'] + ($postgres ? ['DB_URL' => $postgres->url] : []);
    (new Process([PHP_BINARY, 'artisan', 'migrate', '--force'], env: $environment, timeout: 120))->mustRun();
    (new Process([PHP_BINARY, 'artisan', 'demo:seed'], env: $environment, timeout: 120))->mustRun();

    $children = [
        'server' => new Process([PHP_BINARY, '-d', 'zend.assertions=-1', 'artisan', 'uploads:serve', "--port={$port}"], env: $environment, timeout: null),
        'worker' => new Process([PHP_BINARY, 'artisan', 'uploads:work'], env: $environment, timeout: null),
    ];
    $show = function (string $type, string $text): void {
        $type === Process::ERR && fwrite(STDERR, $text);
    };
    foreach ($children as $child) {
        $child->start($show);
    }

    echo "ResumeUp is running at http://127.0.0.1:{$port}\nPress Ctrl+C to stop.\n";
    while (! $stopping) {
        foreach ($children as $name => $child) {
            if (! $child->isRunning()) {
                echo "The {$name} is dead. Starting another one.\n";
                sleep(1);
                $children[$name] = $child->restart($show);
            }
        }
        usleep(200_000);
    }
} finally {
    echo "Stopping...\n";
    array_map(fn (Process $child) => $child->stop(3), $children);
    $postgres?->stop();
}

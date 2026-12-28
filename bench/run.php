<?php

declare(strict_types=1);

/*
 * Measures storing, HTTP, resuming, memory and several uploads at once, with a real server and a real PostgreSQL.
 * Takes about ten minutes and needs 1 GB of free disk space.
 *
 *   php bench/run.php
 */

use Local\LocalPostgres;
use Symfony\Component\Process\Process;
use Tests\Support\Server;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';

const MB = 1_048_576;
const ROUNDS = 5;

$postgres = getenv('DB_URL') ? null : LocalPostgres::start('bench');
$directory = getcwd().'/.local/bench-uploads';
is_dir($directory) || mkdir($directory, recursive: true);
$schema = 'bench_'.bin2hex(random_bytes(4));
$environment = [
    'APP_ENV' => 'production', 'LOG_CHANNEL' => 'stderr', 'DB_SCHEMA' => $schema, 'UPLOAD_DIR' => $directory,
    'UPLOAD_OPEN_PER_CLIENT' => '1000', 'UPLOAD_KEEP_FREE' => '0',
] + ($postgres ? ['DB_URL' => $postgres->url] : []);

$url = parse_url($environment['DB_URL'] ?? (string) getenv('DB_URL')) ?: throw new RuntimeException('DB_URL is not an address.');
$db = new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $url['host'] ?? '', $url['port'] ?? 5432, ltrim($url['path'] ?? '', '/')), $url['user'] ?? '', urldecode($url['pass'] ?? ''));
$db->exec("CREATE SCHEMA {$schema}");

/**
 * The median, the smallest and the largest.
 *
 * @param  list<float>  $values
 */
function spread(array $values, string $unit, int $decimals = 0): string
{
    sort($values);

    return $values === [] ? '-' : sprintf("%.{$decimals}f %s (%.{$decimals}f to %.{$decimals}f)", $values[intdiv(count($values), 2)], $unit, $values[0], end($values));
}

function seconds(callable $work): float
{
    $start = hrtime(true);
    $work();

    return (hrtime(true) - $start) / 1e9;
}

/** The most memory that a server ever had, in MB, as the operating system counts it. */
function peakMemory(Server $server): float
{
    if (PHP_OS_FAMILY === 'Windows') {
        // Asks for the owner of the port, because the process that Symfony started is only a shell around PHP.
        return (float) shell_exec("powershell -NoProfile -Command \"(Get-Process -Id (Get-NetTCPConnection -State Listen -LocalPort {$server->port}).OwningProcess).PeakWorkingSet64\"") / MB;
    }
    preg_match('/VmHWM:\s+(\d+) kB/', (string) file_get_contents("/proc/{$server->processId()}/status"), $match);

    return (int) ($match[1] ?? 0) / 1024;
}

$empty = function () use ($db, $schema, $directory): void {
    $db->exec("TRUNCATE {$schema}.uploads, {$schema}.events, {$schema}.files");
    array_map(unlink(...), glob($directory.'/*') ?: []);
};
/** Sends $size bytes to an upload in requests of $chunk bytes. */
$send = function (Server $server, string $url, int $size, int $chunk): void {
    $block = str_repeat(random_bytes(1024), 256);
    $socket = null;
    for ($offset = 0; $offset < $size; $offset += $chunk) {
        $length = min($chunk, $size - $offset);
        $head = "PATCH {$url} HTTP/1.1\r\nHost: bench\r\nTus-Resumable: 1.0.0\r\nContent-Type: application/offset+octet-stream\r\nUpload-Offset: {$offset}\r\nContent-Length: {$length}\r\n\r\n";
        $socket ??= $server->connect();
        Server::send($socket, $head);
        for ($sent = 0; $sent < $length; $sent += strlen($block)) {
            Server::send($socket, substr($block, 0, $length - $sent));
        }
        $status = Server::answer($socket)['status'];
        $status === 204 || throw new RuntimeException("The server answered {$status}.");
    }
};

$servers = [];
$start = function (array $extra = []) use (&$servers, $environment): Server {
    return $servers[] = new Server($extra + $environment, ['-d', 'zend.assertions=-1']);
};
try {
    (new Process([PHP_BINARY, 'artisan', 'migrate', '--force'], env: $environment, timeout: 120))->mustRun();

    echo '1. Storing 128 MB in one process, without HTTP. MB per second, median of '.ROUNDS." (slowest to fastest)\n";
    foreach ([64, 256, 1024, 4096] as $piece) {
        $rates = ['sync' => [], 'no sync' => []];
        for ($round = 0; $round < ROUNDS; $round++) {
            foreach (array_keys($rates) as $how) {
                $child = new Process([PHP_BINARY, '-d', 'zend.assertions=-1', 'bench/store.php', (string) (128 * MB), $how], env: ['UPLOAD_PIECE' => (string) ($piece * 1024)] + $environment, timeout: 300);
                $child->mustRun();
                $rates[$how][] = 128 / (float) $child->getOutput();
                $empty();
            }
        }
        printf("   pieces of %4d KB: %s, without fsync %s\n", $piece, spread($rates['sync'], 'MB/s'), spread($rates['no sync'], 'MB/s'));
    }

    echo '2. The final check: SHA-256 of 128 MB from the disk: ';
    $child = new Process([PHP_BINARY, '-d', 'zend.assertions=-1', 'bench/store.php', (string) (128 * MB), 'check'], env: $environment, timeout: 300);
    $child->mustRun();
    $empty();
    printf("%.0f MB/s\n", 128 / (float) $child->getOutput());

    echo "3. 128 MB over HTTP, from the first byte to the answer to the last request, final check included\n";
    $server = $start();
    foreach ([1, 8, 32, 128] as $chunk) {
        $rates = [];
        for ($round = 0; $round < ROUNDS; $round++) {
            $upload = $server->create(128 * MB);
            $rates[] = 128 / seconds(fn () => $send($server, $upload, 128 * MB, $chunk * MB));
            $empty();
        }
        printf("   requests of %3d MB: %s\n", $chunk, spread($rates, 'MB/s'));
    }

    echo "4. Memory of a new server: its peak after one upload in one request\n";
    foreach ([0, 8, 512] as $size) {
        $fresh = $start();
        $upload = $fresh->create($size * MB);
        $size > 0 && $send($fresh, $upload, $size * MB, $size * MB);
        printf("   %3d MB: %.0f MB\n", $size, peakMemory($fresh));
        $fresh->kill();
        $empty();
    }

    echo "5. Coming back after a cut connection, 100 times, in an upload of 1 GB of which 64 MB are stored\n";
    $upload = $server->create(1024 * MB);
    $answer = $server->request('PATCH', $upload, ['Content-Type' => 'application/offset+octet-stream', 'Upload-Offset' => 0], str_repeat('x', 64 * MB));
    $times = ['HEAD' => [], 'both' => []];
    for ($n = 0; $n < 100; $n++) {
        $offset = $server->offset($upload);
        fclose($server->beginPatch($upload, $offset, 1024 * MB - $offset, 'cut here'));
        usleep(20_000);
        $both = seconds(function () use ($server, $upload, &$times): void {
            $offset = 0;
            $times['HEAD'][] = 1000 * seconds(function () use ($server, $upload, &$offset): void {
                $offset = $server->offset($upload);
            });
            $server->request('PATCH', $upload, ['Content-Type' => 'application/offset+octet-stream', 'Upload-Offset' => $offset], 'x');
        });
        $times['both'][] = 1000 * $both;
    }
    printf("   HEAD: %s, HEAD and one more byte stored: %s\n", spread($times['HEAD'], 'ms', 1), spread($times['both'], 'ms', 1));
    $empty();

    echo "6. Several uploads of 32 MB at once, one client process each, all through one server\n";
    foreach ([1, 4, 8] as $count) {
        $rates = [];
        for ($round = 0; $round < ROUNDS; $round++) {
            $clients = [];
            $go = $directory.'/../bench-go';
            for ($n = 0; $n < $count; $n++) {
                $clients[] = $client = new Process([PHP_BINARY, 'bench/client.php', (string) $server->port, $server->create(32 * MB), (string) (32 * MB), $go], timeout: 300);
                $client->start();
            }
            foreach ($clients as $client) {
                $client->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'ready'));
            }
            $rates[] = $count * 32 / seconds(function () use ($clients, $go): void {
                touch($go);
                array_map(fn (Process $client): int => $client->wait(), $clients);
            });
            unlink($go);
            foreach ($clients as $client) {
                $client->isSuccessful() || throw new RuntimeException($client->getErrorOutput());
            }
            $empty();
        }
        printf("   %d at once: %s together\n", $count, spread($rates, 'MB/s'));
    }
} finally {
    array_map(fn (Server $server) => $server->kill(), $servers);
    $empty();
    rmdir($directory);
    $db->exec("DROP SCHEMA {$schema} CASCADE");
    $db = null;
    $postgres?->stop();
}

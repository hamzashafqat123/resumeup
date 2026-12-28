<?php

declare(strict_types=1);

/*
 * One process with its own database connection. It reads its task as JSON from stdin, does it, and prints each step
 * as a line of JSON. "stopAt" names a step, or gives its number: there it waits until it is killed or told to go on.
 */

use App\Tus\Protocol;
use App\Tus\StreamBody;
use App\Tus\TusRequest;
use App\Uploads\Cleaner;
use App\Uploads\Disk;
use App\Uploads\Finisher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\DatabaseSteps;
use Tests\Support\ObservedDisk;

require __DIR__.'/../../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$task = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);

$say = function (mixed $what): void {
    echo json_encode($what, JSON_THROW_ON_ERROR), "\n";
};
$number = 0;
$step = function (string $name) use ($say, $task, &$number): void {
    $number++;
    $say($name);
    // With TEST_PAUSES=1, every step takes a random time. The tests must not care.
    getenv('TEST_PAUSES') && usleep(random_int(0, 50_000));
    if (in_array($task['stopAt'] ?? null, [$number, $name], true)) {
        $say('stopped');
        while (! is_file($task['gate'])) {
            usleep(2_000);
        }
    }
};
$app->extend(Disk::class, fn (Disk $disk): Disk => new ObservedDisk($disk, $step));
DatabaseSteps::watch($step);

$patch = function (string $id, int $offset, string $bytes) use ($app): array {
    $stream = fopen('php://memory', 'w+b') ?: throw new RuntimeException;
    fwrite($stream, $bytes);
    rewind($stream);
    $response = $app->make(Protocol::class)->handle(new TusRequest('PATCH', $id, [
        'tus-resumable' => '1.0.0', 'content-type' => 'application/offset+octet-stream',
        'upload-offset' => (string) $offset, 'content-length' => (string) strlen($bytes),
    ], new StreamBody($stream, strlen($bytes)), 'child'));

    return ['status' => $response->status, 'offset' => $response->headers['Upload-Offset'] ?? null];
};
$create = function (int $length, int $openPerClient) use ($app): int {
    config(['uploads.open_per_client' => $openPerClient]);

    return $app->make(Protocol::class)->handle(new TusRequest('POST', null, ['tus-resumable' => '1.0.0', 'upload-length' => (string) $length], new StreamBody(STDIN, 0), 'child'))->status;
};
$offset = function (string $id) use ($app): int {
    $response = $app->make(Protocol::class)->handle(new TusRequest('HEAD', $id, ['tus-resumable' => '1.0.0'], new StreamBody(STDIN, 0), 'child'));

    return (int) $response->headers['Upload-Offset'];
};

$say('started');
$say(match ($task['do']) {
    'create' => $create($task['length'], $task['openPerClient']),
    'patch' => $patch($task['id'], $task['offset'], base64_decode($task['bytes'])),
    'finish' => $app->make(Finisher::class)->finish($task['id'])->state->value,
    'clean' => $app->make(Cleaner::class)->run(),
    'work' => Artisan::call('uploads:work', ['--once' => true]),
    // Fights with others for the same upload, with a byte of its own, until the upload is complete.
    'fight' => (function () use ($app, $task, $patch, $offset): array {
        mt_srand($task['seed']);
        $answers = [];
        $path = $app->make(Disk::class)->path($task['id']);
        while (($at = $offset($task['id'])) < $task['length']) {
            // On a slow machine one could be done before the others begin. So nobody goes past the middle alone.
            if ($at >= $task['length'] / 2 && strspn((string) file_get_contents($path), $task['byte'], 0, $at) === $at) {
                usleep(2_000);

                continue;
            }
            // Everything up to the middle or the end, or a small part. Pieces are cut from it either way.
            $goal = $at < $task['length'] / 2 ? intdiv($task['length'], 2) : $task['length'];
            $bytes = str_repeat($task['byte'], mt_rand(0, 2) === 0 ? $goal - $at : min($goal - $at, mt_rand(1, 60)));
            $status = $patch($task['id'], $at, $bytes)['status'];
            $answers[$status] = ($answers[$status] ?? 0) + 1;
        }

        return $answers;
    })(),
    default => throw new InvalidArgumentException('Unknown task'),
});

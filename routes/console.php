<?php

use App\Server\UploadServer;
use App\Tus\StreamBody;
use App\Uploads\Announcer;
use App\Uploads\Catalogue;
use App\Uploads\Cleaner;
use App\Uploads\Creator;
use App\Uploads\Metadata;
use App\Uploads\Receiver;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Revolt\EventLoop;

Artisan::command('uploads:serve {--host=127.0.0.1} {--port=8306}', function (UploadServer $server): void {
    set_time_limit(0);
    [$host, $port] = [$this->option('host'), (int) $this->option('port')];
    if (! is_string($host) || $port < 1 || $port > 65535) {
        throw new InvalidArgumentException('That is no address to listen on.');
    }
    $server->start($host, $port);
    $this->info("Listening on http://{$host}:{$port}");
    EventLoop::getSuspension()->suspend();
})->purpose('The web server: takes uploads, and hands everything else to Laravel');

Artisan::command('uploads:work {--once : Do what there is to do, and exit}', function (Announcer $announcer, Catalogue $catalogue, Cleaner $cleaner): void {
    $nextCleaning = 0.0;
    while (true) {
        try {
            if ($this->option('once') || microtime(true) >= $nextCleaning) {
                $cleaner->run();
                $nextCleaning = microtime(true) + 5;
            }
            do {
                $more = $announcer->announceNext($catalogue->add(...));
            } while ($more);
            if ($this->option('once')) {
                return;
            }
        } catch (Throwable $e) {
            // The database may be restarting. What was not committed is still there to do.
            $this->option('once') && throw $e;
            report($e);
            sleep(1);
        }
        usleep(200_000);
    }
})->purpose('Announces finished uploads, finishes those whose request died, and removes expired ones');

Artisan::command('demo:seed', function (Creator $creator, Receiver $receiver): void {
    if (DB::scalar('SELECT count(*) FROM uploads') > 0) {
        $this->info('There are uploads already');

        return;
    }
    foreach (['LICENSE', 'composer.lock'] as $name) {
        $file = fopen(base_path($name), 'rb') ?: throw new RuntimeException("Could not open {$name}.");
        $size = (int) filesize(base_path($name));
        $upload = $creator->create($size, Metadata::parse('filename '.base64_encode($name)), 'demo');
        $receiver->receive($upload->id, 0, new StreamBody($file, $size));
        fclose($file);
    }
    $this->info('Two files uploaded');
})->purpose('Upload two small files for the demo page');

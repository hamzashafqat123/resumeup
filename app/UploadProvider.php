<?php

declare(strict_types=1);

namespace App;

use App\Demo\SlowDisk;
use App\Server\UploadServer;
use App\Uploads\Disk;
use App\Uploads\LocalDisk;
use App\Uploads\Settings;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class UploadProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Settings::class, fn (): Settings => new Settings(
            maxSize: config()->integer('uploads.max_size'),
            openPerClient: config()->integer('uploads.open_per_client'),
            keepFree: config()->integer('uploads.keep_free'),
            piece: config()->integer('uploads.piece'),
            saveAfter: config()->float('uploads.save_after'),
            expireAfter: config()->integer('uploads.expire_after'),
            rememberFor: config()->integer('uploads.remember_for'),
        ));
        $this->app->bind(Disk::class, function (): Disk {
            $disk = new LocalDisk(config()->string('uploads.directory'));

            return config()->boolean('uploads.demo') ? new SlowDisk($disk, config()->string('uploads.directory')) : $disk;
        });
        $this->app->when(UploadServer::class)->needs('$silence')->give(fn (): int => config()->integer('uploads.silence'));
        $this->app->when(UploadServer::class)->needs('$public')->give(fn (Application $app): string => $app->publicPath());
    }
}

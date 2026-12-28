<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

final class DemoTest extends TestCase
{
    public function test_the_page_kills_the_server_in_the_middle_of_a_write_and_the_upload_goes_on(): void
    {
        $server = $this->server(['UPLOAD_DEMO' => 'true', 'UPLOAD_PIECE' => '100']);
        foreach (['/' => 'ResumeUp', '/demo.js' => 'tus.Upload', '/demo.css' => '--cream', '/tus.min.js' => 'tus-js-client', '/docs/api' => 'ResumeUp API'] as $path => $text) {
            $this->assertStringContainsString($text, $server->request('GET', $path)['body']);
        }
        $data = self::data(900);
        $url = $server->create(900);
        $socket = $server->beginPatch($url, 0, 900, $data);
        $this->waitFor(fn (): bool => $server->offset($url) >= 200, 'some progress');
        $this->assertSame(204, $server->request('POST', '/demo/kill')['status']);
        while (! feof($socket) && fread($socket, 100) === '');
        $stored = (int) DB::table('uploads')->value('stored');

        $server->kill(); // it is dead already, but the process has to be collected
        $server->start();
        $killed = json_decode($server->request('GET', '/demo/killed')['body'], true);
        $this->assertSame(['upload' => basename($url), 'from' => $stored, 'to' => $stored + 100], $killed);
        $answer = $server->request('PATCH', $url, ['Content-Type' => 'application/offset+octet-stream', 'Upload-Offset' => $stored], substr($data, $stored));
        $this->assertSame(204, $answer['status']);
        $this->assertFinished(basename($url), $data);
    }

    public function test_nobody_can_kill_a_server_that_is_not_a_demo(): void
    {
        $server = $this->server();
        $this->assertSame(404, $server->request('POST', '/demo/kill')['status']);
        $this->assertSame(200, $server->request('GET', '/health')['status']);
        $this->assertArrayNotHasKey('access-control-allow-origin', $server->request('GET', '/api/files')['headers']);
        $this->assertSame(404, $server->request('GET', '/../.env')['status']);
        $server->assertStillRunning();
    }

    public function test_the_demo_starts_with_two_files(): void
    {
        config(['uploads.piece' => 1_048_576]);
        Artisan::call('demo:seed');
        Artisan::call('demo:seed');
        Artisan::call('uploads:work', ['--once' => true]);

        $this->getJson('/api/files')->assertOk()->assertJsonCount(2, 'files');
    }
}

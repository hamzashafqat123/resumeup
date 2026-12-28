<?php

declare(strict_types=1);

namespace Tests;

use App\Uploads\Disk;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Child;
use Tests\Support\DatabaseSteps;
use Tests\Support\ForgetfulDisk;
use Tests\Support\ObservedDisk;
use Tests\Support\PowerSwitch;
use Tests\Support\Server;

/** The process that stores an upload dies at every step, one after another. */
final class CrashTest extends TestCase
{
    /** 25 bytes are three pieces: 10, 10 and 5. */
    private const PIECE = ['before lock', 'after lock', 'before write', 'half a write', 'after write', 'after sync', 'before record', 'after record'];

    private const FINISH = ['before lock', 'after lock', 'after hash', 'before commit', 'after commit'];

    /** @return list<string> */
    private static function steps(): array
    {
        return ['before claim', 'after claim', ...self::PIECE, ...self::PIECE, ...self::PIECE, ...self::FINISH];
    }

    public function test_these_are_all_the_steps(): void
    {
        $id = $this->createUpload(25);
        $child = $this->patchInChild($id, self::data(25));
        $child->result();

        $this->assertSame(['started', ...self::steps(), ['status' => 204, 'offset' => '25']], $child->said());
    }

    /** @return iterable<string, array{int}> */
    public static function everyStep(): iterable
    {
        foreach (self::steps() as $n => $name) {
            yield 'step '.($n + 1).", {$name}" => [$n + 1];
        }
    }

    #[DataProvider('everyStep')]
    public function test_a_process_killed_at_any_step_loses_no_confirmed_byte(int $step): void
    {
        $data = self::data(25);
        $id = $this->createUpload(25);
        $child = $this->patchInChild($id, $data, $step);
        $this->waitFor(fn (): bool => $child->hasStopped(), 'the process to get there');
        $child->kill();

        $done = array_slice(self::steps(), 0, $step);
        $stored = min(25, 10 * count(array_keys($done, 'after record', true)));
        $this->assertSame($stored, DB::table('uploads')->value('stored'));
        $this->assertSame(substr($data, 0, $stored), substr((string) file_get_contents($this->app->make(Disk::class)->path($id)), 0, $stored));
        if (! in_array('after commit', $done, true)) {
            $this->assertNotFinished($id);
        }
        if ($stored === 25) {
            // The client may think that it is done and never come back. The worker finishes the file.
            $this->assertSame(0, Artisan::call('uploads:work', ['--once' => true]));
            $this->assertFinished($id, $data);
        }
        $this->resume($id, $data);
    }

    /** Killing a process does not lose what the system has not written yet. So this one takes the power away. */
    public function test_a_power_cut_at_any_step_loses_no_confirmed_byte(): void
    {
        $data = self::data(25);
        $disk = new ForgetfulDisk($this->app->make(Disk::class));
        $power = new PowerSwitch;
        $this->app->instance(Disk::class, new ObservedDisk($disk, $power->step(...)));
        DatabaseSteps::watch($power->step(...));

        foreach (array_keys(self::steps()) as $n) {
            $id = $this->createUpload(25);
            $power->cutAtStep($n + 1);
            $this->assertSame(500, $this->append($id, 0, $data)->status);
            $power->on();
            $disk->cutThePower($id);
            DB::disconnect(); // PostgreSQL syncs its commits, so what it confirmed is still there
            $this->resume($id, $data);
        }
    }

    public function test_the_server_is_killed_in_the_middle_of_an_upload_and_started_again(): void
    {
        $server = $this->server(['UPLOAD_PIECE' => '4096']);
        $data = self::data(400_000);
        $url = $server->create(400_000);
        for ($deaths = 0; $deaths < 5; $deaths++) {
            $offset = $server->offset($url);
            $socket = $server->beginPatch($url, $offset, 400_000 - $offset, substr($data, $offset, 60_000));
            // More bytes are on their way at this moment, and some of them are written but not recorded.
            $this->waitFor(fn (): bool => (int) DB::table('uploads')->value('stored') > $offset + $deaths * 9_000, 'some progress');
            $server->kill();
            fclose($socket);
            $server->start();
            $this->assertGreaterThan($offset, $server->offset($url));
        }
        $offset = $server->offset($url);
        $this->assertLessThan(400_000, $offset);
        $answer = $server->request('PATCH', $url, ['Content-Type' => 'application/offset+octet-stream', 'Upload-Offset' => $offset], substr($data, $offset));
        $this->assertSame(204, $answer['status']);
        $this->assertFinished(basename($url), $data);
    }

    public function test_the_database_drops_all_connections_during_an_upload(): void
    {
        $server = $this->server();
        $data = self::data(60);
        $url = $server->create(60);
        for ($offset = 0; $offset < 60; $offset = $server->offset($url)) {
            $socket = $server->beginPatch($url, $offset, 60 - $offset, substr($data, $offset, 15));
            $this->waitFor(fn (): bool => (int) DB::table('uploads')->value('stored') === $offset + 15, 'the first part');
            // This process has a connection too, and keeps it.
            DB::select("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE application_name = 'resumeup' AND pid <> pg_backend_pid()");
            Server::send($socket, substr($data, $offset + 15));
            $this->assertContains(Server::answer($socket)['status'], [204, 409, 503]);
        }
        $server->assertStillRunning();
        $this->assertFinished(basename($url), $data);
    }

    public function test_a_server_whose_database_was_restarted_takes_new_uploads_again(): void
    {
        $server = $this->server();
        $server->create(5);
        DB::select("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE application_name = 'resumeup' AND pid <> pg_backend_pid()");
        $statuses = [];
        for ($i = 0; $i < 3; $i++) {
            $statuses[] = $server->request('POST', '/api/uploads', ['Upload-Length' => 5])['status'];
        }
        $this->assertContains($statuses[0], [201, 503]);
        $this->assertSame([201, 201], array_slice($statuses, 1));
    }

    private function patchInChild(string $id, string $bytes, ?int $stopAt = null): Child
    {
        return $this->child(['do' => 'patch', 'id' => $id, 'offset' => 0, 'bytes' => base64_encode($bytes), 'stopAt' => $stopAt]);
    }
}

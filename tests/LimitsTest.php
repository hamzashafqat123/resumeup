<?php

declare(strict_types=1);

namespace Tests;

use App\Uploads\Cleaner;
use App\Uploads\Disk;
use App\Uploads\DiskAround;
use App\Uploads\Refusal;
use Illuminate\Support\Facades\DB;

final class LimitsTest extends TestCase
{
    public function test_a_client_can_have_only_so_many_unfinished_uploads(): void
    {
        config(['uploads.open_per_client' => 2]);
        $first = $this->createUpload(5);
        $second = $this->createUpload(5);
        $this->assertNoMoreUploads();
        $this->createUpload(5, client: 'somebody else');

        $this->append($first, 0, 'hello');
        $this->createUpload(5);
        $this->assertNoMoreUploads();
        $this->tus('DELETE', $second);
        $this->createUpload(5);
    }

    public function test_two_uploads_at_the_same_moment_cannot_share_the_last_place(): void
    {
        $task = ['do' => 'create', 'length' => 5, 'openPerClient' => 1];
        $first = $this->child($task + ['stopAt' => 'before commit']);
        $this->waitFor(fn (): bool => $first->hasStopped(), 'the first one');
        $second = $this->child($task);
        // It must wait for the first one. Without the lock it would see no other upload, and end now.
        $this->waitFor(fn (): bool => $second->hasSaid('started'), 'the second one');
        for ($i = 0; $i < 60 && ! $second->hasEnded(); $i++) {
            usleep(10_000);
        }
        $first->goOn();

        $this->assertSame([201, 429], [$first->result(), $second->result()]);
        $this->assertSame(1, DB::table('uploads')->count());
    }

    public function test_the_disk_space_of_all_unfinished_uploads_is_counted(): void
    {
        $disk = $this->app->make(Disk::class);
        $this->app->instance(Disk::class, $this->diskWith(freeBytes: 1000, inner: $disk));
        config(['uploads.keep_free' => 100]);
        $id = $this->createUpload(500);
        $this->assertSame(507, $this->tus('POST', null, ['upload-length' => '401'])->status);
        $this->createUpload(400);
        $this->assertSame(507, $this->tus('POST', null, ['upload-length' => '1'])->status);
        // Its bytes are on the disk now, and no longer only promised.
        $this->append($id, 0, str_repeat('x', 200));
        $this->createUpload(200);
    }

    public function test_a_full_disk_stops_the_upload_where_it_is(): void
    {
        $data = self::data(50);
        $id = $this->createUpload(50);
        $disk = $this->app->make(Disk::class);
        $this->app->instance(Disk::class, $this->diskWith(freeBytes: 1000, inner: $disk, fullAt: 25));
        $this->assertSame(507, $this->append($id, 0, $data)->status);
        $this->assertSame(20, $this->offset($id), 'Two pieces of ten were stored, the third was not');
        $this->assertNotFinished($id);

        $this->app->instance(Disk::class, $disk); // somebody made room
        $this->resume($id, $data);
    }

    public function test_an_upload_expires_when_nothing_is_stored_for_long_enough(): void
    {
        $id = $this->createUpload(20);
        $response = $this->append($id, 0, 'hello');
        $this->assertMatchesRegularExpression('/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun), \d\d [A-Z][a-z]{2} \d{4} \d\d:\d\d:\d\d GMT$/', $response->headers['Upload-Expires']);
        $this->assertEqualsWithDelta(time() + 86_400, strtotime($response->headers['Upload-Expires']), 120);

        $cleaner = $this->app->make(Cleaner::class);
        $this->assertSame(['finished' => 0, 'expired' => 0], $cleaner->run());
        $this->makeOld($id);
        // Late, but nobody has removed it yet. Storing something gives it a new life.
        $this->assertSame(204, $this->append($id, 5, 'hello')->status);
        $this->assertSame(['finished' => 0, 'expired' => 0], $cleaner->run());
        $this->makeOld($id);
        $this->assertSame(['finished' => 0, 'expired' => 1], $cleaner->run());

        $this->assertSame(410, $this->tus('HEAD', $id)->status);
        $this->assertSame([], glob($this->directory.'/*'));
        DB::update("UPDATE uploads SET changed_at = now() - interval '8 days'");
        $cleaner->run();
        $this->assertSame(404, $this->tus('HEAD', $id)->status);
    }

    public function test_finished_files_do_not_expire(): void
    {
        $id = $this->createUpload(3);
        $this->append($id, 0, 'abc');
        $this->makeOld($id);
        $this->app->make(Cleaner::class)->run();

        $this->assertFinished($id, 'abc');
    }

    public function test_the_cleaner_leaves_an_upload_alone_while_a_request_lives(): void
    {
        $server = $this->server();
        $data = self::data(40);
        $url = $server->create(40);
        $id = basename($url);
        $slow = $server->beginPatch($url, 0, 40, substr($data, 0, 12));
        $this->waitFor(fn (): bool => $this->offset($id) === 12, 'the first bytes');

        $this->makeOld($id);
        $this->assertSame(0, $this->app->make(Cleaner::class)->run()['expired']);
        $server::send($slow, substr($data, 12));
        $this->assertSame(204, $server::answer($slow)['status']);
        $this->assertFinished($id, $data);
    }

    public function test_the_cleaner_does_not_wait_for_a_dead_request(): void
    {
        $server = $this->server();
        $url = $server->create(40);
        $server->beginPatch($url, 0, 40, 'hello');
        $this->waitFor(fn (): bool => $this->offset(basename($url)) === 5, 'the first bytes');
        $this->makeOld(basename($url));
        $server->kill();

        $this->assertSame(1, $this->app->make(Cleaner::class)->run()['expired']);
        $this->assertSame([], glob($this->directory.'/*'));
    }

    public function test_an_upload_that_is_deleted_during_a_request_stays_deleted(): void
    {
        $server = $this->server();
        $url = $server->create(40);
        $open = $server->beginPatch($url, 0, 40, 'hello');
        $this->waitFor(fn (): bool => $this->offset(basename($url)) === 5, 'the first bytes');
        $this->assertSame(204, $server->request('DELETE', $url)['status']);
        $server::send($open, str_repeat('x', 35));
        $this->assertSame(410, $server::answer($open)['status']);

        $server->kill();
        $this->app->make(Cleaner::class)->run();
        $this->assertSame([], glob($this->directory.'/*'));
        $this->assertNotFinished(basename($url));
    }

    private function assertNoMoreUploads(): void
    {
        $this->assertSame(429, $this->tus('POST', null, ['upload-length' => '5'])->status);
    }

    private function makeOld(string $id): void
    {
        DB::update("UPDATE uploads SET expires_at = now() - interval '1 second' WHERE id = ?", [$id]);
    }

    private function diskWith(int $freeBytes, Disk $inner, int $fullAt = PHP_INT_MAX): Disk
    {
        return new readonly class($inner, $freeBytes, $fullAt) extends DiskAround
        {
            public function __construct(Disk $disk, private int $freeBytes, private int $fullAt)
            {
                parent::__construct($disk);
            }

            public function free(): float
            {
                return $this->freeBytes;
            }

            /** Like a real one: what still fits is written, and then it fails. */
            public function write(mixed $file, int $at, string $bytes): void
            {
                parent::write($file, $at, substr($bytes, 0, max(0, $this->fullAt - $at)));
                if ($at + strlen($bytes) > $this->fullAt) {
                    throw Refusal::diskFull();
                }
            }
        };
    }
}

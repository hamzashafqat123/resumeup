<?php

declare(strict_types=1);

namespace Tests;

use App\Uploads\Announcer;
use App\Uploads\Catalogue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tests\Support\Child;

/** From the last byte to the one event that says so. */
final class FinishTest extends TestCase
{
    public function test_the_last_request_can_be_sent_again(): void
    {
        $data = self::data(20);
        $id = $this->createUpload(20);
        $this->append($id, 0, $data);

        // The client never saw the answer, and sends the same again. Then it asks, and there is nothing left to send.
        $this->assertSame(409, $this->append($id, 0, $data)->status);
        $this->assertSame(20, $this->offset($id));
        $this->assertSame([204, 204], [$this->append($id, 20, '')->status, $this->append($id, 20, '')->status]);
        $this->assertFinished($id, $data);
    }

    public function test_a_file_that_does_not_match_the_total_checksum_never_appears(): void
    {
        $data = self::data(20);
        $wrong = $this->createUpload(20, ['sha256' => hash('sha256', $data)]);
        $answer = $this->append($wrong, 0, strrev($data));
        $this->assertSame([460, 'urn:resumeup:checksum-mismatch'], [$answer->status, json_decode($answer->body)->type]);
        $this->assertNotFinished($wrong);
        $this->assertSame(410, $this->tus('HEAD', $wrong)->status);
        $this->assertSame([], glob($this->directory.'/*'));

        $right = $this->createUpload(20, ['sha256' => strtoupper(hash('sha256', $data))]);
        $this->assertSame(204, $this->append($right, 0, $data)->status);
        $this->assertFinished($right, $data);
    }

    public function test_nobody_is_told_that_a_file_is_complete_before_it_is_checked(): void
    {
        $data = self::data(20);
        $id = $this->receivedButNotChecked($data, ['sha256' => hash('sha256', $data)]);
        $this->getJson("/api/uploads/{$id}")->assertOk()->assertJson(['state' => 'received', 'sha256' => null]);
        $this->assertNotFinished($id);

        // For a tus client, an offset at the end means that the file is there. So HEAD does the check first.
        $this->assertSame(20, $this->offset($id));
        $this->assertFinished($id, $data);
    }

    public function test_the_check_reads_the_file_and_not_only_what_went_by(): void
    {
        $data = self::data(20);
        $checksum = ['sha256' => hash('sha256', $data)];
        // Without a checksum from the client, a wrong length is all that can be noticed.
        foreach ([[strrev($data), $checksum], [substr($data, 0, 19), $checksum], [substr($data, 0, 19), []]] as [$damaged, $metadata]) {
            $id = $this->receivedButNotChecked($data, $metadata);
            file_put_contents($this->directory.DIRECTORY_SEPARATOR.$id, $damaged);
            $this->assertSame(460, $this->tus('HEAD', $id)->status);
            $this->assertNotFinished($id);
            $this->assertSame(410, $this->tus('HEAD', $id)->status);
        }
    }

    public function test_two_processes_that_finish_the_same_upload_write_one_event(): void
    {
        $data = self::data(20);
        $id = $this->receivedButNotChecked($data);
        $first = $this->child(['do' => 'finish', 'id' => $id, 'stopAt' => 'after hash']);
        $this->waitFor(fn (): bool => $first->hasStopped(), 'the first one');
        $others = [$this->child(['do' => 'finish', 'id' => $id]), $this->child(['do' => 'clean'])];
        foreach ($others as $other) {
            $this->waitFor(fn (): bool => $other->hasSaid('before lock'), 'the others');
        }
        $first->goOn();

        $this->assertSame('finished', $first->result());
        $this->assertSame('finished', $others[0]->result());
        $others[1]->result();
        $this->assertFinished($id, $data);
    }

    /** @return iterable<string, array{string, int}> */
    public static function deathsOfTheWorker(): iterable
    {
        yield 'before its commit' => ['before commit', 0];
        yield 'after its commit' => ['after commit', 1];
    }

    #[DataProvider('deathsOfTheWorker')]
    public function test_a_worker_that_dies_announces_nothing_twice(string $step, int $announced): void
    {
        $data = self::data(20);
        $id = $this->createUpload(20);
        $this->append($id, 0, $data);
        $worker = $this->child(['do' => 'work', 'stopAt' => $step]);
        $this->waitFor(fn (): bool => $worker->hasStopped(), 'the worker');
        $worker->kill();
        $this->assertSame($announced, DB::table('files')->count());

        $this->waitFor(fn (): bool => Artisan::call('uploads:work', ['--once' => true]) === 0 && DB::table('files')->count() === 1, 'PostgreSQL to free the event');
        $this->assertFinished($id, $data);
    }

    public function test_workers_at_the_same_time_announce_each_file_once(): void
    {
        $ids = [];
        foreach (range(1, 30) as $n) {
            $ids[] = $id = $this->createUpload(1);
            $this->append($id, 0, 'x');
        }
        $workers = array_map(fn (): Child => $this->child(['do' => 'work']), range(1, 3));
        array_map(fn (Child $worker) => $worker->result(), $workers);
        Artisan::call('uploads:work', ['--once' => true]);

        $this->assertEqualsCanonicalizing($ids, DB::table('files')->pluck('upload_id')->all());
    }

    public function test_an_event_that_fails_waits_and_lets_others_pass(): void
    {
        foreach (['bad', 'good'] as $name) {
            $this->append($this->createUpload(1, ['filename' => $name]), 0, 'x');
        }
        $announcer = $this->app->make(Announcer::class);
        $catalogue = $this->app->make(Catalogue::class);
        try {
            $announcer->announceNext(function (stdClass $event) use ($catalogue): void {
                $catalogue->add($event);
                throw new RuntimeException('The application is not in the mood');
            });
            $this->fail('The error must be visible');
        } catch (RuntimeException) {
        }
        $this->assertSame(0, DB::table('files')->count(), 'What the handler did is undone');
        DB::update("UPDATE events SET retry_at = retry_at + interval '1 hour' WHERE attempts = 1");
        $this->announceAll();
        $this->assertSame(['good'], DB::table('files')->pluck('name')->all());
        DB::update('UPDATE events SET retry_at = now()');
        $this->announceAll();
        $this->assertSame(['good', 'bad'], DB::table('files')->orderBy('id')->pluck('name')->all());
    }

    private function announceAll(): void
    {
        do {
            $more = $this->app->make(Announcer::class)->announceNext($this->app->make(Catalogue::class)->add(...));
        } while ($more);
    }

    /**
     * An upload whose process was killed right after it recorded the last byte.
     *
     * @param  array<string, string>  $metadata
     */
    private function receivedButNotChecked(string $data, array $metadata = []): string
    {
        $id = $this->createUpload(strlen($data), $metadata);
        $this->append($id, 0, substr($data, 0, -5));
        $child = $this->child(['do' => 'patch', 'id' => $id, 'offset' => strlen($data) - 5, 'bytes' => base64_encode(substr($data, -5)), 'stopAt' => 'after record']);
        $this->waitFor(fn (): bool => $child->hasStopped(), 'the last byte');
        $child->kill();
        $this->assertSame('received', DB::table('uploads')->where('id', $id)->value('state'));

        return $id;
    }
}

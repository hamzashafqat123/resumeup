<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Child;
use Tests\Support\Server;

/** Two requests for one upload at the same time. */
final class TakeoverTest extends TestCase
{
    public function test_a_new_request_takes_over_from_one_that_hangs(): void
    {
        $server = $this->server();
        $data = self::data(50);
        $url = $server->create(50);
        $old = $server->beginPatch($url, 0, 50, substr($data, 0, 15));
        $this->waitFor(fn (): bool => $server->offset($url) === 15, 'the first bytes');

        // The server closes silent connections after ten minutes here. Nobody waits for that.
        $new = $server->request('PATCH', $url, ['Content-Type' => 'application/offset+octet-stream', 'Upload-Offset' => 15], substr($data, 15));
        $this->assertSame([204, '50'], [$new['status'], $new['headers']['upload-offset']]);

        // The old one wakes up with other bytes. It is out.
        Server::send($old, str_repeat('?', 35));
        $answer = Server::answer($old);
        $this->assertSame([409, 'urn:resumeup:taken-over'], [$answer['status'], json_decode($answer['body'])->type]);
        $this->assertFinished(basename($url), $data);
    }

    public function test_the_same_across_two_servers(): void
    {
        [$first, $second] = [$this->server(), $this->server()];
        $data = self::data(50);
        $url = $first->create(50);
        $old = $first->beginPatch($url, 0, 50, substr($data, 0, 15));
        $this->waitFor(fn (): bool => $second->offset($url) === 15, 'the first bytes');
        $new = $second->beginPatch($url, 15, 35, substr($data, 15, 20));
        $this->waitFor(fn (): bool => $second->offset($url) === 35, 'the bytes of the new request');

        Server::send($old, str_repeat('?', 35));
        $this->assertSame(409, Server::answer($old)['status']);
        Server::send($new, substr($data, 35));
        $this->assertSame(204, Server::answer($new)['status']);
        $this->assertFinished(basename($url), $data);
    }

    public function test_asking_for_the_offset_does_not_disturb_a_running_request(): void
    {
        $server = $this->server();
        $data = self::data(30);
        $url = $server->create(30);
        $socket = $server->beginPatch($url, 0, 30, '');
        for ($n = 0; $n < 30; $n += 3) {
            Server::send($socket, substr($data, $n, 3));
            $this->waitFor(fn (): bool => $server->offset($url) === $n + 3, 'three more bytes');
        }
        $this->assertSame(204, Server::answer($socket)['status']);
        $this->assertFinished(basename($url), $data);
    }

    /** @return iterable<string, array{string}> */
    public static function placesWithTheLock(): iterable
    {
        yield 'between the check and the write' => ['before write'];
        yield 'in the middle of the write' => ['half a write'];
        yield 'between the write and the sync' => ['after write'];
        yield 'between the sync and the record' => ['before record'];
    }

    #[DataProvider('placesWithTheLock')]
    public function test_a_write_in_progress_is_never_mixed_with_that_of_a_newer_request(string $place): void
    {
        $id = $this->createUpload(20);
        $old = $this->patchInChild($id, 0, str_repeat('O', 20), $place);
        $this->waitFor(fn (): bool => $old->hasStopped(), 'the old request');
        $new = $this->patchInChild($id, 0, str_repeat('N', 20));
        // Without the lock the new one would now run to its end. A slow machine cannot make this fail, only miss it.
        $this->waitFor(fn (): bool => $new->hasSaid('before lock'), 'the new request');
        for ($i = 0; $i < 60 && ! $new->hasEnded(); $i++) {
            usleep(10_000);
        }
        $this->assertFalse($new->hasSaid('after lock'), 'The new request must wait for the write in progress');

        $old->goOn();
        $this->assertSame(409, $old->result()['status']);
        $this->assertSame(['status' => 204, 'offset' => '20'], $new->result());
        $this->assertFinished($id, str_repeat('N', 20));
    }

    #[DataProvider('placesWithTheLock')]
    public function test_a_process_that_dies_with_the_lock_frees_it_at_once(string $place): void
    {
        $id = $this->createUpload(20);
        $old = $this->patchInChild($id, 0, str_repeat('O', 20), $place);
        $this->waitFor(fn (): bool => $old->hasStopped(), 'the old request');
        $new = $this->patchInChild($id, 0, str_repeat('N', 20));
        $this->waitFor(fn (): bool => $new->hasSaid('before lock'), 'the new request');
        $old->kill();

        $this->assertSame(204, $new->result()['status']);
        $this->assertFinished($id, str_repeat('N', 20));
    }

    public function test_a_request_that_was_taken_over_before_its_first_write_stores_nothing(): void
    {
        $id = $this->createUpload(20);
        $old = $this->patchInChild($id, 0, str_repeat('O', 20), 'before lock');
        $this->waitFor(fn (): bool => $old->hasStopped(), 'the old request');
        $this->assertSame('15', $this->append($id, 0, str_repeat('N', 15), announced: 20)->headers['Upload-Offset']);
        $old->goOn();

        $this->assertSame(409, $old->result()['status']);
        $this->resume($id, str_repeat('N', 20));
    }

    public function test_an_old_request_with_a_checksum_cannot_write_over_confirmed_bytes(): void
    {
        $server = $this->server();
        $url = $server->create(40);
        $old = $server->begin('PATCH', $url, [
            'Content-Type' => 'application/offset+octet-stream', 'Upload-Offset' => 0, 'Content-Length' => 40,
            'Upload-Checksum' => 'sha1 '.base64_encode(sha1(str_repeat('O', 40), true)),
        ], str_repeat('O', 10));
        $this->waitFor(fn (): bool => DB::table('uploads')->value('writer') !== null, 'the old request to begin');
        $new = $server->beginPatch($url, 0, 40, str_repeat('N', 30));
        $this->waitFor(fn (): bool => $server->offset($url) === 30, 'the bytes of the new request');
        Server::send($old, str_repeat('O', 30));
        $this->assertSame(409, Server::answer($old)['status']);
        Server::send($new, str_repeat('N', 10));
        $this->assertSame(204, Server::answer($new)['status']);
        $this->assertFinished(basename($url), str_repeat('N', 40));
    }

    /**
     * Three processes start together and send different bytes for the same upload. Every step that the ledger
     * recorded must be the work of one of them alone, and the steps must fill the file without a gap.
     */
    public function test_writers_that_fight_for_an_upload_never_mix_their_bytes(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE steps (id bigint GENERATED ALWAYS AS IDENTITY, upload_id text, writer text, from_byte bigint, to_byte bigint);
            CREATE FUNCTION log_step() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN INSERT INTO steps (upload_id, writer, from_byte, to_byte) VALUES (new.id, new.writer, old.stored, new.stored); RETURN new; END $$;
            CREATE TRIGGER log_step AFTER UPDATE ON uploads FOR EACH ROW WHEN (new.stored <> old.stored) EXECUTE FUNCTION log_step();
        SQL);
        for ($round = 1; $round <= (int) (getenv('TEST_FIGHTS') ?: 4); $round++) {
            $length = 600;
            $id = $this->createUpload($length);
            $fighters = array_map(
                fn (string $byte): Child => $this->child(['do' => 'fight', 'id' => $id, 'byte' => $byte, 'length' => $length, 'seed' => $round * 10 + ord($byte), 'stopAt' => 'before claim']),
                ['A', 'B', 'C'],
            );
            foreach ($fighters as $fighter) {
                $this->waitFor(fn (): bool => $fighter->hasStopped(), 'everybody to be ready');
            }
            array_map(fn (Child $fighter) => $fighter->goOn(), $fighters);
            // Ask all of them in turn: one whose output nobody reads would stop in the middle, with the lock in its hand.
            $this->waitFor(fn (): bool => ! in_array(false, array_map(fn (Child $fighter): bool => $fighter->hasEnded(), $fighters), true), 'the end of the fight', seconds: 600);
            foreach ($fighters as $fighter) {
                $this->assertSame([], array_diff(array_keys($fighter->result()), [204, 409]));
            }

            $file = (string) file_get_contents($this->directory.DIRECTORY_SEPARATOR.$id);
            $end = 0;
            $owners = [];
            foreach (DB::select('SELECT * FROM steps WHERE upload_id = ? ORDER BY id', [$id]) as $step) {
                $this->assertSame($end, $step->from_byte, 'No gap and no overlap');
                $bytes = substr($file, $step->from_byte, $step->to_byte - $step->from_byte);
                $byte = $bytes[0];
                $this->assertSame(str_repeat($byte, strlen($bytes)), $bytes, 'One step, one writer');
                $this->assertSame($byte, $owners[$step->writer] ??= $byte, 'One writer, one kind of byte');
                $end = $step->to_byte;
            }
            $this->assertSame($length, $end);
            $this->assertGreaterThan(1, count(array_unique($owners)), 'Nobody fought');
            $this->assertFinished($id, $file);
        }
    }

    private function patchInChild(string $id, int $offset, string $bytes, ?string $stopAt = null): Child
    {
        return $this->child(['do' => 'patch', 'id' => $id, 'offset' => $offset, 'bytes' => base64_encode($bytes), 'stopAt' => $stopAt]);
    }
}

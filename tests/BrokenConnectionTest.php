<?php

declare(strict_types=1);

namespace Tests;

use App\Uploads\Disk;
use Illuminate\Support\Facades\DB;
use Tests\Support\Server;

/** Real connections to the real server, broken off by the client. */
final class BrokenConnectionTest extends TestCase
{
    public function test_a_connection_can_break_after_any_byte_and_nothing_that_arrived_is_sent_again(): void
    {
        $server = $this->server();
        $data = self::data(33);
        for ($bytes = 0; $bytes <= 33; $bytes++) {
            $url = $server->create(33);
            fclose($server->beginPatch($url, 0, 33, substr($data, 0, $bytes)));
            // The server may still be reading. In the end it has every byte that was sent.
            $this->waitFor(fn (): bool => $server->offset($url) === $bytes, "{$bytes} bytes to be stored");
            $this->finishOver($server, $url, $data);
        }
    }

    public function test_breaking_again_and_again_at_every_byte_still_moves_forward(): void
    {
        $server = $this->server();
        $data = self::data(40, 'b');
        $url = $server->create(40);
        for ($offset = 0; $offset < 40; $offset++) {
            fclose($server->beginPatch($url, $offset, 40 - $offset, $data[$offset]));
            $this->waitFor(fn (): bool => $server->offset($url) === $offset + 1, 'one more byte');
        }
        $this->assertFinished(basename($url), $data);
    }

    public function test_larger_uploads_that_break_at_random_places_arrive_whole(): void
    {
        $server = $this->server(['UPLOAD_PIECE' => '65536']);
        mt_srand(26);
        for ($round = 0; $round < 8; $round++) {
            $data = self::data(mt_rand(300_000, 1_500_000), "round {$round}");
            $length = strlen($data);
            $url = $server->create($length);
            for ($breaks = 0; $breaks < 6; $breaks++) {
                $offset = $server->offset($url);
                $sent = mt_rand(0, $length - $offset - 1);
                fclose($server->beginPatch($url, $offset, $length - $offset, substr($data, $offset, $sent)));
                // Do not wait for the server: a client may be back before the old request has ended.
            }
            $this->finishOver($server, $url, $data);
        }
    }

    public function test_the_offset_counts_bytes_of_a_silent_connection(): void
    {
        $server = $this->server();
        $data = self::data(30);
        $url = $server->create(30);
        $silent = $server->beginPatch($url, 0, 30, substr($data, 0, 7));

        $this->waitFor(fn (): bool => $server->offset($url) === 7, 'the bytes to be stored although the request goes on');
        Server::send($silent, substr($data, 7));
        $this->assertSame(204, Server::answer($silent)['status']);
        $this->assertFinished(basename($url), $data);
    }

    public function test_a_silent_connection_is_closed_and_its_bytes_are_kept(): void
    {
        $server = $this->server(['UPLOAD_SILENCE' => '1']);
        $url = $server->create(30);
        $silent = $server->beginPatch($url, 0, 30, 'hello');
        while (! feof($silent)) {
            fread($silent, 1000); // until the server closes it
        }
        $this->assertFalse(stream_get_meta_data($silent)['timed_out']);
        $this->waitFor(fn (): bool => $server->offset($url) === 5, 'the five bytes');
        $this->finishOver($server, $url, 'hello'.str_repeat('x', 25));
    }

    public function test_memory_does_not_grow_with_the_file(): void
    {
        // The server gets 40 MB of memory for everything, and a request of 96 MB.
        $server = $this->server(['UPLOAD_PIECE' => '1048576'], ['-d', 'memory_limit=40M']);
        $part = random_bytes(1_048_576);
        $url = $server->create(96 * 1_048_576);
        $socket = $server->beginPatch($url, 0, 96 * 1_048_576, '');
        $hash = hash_init('sha256');
        for ($n = 0; $n < 96; $n++) {
            $part = strrev($part);
            hash_update($hash, $part);
            $this->assertTrue(Server::send($socket, $part));
        }
        $this->assertSame(204, Server::answer($socket)['status']);
        $server->assertStillRunning();
        $sum = hash_final($hash);
        $this->assertSame($sum, DB::table('uploads')->value('sha256'));
        $this->assertSame($sum, hash_file('sha256', $this->app->make(Disk::class)->path(basename($url))));

        // The way back is streamed too.
        $download = $server->begin('GET', "{$url}/content");
        while (rtrim((string) fgets($download)) !== '');
        $hash = hash_init('sha256');
        $this->assertSame(96 * 1_048_576, hash_update_stream($hash, $download, 96 * 1_048_576));
        $this->assertSame($sum, hash_final($hash));
        $server->assertStillRunning();
    }

    public function test_large_bodies_for_anything_else_are_refused_without_reading_them_all(): void
    {
        $server = $this->server([], ['-d', 'memory_limit=40M']);
        foreach (['application/x-www-form-urlencoded', 'application/json'] as $type) {
            $socket = $server->begin('POST', '/api/files', ['Content-Type' => $type, 'Content-Length' => 90_000_000], str_repeat('x', 100_000));
            $this->assertSame(413, Server::answer($socket)['status']);
        }
        $this->assertSame(415, $server->request('PATCH', $server->create(9), ['Content-Type' => 'application/x-www-form-urlencoded', 'Upload-Offset' => 0], 'a=b')['status']);
        $server->assertStillRunning();
    }

    public function test_requests_in_every_form_that_http_allows(): void
    {
        $server = $this->server();
        $data = self::data(26);
        $url = $server->create(26);

        // Without a length, in chunks.
        $chunked = $server->begin('PATCH', $url, ['Content-Type' => 'application/offset+octet-stream', 'Upload-Offset' => 0, 'Transfer-Encoding' => 'chunked'],
            "5\r\n".substr($data, 0, 5)."\r\n6\r\n".substr($data, 5, 6)."\r\n0\r\n\r\n");
        $answer = Server::answer($chunked);
        $this->assertSame([204, '11'], [$answer['status'], $answer['headers']['upload-offset']]);

        // For clients that know only GET and POST. The method in the header counts.
        $post = $server->request('POST', $url, ['X-HTTP-Method-Override' => 'PATCH', 'Content-Type' => 'application/offset+octet-stream', 'Upload-Offset' => 11], substr($data, 11, 4));
        $this->assertSame([204, '15'], [$post['status'], $post['headers']['upload-offset']]);
        $this->assertSame('15', $server->request('GET', $url, ['X-HTTP-Method-Override' => 'HEAD'])['headers']['upload-offset']);

        // Two requests on one connection.
        $socket = $server->beginPatch($url, 15, 5, substr($data, 15, 5));
        $this->assertSame(204, Server::answer($socket)['status']);
        Server::send($socket, "PATCH {$url} HTTP/1.1\r\nHost: x\r\nTus-Resumable: 1.0.0\r\nContent-Type: application/offset+octet-stream\r\nUpload-Offset: 20\r\nContent-Length: 6\r\nExpect: 100-continue\r\n\r\n");
        $this->assertSame(100, Server::answer($socket)['status']);
        Server::send($socket, substr($data, 20));
        $this->assertSame(204, Server::answer($socket)['status']);
        $this->assertFinished(basename($url), $data);
        $this->assertSame($data, $server->request('GET', "{$url}/content")['body']);
    }

    public function test_one_slow_upload_does_not_hold_up_the_others(): void
    {
        $server = $this->server();
        $slow = array_map(function () use ($server): mixed {
            $url = $server->create(20);

            return [$url, $server->beginPatch($url, 0, 20, 'slow')];
        }, range(1, 8));
        $data = self::data(500);
        $url = $server->create(500);
        $this->finishOver($server, $url, $data);
        foreach ($slow as [$url, $socket]) {
            Server::send($socket, str_repeat('.', 16));
            $this->assertSame(204, Server::answer($socket)['status']);
            $this->assertFinished(basename($url), 'slow'.str_repeat('.', 16));
        }
    }

    /** Asks for the offset and sends the rest, again if an older request was still storing its last bytes. */
    private function finishOver(Server $server, string $url, string $data): void
    {
        while (($offset = $server->offset($url)) < strlen($data)) {
            $answer = $server->request('PATCH', $url, ['Content-Type' => 'application/offset+octet-stream', 'Upload-Offset' => $offset], substr($data, $offset));
            $this->assertContains($answer['status'], [204, 409], $answer['body']);
        }
        $this->assertFinished(basename($url), $data);
    }
}

<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/** What the tus 1.0 specification asks for, request by request. */
final class ProtocolTest extends TestCase
{
    public function test_options_says_what_the_server_can_do_without_asking_for_a_version(): void
    {
        $response = $this->tus('OPTIONS', null, ['tus-resumable' => '0.1']);

        $this->assertSame(204, $response->status);
        $this->assertSame('1.0.0', $response->headers['Tus-Version']);
        $this->assertSame('creation,expiration,checksum,termination', $response->headers['Tus-Extension']);
        $this->assertSame('sha1,sha256,md5', $response->headers['Tus-Checksum-Algorithm']);
        $this->assertSame('5368709120', $response->headers['Tus-Max-Size']);
    }

    public function test_an_upload_goes_from_creation_to_the_finished_file(): void
    {
        $data = self::data(100);
        $created = $this->tus('POST', null, ['upload-length' => '100', 'upload-metadata' => 'filename d29ybGQucGRm,is_confidential']);
        $this->assertSame(201, $created->status);
        $id = basename($created->headers['Location']);
        $this->assertSame("/api/uploads/{$id}", $created->headers['Location']);

        $head = $this->tus('HEAD', $id);
        $this->assertSame(['0', '100', 'no-store', 'filename d29ybGQucGRm,is_confidential'], [
            $head->headers['Upload-Offset'], $head->headers['Upload-Length'], $head->headers['Cache-Control'], $head->headers['Upload-Metadata'],
        ]);

        $first = $this->append($id, 0, substr($data, 0, 70));
        $this->assertSame([204, '70'], [$first->status, $first->headers['Upload-Offset']]);
        $this->assertSame(70, $this->offset($id));
        $this->assertNotFinished($id);

        $second = $this->append($id, 70, substr($data, 70));
        $this->assertSame([204, '100'], [$second->status, $second->headers['Upload-Offset']]);
        $this->assertArrayNotHasKey('Upload-Expires', $second->headers, 'A finished upload does not expire');
        $this->assertFinished($id, $data);
        $this->assertSame('world.pdf', DB::table('files')->value('name'));
    }

    public function test_an_empty_file_is_finished_at_once(): void
    {
        $id = $this->createUpload(0);

        $this->assertSame(0, $this->offset($id));
        $this->assertFinished($id, '');
    }

    public function test_every_answer_has_the_version_and_a_wrong_version_changes_nothing(): void
    {
        $id = $this->createUpload(5);
        foreach (['0.2.2', ''] as $version) {
            foreach (['POST' => null, 'HEAD' => $id, 'PATCH' => $id, 'DELETE' => $id] as $method => $target) {
                $response = $this->tus($method, $target, ['tus-resumable' => $version, 'upload-length' => '5', 'upload-offset' => '0', 'content-type' => 'application/offset+octet-stream'], 'hello');
                $this->assertSame([412, '1.0.0', '1.0.0'], [$response->status, $response->headers['Tus-Version'], $response->headers['Tus-Resumable']]);
            }
        }
        $this->assertSame(0, $this->offset($id));
        $this->assertSame(1, DB::table('uploads')->count());
        $this->assertSame('1.0.0', $this->tus('HEAD', str_repeat('0', 32))->headers['Tus-Resumable']);
    }

    public function test_a_wrong_offset_is_a_conflict_and_changes_nothing(): void
    {
        $id = $this->createUpload(20);
        $this->append($id, 0, 'hello');
        foreach ([0, 4, 6, 20, 21] as $offset) {
            $this->assertSame(409, $this->append($id, $offset, 'x')->status);
        }
        $this->assertSame(5, $this->offset($id));
        $this->resume($id, 'hello'.str_repeat('b', 15));
    }

    /** @return iterable<string, array{string, array<string, string>, int}> */
    public static function badRequests(): iterable
    {
        yield 'no offset' => ['PATCH', ['upload-offset' => ''], 400];
        yield 'negative offset' => ['PATCH', ['upload-offset' => '-1'], 400];
        yield 'offset with a line break' => ['PATCH', ['upload-offset' => "0\n"], 400];
        yield 'offset beyond 64 bits' => ['PATCH', ['upload-offset' => '99999999999999999999'], 400];
        yield 'wrong content type' => ['PATCH', ['content-type' => 'application/octet-stream'], 415];
        yield 'unknown checksum algorithm' => ['PATCH', ['upload-checksum' => 'crc99 AAAA'], 400];
        yield 'checksum of the wrong size' => ['PATCH', ['upload-checksum' => 'sha1 AAAA'], 400];
        yield 'checksum without a value' => ['PATCH', ['upload-checksum' => 'sha1'], 400];
        yield 'no length' => ['POST', ['upload-length' => ''], 400];
        yield 'length that is no number' => ['POST', ['upload-length' => '1e3'], 400];
        yield 'length given later' => ['POST', ['upload-defer-length' => '1'], 400];
        yield 'joined uploads' => ['POST', ['upload-concat' => 'partial'], 400];
        yield 'more than the maximum' => ['POST', ['upload-length' => '5368709121'], 413];
        yield 'metadata that is not Base64' => ['POST', ['upload-metadata' => 'filename a.txt'], 400];
        yield 'the same key twice' => ['POST', ['upload-metadata' => 'a Yg==,a Yg=='], 400];
        yield 'metadata with a line break' => ['POST', ['upload-metadata' => "a Yg==\r\nSet-Cookie: x"], 400];
        yield 'metadata with an empty pair' => ['POST', ['upload-metadata' => 'a Yg==,,b'], 400];
        yield 'too much metadata' => ['POST', ['upload-metadata' => 'a '.str_repeat('AAAA', 1100)], 400];
        yield 'a total checksum that is none' => ['POST', ['upload-metadata' => 'sha256 '.base64_encode('abc')], 400];
        yield 'a method for the other address' => ['DELETE', [], 405];
    }

    /** @param  array<string, string>  $headers */
    #[DataProvider('badRequests')]
    public function test_a_bad_request_is_refused_and_leaves_nothing_behind(string $method, array $headers, int $status): void
    {
        $id = $this->createUpload(5);
        $good = ['upload-length' => '5', 'upload-offset' => '0', 'content-type' => 'application/offset+octet-stream'];
        $response = $this->tus($method, $method === 'PATCH' ? $id : null, $headers + $good, $method === 'PATCH' ? 'hello' : '');

        $this->assertSame($status, $response->status, $response->body);
        $this->assertSame(0, $this->offset($id));
        $this->assertSame(1, DB::table('uploads')->count());
    }

    public function test_more_bytes_than_announced_are_refused(): void
    {
        $id = $this->createUpload(25);
        $this->assertSame(413, $this->append($id, 0, str_repeat('x', 26))->status);
        $this->assertSame(0, $this->offset($id));

        // A client that does not say how much it sends. Whole pieces of ten from before the end are kept.
        $data = self::data(30);
        $this->assertSame(413, $this->append($id, 0, $data, ['content-length' => ''])->status);
        $this->assertLessThanOrEqual(25, $this->offset($id));
        $this->resume($id, substr($data, 0, 25));
    }

    public function test_a_checksum_covers_the_whole_request_or_nothing_is_stored(): void
    {
        $data = self::data(64);
        $id = $this->createUpload(64);
        $sum = fn (string $algorithm, string $bytes): array => ['upload-checksum' => $algorithm.' '.base64_encode(hash($algorithm, $bytes, true))];

        $this->assertSame(204, $this->append($id, 0, substr($data, 0, 30), $sum('sha1', substr($data, 0, 30)))->status);
        $this->assertSame(460, $this->append($id, 30, str_repeat('?', 34), $sum('sha256', substr($data, 30)))->status);
        $this->assertSame(30, $this->offset($id));
        // The connection breaks, so nobody can say whether the bytes were right.
        $this->assertSame(400, $this->append($id, 30, substr($data, 30, 25), $sum('md5', substr($data, 30)), announced: 34)->status);
        $this->assertSame(30, $this->offset($id));
        $this->assertNotFinished($id);

        $this->assertSame(204, $this->append($id, 30, substr($data, 30), $sum('md5', substr($data, 30)))->status);
        $this->assertFinished($id, $data);
    }

    public function test_a_broken_request_keeps_every_byte_that_arrived(): void
    {
        $data = self::data(35);
        $id = $this->createUpload(35);
        $this->append($id, 0, substr($data, 0, 23), announced: 35);

        $this->assertSame(23, $this->offset($id));
        $this->resume($id, $data);
    }

    public function test_a_deleted_upload_is_gone_with_its_files(): void
    {
        $open = $this->createUpload(20);
        $this->append($open, 0, 'hello');
        $finished = $this->createUpload(3);
        $this->append($finished, 0, 'abc');
        foreach ([$open, $finished] as $id) {
            $this->assertSame(204, $this->tus('DELETE', $id)->status);
            $this->assertSame([410, 410, 410], [$this->tus('HEAD', $id)->status, $this->append($id, 5, 'x')->status, $this->tus('DELETE', $id)->status]);
            $this->get("/api/uploads/{$id}/content")->assertStatus(410);
        }
        $this->assertSame([], glob($this->directory.'/*'));
    }

    public function test_unknown_ids_are_not_found_and_never_reach_the_disk(): void
    {
        foreach ([str_repeat('0', 32), 'x', '..', "a\0b", '../../composer.json', str_repeat('A', 32)] as $id) {
            $this->assertSame([404, 404, 404], [$this->tus('HEAD', $id)->status, $this->append($id, 0, 'x')->status, $this->tus('DELETE', $id)->status]);
        }
    }

    public function test_names_from_clients_are_only_ever_text(): void
    {
        $names = ['../../../etc/passwd', 'C:\\Windows\\win.ini', "a\0b.php", "\xff\xfe", '<script>alert(1)</script>', str_repeat('ä', 300)];
        foreach ($names as $name) {
            $id = $this->createUpload(1, ['filename' => $name]);
            $this->append($id, 0, 'x');
            $this->assertFinished($id, 'x');
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);
            $download = $this->get("/api/uploads/{$id}/content")->assertOk();
            $this->assertSame("attachment; filename=\"{$id}\"", $download->headers->get('Content-Disposition'));
            $this->getJson("/api/uploads/{$id}")->assertOk()->assertJson(['state' => 'finished']);
        }
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}(\.lock|\.use)?$/', basename($file));
        }
    }

    public function test_the_same_protocol_works_through_laravel(): void
    {
        $tus = ['Tus-Resumable' => '1.0.0'];
        $this->call('OPTIONS', '/api/uploads')->assertNoContent()->assertHeader('Tus-Version', '1.0.0');
        $url = $this->post('/api/uploads', [], $tus + ['Upload-Length' => '11'])->assertCreated()->headers->get('Location');
        $server = $this->transformHeadersToServerVars($tus + ['Upload-Offset' => '0', 'Content-Type' => 'application/offset+octet-stream', 'Content-Length' => '11']);
        $this->call('PATCH', (string) $url, server: $server, content: 'hello world')->assertNoContent()->assertHeader('Upload-Offset', '11');
        $this->call('HEAD', (string) $url, server: $this->transformHeadersToServerVars($tus))->assertOk()->assertHeader('Upload-Offset', '11');
        $this->assertSame('hello world', $this->get("{$url}/content")->assertOk()->streamedContent());
        $this->delete((string) $url, [], $tus)->assertNoContent();
        $this->call('HEAD', (string) $url, server: $this->transformHeadersToServerVars($tus))->assertStatus(410);
    }
}

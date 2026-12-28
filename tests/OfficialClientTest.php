<?php

declare(strict_types=1);

namespace Tests;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** tus-js-client, the official client for browsers and Node, against the real server. It knows nothing about us. */
final class OfficialClientTest extends TestCase
{
    public function test_it_uploads_over_connections_that_keep_breaking(): void
    {
        $server = $this->server(['UPLOAD_PIECE' => '65536']);
        $data = self::data(3_000_000);
        $result = $this->client($server->port, 'break', $data);

        $this->assertGreaterThanOrEqual(6, $result['breaks']);
        $this->assertFinished($result['id'], $data);
        $this->assertSame([3_000_000, 'finished'], [$result['length'], $this->getJson("/api/uploads/{$result['id']}")->json('state')]);
    }

    public function test_it_sends_in_chunks_with_metadata(): void
    {
        $data = self::data(500_000);
        $result = $this->client($this->server(['UPLOAD_PIECE' => '65536'])->port, 'chunks', $data);

        $this->assertFinished($result['id'], $data);
        $this->getJson("/api/uploads/{$result['id']}")->assertJson(['name' => 'Übergröße.bin']);
    }

    public function test_it_stops_and_another_client_continues(): void
    {
        $data = self::data(3_000_000);
        $result = $this->client($this->server(['UPLOAD_PIECE' => '65536'])->port, 'stop', $data);

        $this->assertGreaterThan(0, $result['continuedAt']);
        $this->assertFinished($result['id'], $data);
    }

    public function test_it_deletes_an_upload(): void
    {
        $result = $this->client($this->server(['UPLOAD_PIECE' => '65536'])->port, 'delete', self::data(3_000_000));

        $this->assertSame(410, $this->tus('HEAD', $result['id'])->status);
    }

    /** @return array<string, mixed> what upload.mjs printed */
    private function client(int $port, string $scenario, string $data): array
    {
        $node = (new ExecutableFinder)->find('node');
        if ($node === null || ! is_dir(base_path('node_modules/tus-js-client'))) {
            $this->markTestSkipped('Needs Node.js 18 or later, and "npm ci".');
        }
        $client = new Process([$node, __DIR__.'/Support/upload.mjs', (string) $port, $scenario], input: $data, timeout: 200);
        $client->run();
        $this->assertTrue($client->isSuccessful(), $client->getErrorOutput().$client->getOutput());

        return json_decode($client->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}

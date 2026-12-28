<?php

declare(strict_types=1);

namespace Tests;

use App\Tus\Protocol;
use App\Tus\StreamBody;
use App\Tus\TusRequest;
use App\Tus\TusResponse;
use App\Uploads\Catalogue;
use App\Uploads\Disk;
use App\Uploads\Ledger;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Child;
use Tests\Support\Server;

/** Every test gets an empty schema in a real PostgreSQL and an empty directory. Nothing is mocked. */
abstract class TestCase extends LaravelTestCase
{
    protected string $schema;

    protected string $directory;

    /** @var list<Child|Server> */
    private array $processes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $name = bin2hex(random_bytes(6));
        $this->schema = 'test_'.$name;
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'resumeup-test-'.$name;
        mkdir($this->directory);
        config(['database.connections.pgsql.search_path' => $this->schema, 'uploads.directory' => $this->directory]);
        DB::purge();
        DB::statement("CREATE SCHEMA {$this->schema}");
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->kill();
        }
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::statement("DROP SCHEMA {$this->schema} CASCADE");
        DB::disconnect();
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    /** @return array<string, string> what another process needs to see the same uploads */
    protected function environment(): array
    {
        return ['DB_SCHEMA' => $this->schema, 'UPLOAD_DIR' => $this->directory];
    }

    /**
     * A process that does one thing with the upload classes. It can be stopped at any step. See task.php.
     *
     * @param  array<string, mixed>  $task
     */
    protected function child(array $task): Child
    {
        return $this->processes[] = new Child($task, $this->environment());
    }

    /**
     * The real web server on a free port.
     *
     * @param  array<string, string>  $environment
     * @param  list<string>  $php  options for PHP
     */
    protected function server(array $environment = [], array $php = []): Server
    {
        return $this->processes[] = new Server($environment + $this->environment(), $php);
    }

    /**
     * One request to the protocol, in this process.
     *
     * @param  array<string, string>  $headers
     * @param  ?int  $announced  more than the body has, for a connection that breaks
     */
    protected function tus(string $method, ?string $id, array $headers = [], string $body = '', ?int $announced = null, string $client = 'test'): TusResponse
    {
        $stream = fopen('php://memory', 'w+b') ?: $this->fail();
        fwrite($stream, $body);
        rewind($stream);
        $length = $announced ?? strlen($body);

        return $this->app->make(Protocol::class)->handle(new TusRequest(
            $method, $id, $headers + ['tus-resumable' => '1.0.0', 'content-length' => (string) $length], new StreamBody($stream, $length), $client,
        ));
    }

    /** @param  array<string, string>  $metadata */
    protected function createUpload(int $length, array $metadata = [], string $client = 'test'): string
    {
        $pairs = array_map(fn (string $key, string $value): string => $key.' '.base64_encode($value), array_keys($metadata), $metadata);
        $response = $this->tus('POST', null, ['upload-length' => (string) $length] + ($pairs === [] ? [] : ['upload-metadata' => implode(',', $pairs)]), client: $client);
        $this->assertSame(201, $response->status, $response->body);

        return basename($response->headers['Location']);
    }

    /** @param  array<string, string>  $headers */
    protected function append(string $id, int $offset, string $body, array $headers = [], ?int $announced = null): TusResponse
    {
        return $this->tus('PATCH', $id, $headers + ['upload-offset' => (string) $offset, 'content-type' => 'application/offset+octet-stream'], $body, $announced);
    }

    protected function offset(string $id): int
    {
        $response = $this->tus('HEAD', $id);
        $this->assertSame(200, $response->status);

        return (int) $response->headers['Upload-Offset'];
    }

    /** Does what every client does after a break: ask where the upload stands, and send the rest. */
    protected function resume(string $id, string $data): void
    {
        $offset = $this->offset($id);
        if ($offset < strlen($data)) {
            $response = $this->append($id, $offset, substr($data, $offset));
            $this->assertSame(204, $response->status, $response->body);
        }
        $this->assertFinished($id, $data);
    }

    /** Finished, byte for byte the same, and announced exactly once. */
    protected function assertFinished(string $id, string $data): void
    {
        $upload = $this->app->make(Ledger::class)->get($id);
        $this->assertSame(['finished', strlen($data), hash('sha256', $data)], [$upload->state->value, $upload->offset, $upload->sha256]);
        $this->assertStringEqualsFile($this->app->make(Disk::class)->path($id), $data);
        $this->assertSame(1, DB::table('events')->where('upload_id', $id)->count(), 'Exactly one event');
        $this->assertSame(0, Artisan::call('uploads:work', ['--once' => true]));
        Artisan::call('uploads:work', ['--once' => true]);
        $this->assertSame([[$id, hash('sha256', $data)]], array_map(
            fn (object $file): array => [$file->upload_id, $file->sha256],
            array_values(array_filter($this->app->make(Catalogue::class)->latest(), fn (object $file): bool => $file->upload_id === $id)),
        ), 'Announced exactly once');
    }

    /** Nobody may see an unfinished upload as finished: not in the ledger, not in the outbox, not as a download. */
    protected function assertNotFinished(string $id): void
    {
        $this->assertNotSame('finished', DB::table('uploads')->where('id', $id)->value('state'));
        $this->assertSame(0, DB::table('events')->where('upload_id', $id)->count());
        $this->assertContains($this->get("/api/uploads/{$id}/content")->status(), [404, 409, 410]);
    }

    protected function waitFor(callable $condition, string $what, ?int $seconds = null): void
    {
        $deadline = microtime(true) + ($seconds ?? (int) (getenv('TEST_PATIENCE') ?: 100));
        while (! $condition()) {
            if (microtime(true) > $deadline) {
                $this->fail("Gave up waiting for {$what}.");
            }
            usleep(5_000);
        }
    }

    /** Test data in which every place is different, so that a shifted or repeated part cannot go unnoticed. */
    protected static function data(int $length, string $seed = 'a'): string
    {
        $data = '';
        for ($n = 0; strlen($data) < $length; $n++) {
            $data .= hash('sha256', $seed.$n, true);
        }

        return substr($data, 0, $length);
    }
}

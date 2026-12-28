<?php

declare(strict_types=1);

namespace Tests\Support;

use Local\LocalPostgres;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Symfony\Component\Process\Process;

/** The web server of this project as a process, and a plain HTTP client that can break off anywhere. */
final class Server
{
    public readonly int $port;

    private Process $process;

    /**
     * @param  array<string, string>  $environment
     * @param  list<string>  $php
     */
    public function __construct(array $environment, array $php = [])
    {
        $this->port = LocalPostgres::freePort();
        $this->process = new Process(
            [PHP_BINARY, ...$php, 'artisan', 'uploads:serve', "--port={$this->port}"],
            dirname(__DIR__, 2), $environment, timeout: null,
        );
        $this->start();
    }

    public function start(): void
    {
        $this->process->start();
        $deadline = microtime(true) + 100;
        while (($socket = @stream_socket_client("tcp://127.0.0.1:{$this->port}", timeout: 1)) === false) {
            Assert::assertTrue($this->process->isRunning() && microtime(true) < $deadline, 'The server did not start: '.$this->process->getErrorOutput().$this->process->getOutput());
            usleep(20_000);
        }
        fclose($socket);
    }

    public function kill(): void
    {
        if ($this->process->isRunning()) {
            $this->process->signal(9);
            $this->process->wait();
        }
        // On Windows the port can outlive the process for a moment, and the next server would seem to be up already.
        while ($socket = @stream_socket_client("tcp://127.0.0.1:{$this->port}", timeout: 1)) {
            fclose($socket);
            usleep(20_000);
        }
    }

    public function assertStillRunning(): void
    {
        Assert::assertTrue($this->process->isRunning(), 'The server died: '.$this->process->getErrorOutput().$this->process->getOutput());
    }

    public function processId(): int
    {
        return $this->process->getPid() ?? throw new RuntimeException('The server is not running.');
    }

    /** @return resource */
    public function connect(): mixed
    {
        $socket = stream_socket_client("tcp://127.0.0.1:{$this->port}", timeout: 60) ?: throw new RuntimeException('No connection.');
        stream_set_timeout($socket, 100);

        return $socket;
    }

    /**
     * Sends the head of a request and as much of the body as given, and leaves the connection open.
     *
     * @param  array<string, string|int>  $headers
     * @return resource
     */
    public function begin(string $method, string $path, array $headers = [], string $body = ''): mixed
    {
        $socket = $this->connect();
        $head = "{$method} {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\n";
        foreach ($headers + ['Tus-Resumable' => '1.0.0'] as $name => $value) {
            $head .= "{$name}: {$value}\r\n";
        }
        self::send($socket, "{$head}\r\n{$body}");

        return $socket;
    }

    /** @param  resource  $socket */
    public static function send(mixed $socket, string $bytes): bool
    {
        while ($bytes !== '') {
            $sent = @fwrite($socket, $bytes);
            if ($sent === false || $sent === 0) {
                return false;
            }
            $bytes = substr($bytes, $sent);
        }

        return true;
    }

    /**
     * Reads one answer.
     *
     * @param  resource  $socket
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public static function answer(mixed $socket, bool $hasBody = true): array
    {
        $line = (string) fgets($socket);
        Assert::assertMatchesRegularExpression('~^HTTP/1\.1 \d{3}~', $line, 'No answer');
        $headers = [];
        while (($header = rtrim((string) fgets($socket))) !== '') {
            [$name, $value] = explode(':', $header, 2);
            $headers[strtolower($name)] = trim($value);
        }
        $body = $hasBody && isset($headers['content-length']) ? (string) stream_get_contents($socket, (int) $headers['content-length']) : '';
        if ($hasBody && ($headers['transfer-encoding'] ?? '') === 'chunked') {
            while (($size = (int) hexdec(rtrim((string) fgets($socket)))) > 0) {
                $body .= stream_get_contents($socket, $size);
                fgets($socket);
            }
        }

        return ['status' => (int) substr($line, 9, 3), 'headers' => $headers, 'body' => $body];
    }

    /**
     * A whole request with its answer.
     *
     * @param  array<string, string|int>  $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function request(string $method, string $path, array $headers = [], string $body = ''): array
    {
        $socket = $this->begin($method, $path, $headers + ['Content-Length' => strlen($body)], $body);
        $answer = self::answer($socket, $method !== 'HEAD' && ($headers['X-HTTP-Method-Override'] ?? '') !== 'HEAD');
        fclose($socket);

        return $answer;
    }

    /** @return string the address of a new upload */
    public function create(int $length): string
    {
        $answer = $this->request('POST', '/api/uploads', ['Upload-Length' => $length]);
        Assert::assertSame(201, $answer['status'], $answer['body']);

        return $answer['headers']['location'];
    }

    public function offset(string $path): int
    {
        $answer = $this->request('HEAD', $path);
        Assert::assertSame(200, $answer['status']);

        return (int) $answer['headers']['upload-offset'];
    }

    /**
     * Begins a PATCH that announces all bytes from here to the end.
     *
     * @return resource
     */
    public function beginPatch(string $path, int $offset, int $announced, string $body): mixed
    {
        return $this->begin('PATCH', $path, [
            'Content-Type' => 'application/offset+octet-stream', 'Upload-Offset' => $offset, 'Content-Length' => $announced,
        ], $body);
    }
}

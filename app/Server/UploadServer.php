<?php

declare(strict_types=1);

namespace App\Server;

use Amp\ByteStream\ReadableIterableStream;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\DefaultHttpDriverFactory;
use Amp\Http\Server\Driver\SocketClientFactory;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\InternetAddress;
use Amp\Socket\ResourceServerSocketFactory;
use App\Tus\Protocol;
use App\Tus\TusRequest;
use Generator;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request as LaravelRequest;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * A web server in one PHP process. It hands over the bytes of a request as they arrive, and all of them when the
 * connection breaks. Ordinary PHP web servers do not; see ADR 3.
 *
 * Uploads run side by side, each in a fiber. Everything else goes through Laravel, one request at a time.
 */
final readonly class UploadServer implements RequestHandler
{
    private const TYPES = ['css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'txt' => 'text/plain; charset=utf-8'];

    private const MAX_OTHER_BODY = 65_536;

    /** @var array<string, string> path in the address => file */
    private array $assets;

    public function __construct(private Protocol $protocol, private Kernel $laravel, private LoggerInterface $log, private int $silence, string $public)
    {
        $assets = [];
        foreach (array_keys(self::TYPES) as $type) {
            foreach (glob("{$public}/*.{$type}") ?: [] as $file) {
                $assets['/'.basename($file)] = $file;
            }
        }
        $this->assets = $assets;
    }

    /** @param  int<0, 65535>  $port */
    public function start(string $host, int $port): SocketHttpServer
    {
        $server = new SocketHttpServer(
            $this->log,
            new ResourceServerSocketFactory,
            new SocketClientFactory($this->log),
            allowedMethods: null,
            httpDriverFactory: new DefaultHttpDriverFactory(
                $this->log,
                streamTimeout: $this->silence, // a connection without a byte for so many seconds is closed
                bodySizeLimit: PHP_INT_MAX, // the protocol has its own limits
                http2Enabled: false,
            ),
        );
        $server->expose(new InternetAddress($host, $port));
        $server->start($this, new DefaultErrorHandler);

        return $server;
    }

    public function handleRequest(Request $request): Response
    {
        $path = $request->getUri()->getPath();
        $method = strtoupper($request->getHeader('x-http-method-override') ?? $request->getMethod());

        if (in_array($method, Protocol::METHODS, true) && preg_match('~^'.Protocol::PATH.'(?:/([^/]+))?$~D', $path, $match)) {
            $answer = $this->protocol->handle(new TusRequest(
                $method,
                $match[1] ?? null,
                array_map(fn (array $values): string => $values[0], $request->getHeaders()),
                new ArrivingBody($request->getBody()),
                $this->address($request),
            ));

            return new Response($answer->status, $answer->headers, $answer->body);
        }
        if (isset($this->assets[$path]) && in_array($method, ['GET', 'HEAD'], true)) {
            $file = $this->assets[$path];

            return new Response(200, ['Content-Type' => self::TYPES[pathinfo($file, PATHINFO_EXTENSION)]], (string) file_get_contents($file));
        }

        return $this->throughLaravel($request);
    }

    /** From the first line of the application to the last there is no waiting, so requests cannot get mixed up. */
    private function throughLaravel(Request $request): Response
    {
        $body = '';
        while (($bytes = $request->getBody()->read()) !== null) {
            $body .= $bytes;
            if (strlen($body) > self::MAX_OTHER_BODY) {
                return new Response(413);
            }
        }
        $request->removeHeader('range'); // downloads are sent whole
        $server = ['REMOTE_ADDR' => $this->address($request)];
        foreach ($request->getHeaders() as $name => $values) {
            $name = strtoupper(strtr($name, '-', '_'));
            $server[in_array($name, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $name : "HTTP_{$name}"] = implode(', ', $values);
        }
        $uri = $request->getUri();
        $incoming = LaravelRequest::create(
            'http://'.$uri->getAuthority().$uri->getPath().($uri->getQuery() === '' ? '' : '?'.$uri->getQuery()),
            $request->getMethod(), server: $server, content: $body,
        );
        $outgoing = $this->laravel->handle($incoming);
        $outgoing->prepare($incoming);
        $this->laravel->terminate($incoming, $outgoing);

        $headers = [];
        foreach ($outgoing->headers->all() as $name => $values) {
            if ($name !== '') {
                $headers[$name] = array_values(array_filter($values, is_string(...)));
            }
        }
        if (! $outgoing instanceof BinaryFileResponse) {
            return new Response($outgoing->getStatusCode(), $headers, (string) $outgoing->getContent());
        }

        return new Response($outgoing->getStatusCode(), ['accept-ranges' => 'none'] + $headers, new ReadableIterableStream($this->pieces($outgoing->getFile()->getPathname())));
    }

    /** @return Generator<int, string> */
    private function pieces(string $path): Generator
    {
        $file = fopen($path, 'rb') ?: throw new RuntimeException('A finished file could not be opened.');
        while (($bytes = fread($file, 262_144)) !== false && $bytes !== '') {
            yield $bytes;
        }
        fclose($file);
    }

    private function address(Request $request): string
    {
        $address = $request->getClient()->getRemoteAddress();

        return $address instanceof InternetAddress ? $address->getAddress() : 'local';
    }
}

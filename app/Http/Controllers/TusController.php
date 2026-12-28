<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Tus\Protocol;
use App\Tus\StreamBody;
use App\Tus\TusRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The upload protocol behind an ordinary PHP web server. It is correct there too, but most of them throw away
 * a part of a broken request, or all of it. The server in App\Server does not; see ADR 3.
 */
final readonly class TusController
{
    public function __construct(private Protocol $protocol) {}

    /** The tus 1.0 protocol */
    public function __invoke(Request $request, ?string $id = null): Response
    {
        $headers = array_map(fn (array $values): string => (string) $values[0], $request->headers->all());
        $length = $headers['content-length'] ?? '';
        $response = $this->protocol->handle(new TusRequest(
            $request->getMethod(),
            $id,
            $headers,
            new StreamBody($request->getContent(true), ctype_digit($length) ? (int) $length : null),
            $request->ip() ?? 'unknown',
        ));

        return new Response($response->body, $response->status, $response->headers);
    }
}

<?php

declare(strict_types=1);

namespace App\Tus;

use App\Uploads\Body;

/** What the protocol needs to know of a request, whichever web server it came through. */
final readonly class TusRequest
{
    public string $method;

    /** @param  array<string, string>  $headers  with names in lower case */
    public function __construct(
        string $method,
        /** null for the address where uploads are created */
        public ?string $id,
        public array $headers,
        public Body $body,
        /** Whose uploads are counted together. There is no sign-in here, so this is the IP address. */
        public string $client,
    ) {
        // For clients that cannot send PATCH or DELETE.
        $this->method = strtoupper($headers['x-http-method-override'] ?? $method);
    }
}

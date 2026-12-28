<?php

declare(strict_types=1);

namespace App\Uploads;

/** The bytes of one PATCH request, as they arrive. */
interface Body
{
    /**
     * Waits for more bytes.
     *
     * @param  ?float  $patience  after this many seconds without a byte, return an empty string
     * @return ?string null at the end, and also when the connection broke
     */
    public function read(?float $patience = null): ?string;

    /** Whether everything arrived that the client announced. */
    public function isComplete(): bool;
}

<?php

declare(strict_types=1);

namespace App\Server;

use Amp\ByteStream\StreamException;
use Amp\CancelledException;
use Amp\Future;
use Amp\Http\Server\ClientException;
use Amp\Http\Server\RequestBody;
use Amp\TimeoutCancellation;
use App\Uploads\Body;

use function Amp\async;

/** The body of a request that is still coming in. Waiting for it lets other requests run. */
final class ArrivingBody implements Body
{
    /** @var ?Future<?string> a read that outlived somebody's patience; its bytes are for the next one */
    private ?Future $pending = null;

    private bool $complete = false;

    public function __construct(private readonly RequestBody $body) {}

    public function read(?float $patience = null): ?string
    {
        if ($this->pending === null) {
            $this->pending = async($this->body->read(...));
            $this->pending->ignore(); // if the upload is taken over meanwhile, nobody will ask for the result
        }
        try {
            $bytes = $this->pending->await($patience === null ? null : new TimeoutCancellation($patience));
        } catch (CancelledException) {
            return '';
        } catch (ClientException|StreamException) {
            return null; // the connection broke, or was silent for too long
        }
        $this->pending = null;
        $this->complete = $bytes === null;

        return $bytes;
    }

    public function isComplete(): bool
    {
        return $this->complete;
    }
}

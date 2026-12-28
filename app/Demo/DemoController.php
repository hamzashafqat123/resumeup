<?php

declare(strict_types=1);

namespace App\Demo;

use App\Uploads\Disk;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final readonly class DemoController
{
    public function __construct(private Disk $disk) {}

    public function kill(): Response
    {
        $this->disk instanceof SlowDisk && $this->disk->orderKill();

        return new Response(status: 204);
    }

    /** What the server was doing when it was killed the last time */
    public function killed(): JsonResponse
    {
        return new JsonResponse($this->disk instanceof SlowDisk ? $this->disk->lastKill() : null);
    }
}

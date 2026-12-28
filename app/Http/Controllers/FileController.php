<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Uploads\Catalogue;
use App\Uploads\Disk;
use App\Uploads\Ledger;
use App\Uploads\Metadata;
use App\Uploads\State;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final readonly class FileController
{
    public function __construct(private Ledger $ledger, private Disk $disk, private Catalogue $catalogue) {}

    /** The files that the application has been told about, newest first */
    public function index(): JsonResponse
    {
        return new JsonResponse(['files' => $this->catalogue->latest()]);
    }

    /** Where an upload stands */
    public function show(string $id): JsonResponse
    {
        $upload = $this->ledger->get($id);

        return new JsonResponse([
            'id' => $upload->id,
            'name' => Metadata::parse($upload->metadata)->filename(),
            // Nobody has checked a received upload yet, so it is not called anything better than that.
            'state' => $upload->state->value,
            'length' => $upload->length,
            'offset' => $upload->offset,
            'sha256' => $upload->sha256,
        ]);
    }

    /** The finished file. An unfinished one is refused with 409 */
    public function content(string $id): BinaryFileResponse
    {
        if ($this->ledger->get($id)->state !== State::Finished) {
            throw new ConflictHttpException('This upload is not finished.');
        }

        // Never the name or the type that the client sent: this must not open as a web page.
        return new BinaryFileResponse($this->disk->path($id), headers: [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => "attachment; filename=\"{$id}\"",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

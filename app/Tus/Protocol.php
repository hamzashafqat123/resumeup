<?php

declare(strict_types=1);

namespace App\Tus;

use App\Http\Problem;
use App\Uploads\Checksum;
use App\Uploads\Cleaner;
use App\Uploads\Creator;
use App\Uploads\Finisher;
use App\Uploads\Ledger;
use App\Uploads\Metadata;
use App\Uploads\Receiver;
use App\Uploads\Refusal;
use App\Uploads\Settings;
use App\Uploads\State;
use App\Uploads\Upload;
use Throwable;

/** The tus 1.0 protocol: headers in, headers out. Everything about storing is in App\Uploads. */
final readonly class Protocol
{
    public const PATH = '/api/uploads';

    public const METHODS = ['OPTIONS', 'POST', 'HEAD', 'PATCH', 'DELETE'];

    private const VERSION = '1.0.0';

    private const EXTENSIONS = 'creation,expiration,checksum,termination';

    public function __construct(
        private Ledger $ledger,
        private Creator $creator,
        private Receiver $receiver,
        private Finisher $finisher,
        private Cleaner $cleaner,
        private Settings $settings,
    ) {}

    public function handle(TusRequest $request): TusResponse
    {
        try {
            $response = $this->answer($request);
        } catch (Throwable $e) {
            $e instanceof Refusal || report($e);
            $problem = Problem::from($e);
            $response = new TusResponse($problem->status, $problem->headers, $request->method === 'HEAD' ? '' : $problem->json());
        }

        return new TusResponse($response->status, ['Tus-Resumable' => self::VERSION] + $response->headers, $response->body);
    }

    private function answer(TusRequest $request): TusResponse
    {
        if ($request->method === 'OPTIONS') {
            return new TusResponse(204, [
                'Tus-Version' => self::VERSION,
                'Tus-Extension' => self::EXTENSIONS,
                'Tus-Max-Size' => (string) $this->settings->maxSize,
                'Tus-Checksum-Algorithm' => implode(',', Checksum::ALGORITHMS),
            ]);
        }
        if (($request->headers['tus-resumable'] ?? '') !== self::VERSION) {
            return new TusResponse(412, ['Tus-Version' => self::VERSION]);
        }

        return match (true) {
            $request->id === null && $request->method === 'POST' => $this->create($request),
            $request->id !== null && $request->method === 'HEAD' => $this->offset($request->id),
            $request->id !== null && $request->method === 'PATCH' => $this->append($request, $request->id),
            $request->id !== null && $request->method === 'DELETE' => $this->terminate($request->id),
            default => new TusResponse(405, ['Allow' => $request->id === null ? 'OPTIONS, POST' : 'OPTIONS, GET, HEAD, PATCH, DELETE']),
        };
    }

    private function create(TusRequest $request): TusResponse
    {
        if (isset($request->headers['upload-defer-length'])) {
            throw Refusal::invalid('This server needs to know the length of an upload from the start: send Upload-Length.');
        }
        if (isset($request->headers['upload-concat'])) {
            throw Refusal::invalid('This server does not join uploads (Upload-Concat).');
        }
        $length = $this->number($request, 'upload-length') ?? throw Refusal::invalid('Upload-Length is missing.');
        $upload = $this->creator->create($length, Metadata::parse($request->headers['upload-metadata'] ?? ''), $request->client);

        return new TusResponse(201, ['Location' => self::PATH.'/'.$upload->id] + $this->expiry($upload));
    }

    private function offset(string $id): TusResponse
    {
        $upload = $this->ledger->get($id);
        if ($upload->state === State::Received) {
            // To a client, this answer would mean that the file is done. So check it first.
            $upload = $this->finisher->finish($id);
        }

        return new TusResponse(200, [
            'Upload-Offset' => (string) $upload->offset,
            'Upload-Length' => (string) $upload->length,
            'Cache-Control' => 'no-store',
        ] + ($upload->metadata === '' ? [] : ['Upload-Metadata' => $upload->metadata]) + $this->expiry($upload));
    }

    private function append(TusRequest $request, string $id): TusResponse
    {
        if (($request->headers['content-type'] ?? '') !== 'application/offset+octet-stream') {
            throw Refusal::wrongType();
        }
        $upload = $this->receiver->receive(
            $id,
            $this->number($request, 'upload-offset') ?? throw Refusal::invalid('Upload-Offset is missing.'),
            $request->body,
            $this->number($request, 'content-length'),
            isset($request->headers['upload-checksum']) ? Checksum::parse($request->headers['upload-checksum']) : null,
        );

        return new TusResponse(204, ['Upload-Offset' => (string) $upload->offset] + $this->expiry($upload));
    }

    private function terminate(string $id): TusResponse
    {
        $this->cleaner->terminate($id);

        return new TusResponse(204);
    }

    private function number(TusRequest $request, string $header): ?int
    {
        $value = $request->headers[$header] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (! preg_match('/^[0-9]{1,18}$/D', $value)) {
            throw Refusal::invalid("{$header} must be a whole number that is not negative.");
        }

        return (int) $value;
    }

    /** @return array<non-empty-string, string> only unfinished uploads expire */
    private function expiry(Upload $upload): array
    {
        return $upload->state === State::Open ? ['Upload-Expires' => gmdate('D, d M Y H:i:s', $upload->expiresAt).' GMT'] : [];
    }
}

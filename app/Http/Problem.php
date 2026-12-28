<?php

declare(strict_types=1);

namespace App\Http;

use App\Uploads\Refusal;
use Illuminate\Database\LostConnectionDetector;
use Illuminate\Http\JsonResponse;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Turns every exception into problem details (RFC 9457): { type, title, status, detail }. */
final readonly class Problem
{
    /** @var array<non-empty-string, string> */
    public array $headers;

    /** @param  array<non-empty-string, string>  $headers */
    private function __construct(private string $type, public int $status, private string $detail, array $headers = [])
    {
        $this->headers = ['Content-Type' => 'application/problem+json'] + $headers;
    }

    public static function from(Throwable $e): self
    {
        if ($e instanceof Refusal) {
            return new self('urn:resumeup:'.$e->reason, $e->status, $e->getMessage());
        }
        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();

            return new self('about:blank', $status, $e->getMessage() ?: (Response::$statusTexts[$status] ?? 'Error'), $e->getHeaders());
        }
        if ($e instanceof PDOException && self::isTemporary($e)) {
            return new self('urn:resumeup:database-busy', 503, 'The database did not answer. Nothing that was confirmed is lost. Try again.', ['Retry-After' => '1']);
        }

        return new self('about:blank', 500, config('app.debug') ? $e->getMessage() : 'Something went wrong.');
    }

    public function json(): string
    {
        return json_encode([
            'type' => $this->type,
            'title' => Response::$statusTexts[$this->status] ?? ($this->status === 460 ? 'Checksum Mismatch' : 'Error'),
            'status' => $this->status,
            'detail' => $this->detail,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function toResponse(): JsonResponse
    {
        return JsonResponse::fromJsonString($this->json(), $this->status, $this->headers);
    }

    /** Lock timeouts, restarts and lost connections. Never a broken constraint: that is a bug. */
    private static function isTemporary(PDOException $e): bool
    {
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());

        return in_array(substr($state, 0, 2), ['08', '40', '53', '57'], true)
            || in_array($state, ['55P03', '25P03'], true)
            || (new LostConnectionDetector)->causedByLostConnection($e);
    }
}

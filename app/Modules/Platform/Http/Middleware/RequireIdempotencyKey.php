<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Middleware;

use App\Modules\Platform\Domain\Contracts\IdempotencyStore;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Idempotency\IdempotencyRecord;
use App\Modules\Platform\Http\Problem\Problem;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Every state-changing request carries an Idempotency-Key, and a repeat gets
 * the first answer rather than a second charge.
 *
 * The header is required, not optional: a client that retries a timed-out
 * payment without one has no way to ask "did that go through?", and the honest
 * answer would be a second charge.
 */
final class RequireIdempotencyKey
{
    private const HEADER = 'Idempotency-Key';

    private const STATE_CHANGING = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(
        private readonly IdempotencyStore $store,
        private readonly TenantContext $tenants,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->method(), self::STATE_CHANGING, true)) {
            return $next($request);
        }

        $key = $request->header(self::HEADER);

        if (! is_string($key) || trim($key) === '') {
            return Problem::response(
                400,
                'idempotency-key-required',
                'Idempotency-Key required',
                'Every state-changing request must carry an Idempotency-Key header.'
            );
        }

        if (! $this->tenants->has()) {
            // A key is unique per tenant; with no tenant bound there is nowhere
            // to record it, and recording it globally would leak one tenant's
            // key space into another's.
            return Problem::response(
                400,
                'tenant-required',
                'Idempotency-Key required',
                'A tenant must be bound before a keyed operation can be recorded.'
            );
        }

        $endpoint = $request->method().' '.'/'.ltrim($request->path(), '/');
        $requestHash = hash('sha256', (string) $request->getContent());

        $existing = $this->store->claim($key, $endpoint, $requestHash);

        if ($existing !== null) {
            return $this->answerFromRecord($existing, $requestHash);
        }

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            // The operation may or may not have happened, and the caller has to
            // be able to try again — so the key goes back rather than being
            // remembered with a server error attached to it.
            $this->store->release($key, $endpoint);

            throw $e;
        }

        if ($response->getStatusCode() >= 500) {
            $this->store->release($key, $endpoint);

            return $response;
        }

        $this->store->complete($key, $endpoint, $response->getStatusCode(), (string) $response->getContent());

        return $response;
    }

    private function answerFromRecord(
        IdempotencyRecord $record,
        string $requestHash,
    ): Response {
        if ($record->requestHash !== $requestHash) {
            return Problem::response(
                422,
                'idempotency-key-reused',
                'Idempotency-Key reused with a different request',
                'This Idempotency-Key was used for a different request body on this endpoint.'
            );
        }

        if (! $record->isComplete()) {
            return Problem::response(
                409,
                'operation-in-progress',
                'Operation already in progress',
                'A request with this Idempotency-Key is still running. Retry once it has answered.'
            );
        }

        return new Response(
            $record->responseBody ?? '',
            $record->responseStatus ?? 200,
            [
                'Content-Type' => 'application/json',
                'Idempotent-Replay' => 'true',
            ]
        );
    }
}

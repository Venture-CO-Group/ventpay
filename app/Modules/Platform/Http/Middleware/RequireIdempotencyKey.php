<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Middleware;

use App\Http\Problem\Problem;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\IdempotencyStore;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Idempotency\IdempotencyRecord;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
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

    /**
     * Headers worth restoring on a replay. The body is returned byte for byte;
     * these are what make the response mean the same thing.
     */
    private const REPLAYED_HEADERS = ['Content-Type', 'Location'];

    public function __construct(
        private readonly IdempotencyStore $store,
        private readonly TenantContext $tenants,
        private readonly CurrentActor $actors,
    ) {}

    /**
     * `$mode === 'keyed-body'` stores a keyed digest of the request body instead of a plain hash (ADR 0014).
     *
     * `$mode === 'no-store'` is the one opt-out this middleware has (ADR
     * 0003 "Titkok"): the signing-key reveal's response carries a secret
     * that must never be written to the idempotency store, memoised and
     * replayed to a caller who asks twice. The key is still claimed, so two
     * concurrent requests do not both run the handler — but a SUCCESSFUL
     * response is released rather than completed, so a second request
     * reaches the handler again instead of receiving a stored copy of the
     * first answer. The handler itself is what then refuses a second live
     * reveal (`AlreadyRevealed`, 409) — this middleware stores nothing
     * either way.
     */
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        // A programming error, not a request-shaped one (NIT, packet 2
        // review): the only caller of a middleware parameter is a route
        // definition, and a typo in `idempotency:no-stor` must fail loudly
        // at the route, not silently fall through to the ordinary
        // memoising behaviour on every request the route ever serves.
        if ($mode !== null && ! in_array($mode, ['no-store', 'keyed-body'], true)) {
            throw new InvalidArgumentException("Unknown idempotency mode '{$mode}'; the modes are 'no-store' and 'keyed-body'.");
        }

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

        $operation = $this->operation($request);
        $fingerprint = $this->fingerprint($request, $mode === 'keyed-body');

        // The operation is part of the fingerprint: reusing a key for a
        // different operation is a conflict, not a second operation.
        //
        // So is the caller (HUMAN-QUEUE #157). Keys are stored per tenant, and
        // the stored answer is returned BEFORE the handler — so before the
        // handler's own visibility check (a service client's customer-ref
        // prefix). Without the caller in the fingerprint, another client of
        // the same tenant that sent the exact key and body would receive the
        // first caller's response. With it, that is key reuse (422): it gets
        // nothing back and the handler does not run.
        $fingerprint = hash('sha256', $operation.'|'.$this->caller().'|'.$fingerprint);

        $existing = $this->store->claim($key, $operation, $fingerprint);

        if ($existing !== null) {
            return $this->answerFromRecord($existing, $fingerprint);
        }

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            // The operation may or may not have happened, and the caller has to
            // be able to try again — so the key goes back rather than being
            // remembered with a server error attached to it.
            $this->store->release($key, $fingerprint);

            throw $e;
        }

        if ($this->failedValidationOnTheWeb($request, $response)) {
            // A web form's validation failure is a REDIRECT carrying errors —
            // 302, not 422 — and memoised as a success it pinned the key: the
            // corrected resubmission, same key and a different body, was
            // refused as key reuse. Nothing was written, so the key goes back.
            //
            // The contract this relies on: a web controller flashes `errors`
            // ONLY on a path that wrote nothing. One that writes and then
            // flashes a warning into the error bag would make its request
            // repeatable — use another flash key for that.
            $this->store->release($key, $fingerprint);

            return $response;
        }

        if ($response->getStatusCode() >= 400) {
            // Only a successful response is memoised. A 4xx can be an
            // authorization or currency error raised *after* the provider
            // charged, and remembering it would shut the retry path for a day.
            // "Same key, different request" is still 422 — the middleware
            // computes that, it is not a stored answer.
            $this->store->release($key, $fingerprint);

            return $response;
        }

        if ($mode === 'no-store') {
            $this->store->release($key, $fingerprint);

            return $response;
        }

        $this->store->complete(
            $key,
            $fingerprint,
            $response->getStatusCode(),
            (string) $response->getContent(),
            $this->headersToStore($response),
        );

        return $response;
    }

    /**
     * Who is asking: the actor the authenticating middleware bound (a service
     * client's id, a member's ventSSO subject), or `system` when none did.
     */
    private function caller(): string
    {
        $actor = $this->actors->actor();

        return $actor->type.':'.($actor->id ?? '');
    }

    private function failedValidationOnTheWeb(Request $request, Response $response): bool
    {
        if (! $response->isRedirection() || ! $request->hasSession()) {
            return false;
        }

        // Flashed by THIS request — not errors left over from the last one.
        $flashed = (array) $request->session()->get('_flash.new', []);

        return in_array('errors', $flashed, true);
    }

    /**
     * The operation this key belongs to.
     *
     * The route name and its resolved parameters, not the raw path: path()
     * returns the undecoded form, so `/subs/sub_1/cancel` and
     * `/subs/sub%5F1/cancel` looked like two different operations and the same
     * key ran the handler twice.
     */
    private function operation(Request $request): string
    {
        $route = $request->route();

        if ($route === null) {
            return $request->method().' '.rawurldecode('/'.ltrim($request->path(), '/'));
        }

        $name = $route->getName() ?? $route->uri();

        $parameters = $route->parameters();
        ksort($parameters);

        $rendered = [];

        foreach ($parameters as $parameter => $value) {
            $rendered[] = $parameter.'='.$this->stringify($value);
        }

        return $request->method().' '.$name.($rendered === [] ? '' : '?'.implode('&', $rendered));
    }

    /**
     * A fingerprint of what was asked, so the same key with a different request
     * is a conflict rather than a silent replay of the wrong answer.
     *
     * The query string counts (?dry_run=1 is not ?dry_run=0), parameter order
     * does not, and uploaded files are hashed by content — a multipart body is
     * unreadable through php://input, so hashing the raw body gave every upload
     * the hash of the empty string.
     */
    private function fingerprint(Request $request, bool $keyedBody = false): string
    {
        $query = $request->query();
        ksort($query);

        $files = [];

        foreach ($request->allFiles() as $field => $file) {
            $files[$field] = $this->hashFiles($file);
        }

        ksort($files);

        $body = (string) $request->getContent();

        if ($body === '' && ($request->allFiles() !== [] || $request->post() !== [])) {
            $input = $request->post();
            ksort($input);
            $body = (string) json_encode($input);
        }

        // `keyed-body` (ADR 0014): the body carries a secret. The store keeps an HMAC under a key derived from the
        // application key, so what it holds cannot be matched against guesses of the secret — yet the same secret
        // still gives the same digest, and another one a different digest (the key-reuse 422).
        if ($keyedBody) {
            $body = hash_hmac('sha256', $body, hash_hmac('sha256', 'ventpay-idempotency-secret-body-v1', (string) config('app.key')));
        }

        return hash('sha256', (string) json_encode([
            'query' => $query,
            'files' => $files,
            'body' => $body,
        ]));
    }

    /**
     * @param  UploadedFile|array<int|string, mixed>  $file
     * @return string|array<int|string, mixed>
     */
    private function hashFiles(UploadedFile|array $file): string|array
    {
        if ($file instanceof UploadedFile) {
            return hash_file('sha256', $file->getPathname()).':'.$file->getClientOriginalName();
        }

        $hashes = [];

        foreach ($file as $index => $nested) {
            if ($nested instanceof UploadedFile || is_array($nested)) {
                $hashes[$index] = $this->hashFiles($nested);
            }
        }

        return $hashes;
    }

    /**
     * @return array<string, string>
     */
    private function headersToStore(Response $response): array
    {
        $headers = [];

        foreach (self::REPLAYED_HEADERS as $header) {
            $value = $response->headers->get($header);

            if (is_string($value)) {
                $headers[$header] = $value;
            }
        }

        return $headers;
    }

    private function answerFromRecord(IdempotencyRecord $record, string $fingerprint): Response
    {
        if (! hash_equals($record->requestHash, $fingerprint)) {
            return Problem::response(
                422,
                'idempotency-key-reused',
                'Idempotency-Key reused with a different request',
                'This Idempotency-Key was used for a different request on this operation.'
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
            $record->responseHeaders + ['Idempotent-Replay' => 'true'],
        );
    }

    private function stringify(mixed $value): string
    {
        return match (true) {
            is_scalar($value) => (string) $value,
            $value instanceof Model => (string) $value->getKey(),
            default => hash('sha256', (string) json_encode($value)),
        };
    }
}

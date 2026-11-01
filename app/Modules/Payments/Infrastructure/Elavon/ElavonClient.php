<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Elavon;

use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Infrastructure\GatewayAccounts;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\ReadsPayloadDepth;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use JsonException;

/**
 * The HTTP half of the Elavon adapter: JSON over TLS, HTTP Basic with the
 * merchant alias and the secret key, `Accept-Version: 1`.
 *
 * Hand-written on Laravel's client, no SDK — a provider's types must not
 * spread past the adapter. Every call first passes the account gate (a
 * credential of one world must meet the account recorded for that world).
 *
 * Bodies are never logged and never put in an exception message: a response
 * can carry the shopper's e-mail, and Laravel's client puts request headers —
 * our secret — into its own exception text, so `throw()` is never called.
 *
 * Retries: a READ is retried twice on a dropped connection, 429 or 5xx, with
 * a short backoff. A WRITE is never retried blindly — Elavon has no
 * idempotency header — the gateway looks the object up by its derived
 * `customReference` before it writes again.
 */
final class ElavonClient
{
    use ReadsPayloadDepth;

    private const TIMEOUT_SECONDS = 20;

    private const CONNECT_TIMEOUT_SECONDS = 5;

    public function __construct(
        private readonly HttpFactory $http,
        private readonly TenantContext $tenants,
        private readonly GatewayAccounts $accounts,
    ) {}

    /**
     * @param  list<string>  $filters  `field_op_value`, each its own `filter` parameter
     * @return array{status: int, body: array<string, mixed>|null}
     */
    public function get(string $path, array $filters = [], ?int $limit = null, ?string $pageToken = null): array
    {
        $query = array_map(fn (string $filter): string => 'filter='.rawurlencode($filter), $filters);

        if ($limit !== null) {
            $query[] = 'limit='.$limit;
        }

        if ($pageToken !== null) {
            $query[] = 'pageToken='.rawurlencode($pageToken);
        }

        $url = $this->url($path).($query === [] ? '' : '?'.implode('&', $query));

        try {
            $response = $this->request()
                ->retry(3, 250, fn ($exception): bool => $exception instanceof ConnectionException
                    || ($exception instanceof RequestException
                        && ($exception->response->status() === 429 || $exception->response->serverError())), throw: false)
                ->get($url);
        } catch (ConnectionException) {
            throw GatewayCallFailed::unanswered("what {$path} holds — Elavon could not be reached");
        }

        return $this->answer($response);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: int, body: array<string, mixed>|null}
     *
     * @throws GatewayCallFailed `unanswered` when the request may or may not have arrived
     */
    public function post(string $path, array $payload): array
    {
        try {
            $response = $this->request()->post($this->url($path), $payload);
        } catch (ConnectionException) {
            // Never reached Elavon, or never heard back: the write may have
            // happened. The caller looks it up before it writes again.
            throw GatewayCallFailed::unanswered("what became of the {$path} call");
        }

        return $this->answer($response);
    }

    /**
     * @return array{status: int, body: array<string, mixed>|null}
     */
    public function delete(string $path): array
    {
        try {
            $response = $this->request()->delete($this->url($path));
        } catch (ConnectionException) {
            throw GatewayCallFailed::unanswered("whether {$path} was removed");
        }

        return $this->answer($response);
    }

    /** The bound world: the tenant's, or the test world with none bound. */
    public function world(): Mode
    {
        return $this->tenants->has() ? $this->tenants->mode() : Mode::Test;
    }

    /** The world's API base, for checking that a returned href is Elavon's own. */
    public function baseUrl(): string
    {
        return ElavonCredentials::baseUrl($this->world());
    }

    private function request(): PendingRequest
    {
        $world = $this->world();
        $this->accounts->assertUsable('elavon', $world->isLive());
        $credentials = ElavonCredentials::for($world);

        return $this->http
            ->withBasicAuth($credentials['alias'], $credentials['secret'])
            ->withHeaders([
                'Accept' => 'application/json;charset=UTF-8',
                'Accept-Version' => '1',
            ])
            ->asJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS);
    }

    private function url(string $path): string
    {
        return ElavonCredentials::baseUrl($this->world()).'/'.ltrim($path, '/');
    }

    /**
     * @return array{status: int, body: array<string, mixed>|null}
     */
    private function answer(Response $response): array
    {
        $raw = $response->body();
        $body = null;

        if ($raw !== '') {
            try {
                $decoded = json_decode($raw, true, self::maxPayloadDepth(), JSON_THROW_ON_ERROR);
                /** @var array<string, mixed>|null $body */
                $body = is_array($decoded) ? $decoded : null;
            } catch (JsonException) {
                $body = null;
            }
        }

        return ['status' => $response->status(), 'body' => $body];
    }
}

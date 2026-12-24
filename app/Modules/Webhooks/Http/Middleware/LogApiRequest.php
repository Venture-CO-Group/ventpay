<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Http\Middleware;

use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Trace;
use App\Modules\Webhooks\Domain\ApiLogRedaction;
use App\Modules\Webhooks\Domain\Contracts\ApiRequestLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * One redacted line in the developer log for every `/v1` request that got far
 * enough to have a tenant (UI v2, U12).
 *
 * Runs INSIDE `tenant.scope`, so the tenant and mode are still bound when the
 * line is written. Logging never decides the response: a failure to write the
 * line is reported by class name only — the message of a database error can
 * carry the bound values, which is what the redaction exists to keep out.
 *
 * No address is read from the request. The country column stays empty until a
 * resolver exists that hands over a country and nothing else.
 */
final class LogApiRequest
{
    private const BODY_CEILING = 262144;

    /**
     * Requests whose body is never logged, whatever the redaction would
     * catch: a merchant's KYC prefill (legal name, tax number, address,
     * representative) is passed to the provider and kept nowhere in ventPay
     * (ADR 0012 14. (g)) — the developer log included. A merchant's invoicer
     * agent key (V7a) is write-only, and its settings may name a person; a guest's
     * invoice details (V7b) are a private person's name and address. A
     * cancellation's `reason_text` (M7.5) is a customer's words, kept only in
     * `reasons` for 730 days.
     */
    private const BODY_NOT_LOGGED = ['v1/merchants', 'v1/merchants/{merchant}', 'v1/merchants/{merchant}/invoicer', 'v1/merchants/{merchant}/customers/{customer}/billing',
        // M7.5 (ADR 0009): a customer's own words about why they leave.
        'v1/subscriptions/{subscription}/cancel', 'v1/subscriptions/{subscription}/save-offer/accept'];

    public function __construct(
        private readonly ApiRequestLog $log,
        private readonly CurrentActor $actors,
        private readonly Trace $trace,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $started = hrtime(true);

        $response = $next($request);

        try {
            $actor = $this->actors->actor();

            $this->log->record(
                requestId: $this->trace->id(),
                clientId: $actor->type === 'service_client' ? $actor->id : null,
                method: $request->method(),
                path: ApiLogRedaction::path('/'.$request->path()),
                status: $response->getStatusCode(),
                latencyMs: (int) ((hrtime(true) - $started) / 1_000_000),
                idempotencyKey: ApiLogRedaction::key($request->header('Idempotency-Key')),
                requestBody: $this->requestBody($request),
                responseBody: $this->responseBody($response),
            );
        } catch (Throwable $e) {
            Log::warning('The developer log could not record a request.', ['exception' => $e::class]);
        }

        return $response;
    }

    private function requestBody(Request $request): ?string
    {
        if ($request->isMethodSafe()) {
            return null;
        }

        // The matched route's own URI, not the raw path: `/v1/%6Derchants`
        // reaches the same route and must not slip past.
        $route = $request->route();
        $uri = $route instanceof Route ? $route->uri() : ltrim(rawurldecode($request->path()), '/');

        if (in_array($uri, self::BODY_NOT_LOGGED, true)) {
            return (string) json_encode(['[not logged]' => 'personal data']);
        }

        return $this->redacted($request->getContent());
    }

    private function responseBody(Response $response): ?string
    {
        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            return null;
        }

        $content = $response->getContent();

        return $content === false ? null : $this->redacted($content);
    }

    private function redacted(string $raw): ?string
    {
        if (strlen($raw) > self::BODY_CEILING) {
            return (string) json_encode(['[truncated]' => true]);
        }

        return ApiLogRedaction::body($raw);
    }
}

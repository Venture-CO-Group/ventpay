<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A rate limit that runs where the route puts it.
 *
 * Laravel keeps a middleware priority list, and ThrottleRequests sits near the
 * top of it — ahead of anything a route declares, and ahead of tenant
 * resolution. A limiter keyed on the bound tenant therefore ran before there
 * was one, fell back to the caller's address, and put every authenticated
 * request from every tenant into a single bucket: the per-tenant ceiling did
 * not exist. Subclassing does not escape it either, because the sorter walks
 * class_parents.
 *
 * So this is its own middleware rather than a variant of the framework's. It
 * refuses with 429 through the same problem+json path as every other error,
 * and carries the standard headers.
 */
final class ThrottleByTenant
{
    public function handle(Request $request, Closure $next, string $limiter): Response
    {
        $callback = RateLimiter::limiter($limiter);

        if ($callback === null) {
            // A misspelled limiter name would otherwise mean no limit at all,
            // silently.
            throw new RuntimeException("No rate limiter named '{$limiter}' is defined.");
        }

        $limit = $callback($request);

        if (! $limit instanceof Limit) {
            throw new RuntimeException("The '{$limiter}' rate limiter has to return a single Limit.");
        }

        $key = $limiter.':'.sha1((string) $limit->key);

        if (RateLimiter::tooManyAttempts($key, $limit->maxAttempts)) {
            abort(429, 'Too many requests.', [
                'Retry-After' => (string) RateLimiter::availableIn($key),
                'X-RateLimit-Limit' => (string) $limit->maxAttempts,
                'X-RateLimit-Remaining' => '0',
            ]);
        }

        RateLimiter::hit($key, $limit->decaySeconds);

        $response = $next($request);

        // headers->set, not withHeaders(): an idempotent replay comes back as
        // a plain Symfony response, which has no such method — and a 500 on
        // the replay path is the worst place to learn that.
        $response->headers->set('X-RateLimit-Limit', (string) $limit->maxAttempts);
        $response->headers->set(
            'X-RateLimit-Remaining',
            (string) RateLimiter::remaining($key, $limit->maxAttempts)
        );

        return $response;
    }
}

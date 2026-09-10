<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Middleware;

use App\Modules\Platform\Domain\Contracts\Trace;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Starts a trace for every request, and hands it back to the caller.
 *
 * Per request, not per process: under php-fpm a process serves one request, but
 * a worker runtime (Octane, FrankenPHP) serves many, and a trace id that
 * survived would file two unrelated failures under one identifier.
 */
final class StartTrace
{
    public function __construct(private readonly Trace $trace) {}

    public function handle(Request $request, Closure $next): Response
    {
        $traceId = $this->trace->start();

        $response = $next($request);

        $response->headers->set('X-Trace-Id', $traceId);

        return $response;
    }
}

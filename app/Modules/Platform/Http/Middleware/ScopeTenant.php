<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Middleware;

use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantResolver;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binds the caller's tenant for the length of one request.
 *
 * Who the caller is belongs to Identity; which tenant a request runs as
 * belongs here. The two meet at the TenantResolver contract.
 *
 * A route that names a tenant and does not match the caller's answers 404, not
 * 403: a different tenant's resource does not exist as far as this caller is
 * concerned, and 403 would confirm that it does.
 */
final class ScopeTenant
{
    public function __construct(
        private readonly TenantContext $tenants,
        private readonly TenantResolver $resolver,
        private readonly CurrentActor $actors,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = $this->resolver->resolve();

        if ($tenantId === null) {
            abort(401, 'No tenant could be resolved for this request.');
        }

        // SubstituteBindings runs before route middleware, so this parameter
        // may already be a model. Comparing only strings made the guard a
        // no-op on the most ordinary Laravel route there is.
        $requested = $request->route('tenant');

        if ($requested instanceof Model) {
            $requested = $requested->getKey();
        }

        if ($requested !== null && (string) $requested !== $tenantId) {
            abort(404);
        }

        $this->tenants->bind($tenantId);

        try {
            return $next($request);
        } finally {
            $this->tenants->forget();
            // The resolver bound the caller; this is where the request ends,
            // so this is where it stops being bound.
            $this->actors->forget();
        }
    }
}

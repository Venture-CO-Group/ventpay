<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binds the session's tenant for an admin WRITE, for the rest of the request.
 *
 * The reads bind inside the controller (AdminScope::forTenant). A write needs
 * the tenant earlier: the idempotency middleware records its key per tenant
 * and refuses without one — a key recorded globally would leak one tenant's
 * key space into another's. The session tenant is re-checked against the
 * selectable list, as every read does; no tenant, no write.
 */
final class BindSessionTenant
{
    public function __construct(
        private readonly AdminScope $scope,
        private readonly TenantContext $tenants,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = $this->scope->sessionTenant();

        abort_if($tenantId === null, 404);

        /** @var Response $response */
        $response = $this->tenants->runFor($tenantId, fn () => $next($request));

        return $response;
    }
}

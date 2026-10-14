<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\LiveModeUnavailable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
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

        $mode = $this->scope->sessionMode();

        // Live with payments off: the admin may look at the live world (it is
        // empty), never change it — the same rule as /v1 (ADR 0004 §10).
        if ($mode->isLive() && Config::get('ventpay.live.payments') !== true && ! $request->isMethodSafe()) {
            throw LiveModeUnavailable::make();
        }

        /** @var Response $response */
        $response = $this->tenants->runFor($tenantId, fn () => $next($request), $mode);

        return $response;
    }
}

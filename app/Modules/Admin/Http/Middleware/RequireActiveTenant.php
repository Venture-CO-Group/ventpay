<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Tenancy\TenantOffboarded;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The ONE guard every admin write that moves money or changes billing state
 * sits behind (HUMAN-QUEUE #80 a) — not a copy of this check in five
 * controllers.
 *
 * AFTER `BindSessionTenant`, never before: it reads `Tenants::isOffboarded()`,
 * which answers for the tenant bound to the request — the session's tenant,
 * re-checked here exactly as `AdminScope::sessionTenant()` re-checks it on
 * every read, because an administrator's session can outlive the tenant's
 * standing.
 *
 * THE REFUSAL IS A DOMAIN EXCEPTION, not a redirect with a form error. Every
 * other write on these screens answers a refusal in its own error bag — a
 * credit note declined, a schedule too soon — because the FORM itself asked
 * a question with more than one legal answer. This is not that: an offboarded
 * tenant is never a legal target for ANY of these writes, for any role, with
 * any body. `TenantOffboarded` renders as RFC 7807 unconditionally
 * (`ProblemRenderer` answers it before the usual content-negotiation gate —
 * the admin screen's own requests carry a browser's ordinary `Accept` header
 * and would otherwise read as "not asking for JSON", leaving a write that
 * moved no money behind Laravel's blank default error page).
 *
 * READ-ONLY SCREENS DO NOT CARRY THIS MIDDLEWARE. Watching a departed
 * tenant's history is not a write, and the task never asked for it to stop.
 */
final class RequireActiveTenant
{
    public function __construct(private readonly Tenants $tenants) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->tenants->isOffboarded()) {
            throw new TenantOffboarded('This tenant has been offboarded; no money-moving admin write is allowed.');
        }

        return $next($request);
    }
}

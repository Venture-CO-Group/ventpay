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
 * TWO ANSWERS, for two callers of the same route (HUMAN-QUEUE #80 review, PR
 * #100):
 *
 *  - an `X-Inertia` request — the admin SPA's own, and the primary path,
 *    since `DunningProcess` and `Connectors` already disable these forms
 *    once their own `tenantOffboarded` prop says so — gets the shape every
 *    other refusal on these screens already answers in: a redirect back with
 *    an error. A raw `application/problem+json` body carries no `X-Inertia`
 *    header, and Inertia's client treats an answer like that as a BROKEN
 *    response (its own "invalid response" dialog), not a refusal it can
 *    show — WHAT happened with no WHY a person reading the screen could act
 *    on. The error rides the DEFAULT bag; Inertia's own
 *    `resolveValidationErrors()` re-keys a default-bag error into whichever
 *    bag the client's `errorBag` option named (its `X-Inertia-Error-Bag`
 *    header), so this one guard lands correctly in every form's own bag
 *    without knowing any of their names.
 *  - anything else — a plain API-style caller, which never sends
 *    `X-Inertia` — gets `TenantOffboarded` thrown, and `ProblemRenderer`
 *    answers it as RFC 7807 unconditionally, before the usual content-
 *    negotiation gate (the admin screen's own requests, lacking an explicit
 *    `Accept: application/json`, would otherwise read as "not asking for
 *    JSON" there too).
 *
 * READ-ONLY SCREENS DO NOT CARRY THIS MIDDLEWARE. Watching a departed
 * tenant's history is not a write, and the task never asked for it to stop.
 */
final class RequireActiveTenant
{
    public function __construct(private readonly Tenants $tenants) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->tenants->isOffboarded()) {
            return $next($request);
        }

        if ($request->header('X-Inertia') === 'true') {
            // `/admin` as the fallback, not the bare `back()` this would
            // otherwise be: with no `Referer` and nothing in the session,
            // `UrlGenerator::previous()` falls back to `/` — the marketing
            // site, not this one — and a real client always sends a
            // `Referer`, but the fallback itself still has to land
            // somewhere safe.
            return redirect()->back(fallback: '/admin')->withErrors([
                'tenant_offboarded' => __('problems.tenant_offboarded.detail'),
            ]);
        }

        throw new TenantOffboarded('This tenant has been offboarded; no money-moving admin write is allowed.');
    }
}

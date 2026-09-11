<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Domain\ServiceIdentity;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What this caller is allowed to do, checked.
 *
 * A service client's token carries scopes and a person's session carries
 * roles, and until this existed neither was ever consulted: every token that
 * named a tenant could do anything in it, and the scopes on the client row
 * were decoration. A consumer application holding `usage.write` could publish
 * a plan version.
 *
 * The answer for a caller who is authenticated but not allowed is 403, not
 * 404: they already know the tenant exists — they are inside it — so hiding
 * the endpoint buys nothing and costs them the explanation.
 */
final class RequireScope
{
    public function __construct(private readonly CurrentActor $actors) {}

    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $identity = $request->attributes->get(TenantResolver::IDENTITY_ATTRIBUTE);

        if ($identity instanceof ServiceIdentity) {
            if (! $identity->allows($scope)) {
                abort(403);
            }

            // Every write this request makes is signed with the client that
            // made it. An audit row that says "system" for an admin action is
            // a timestamp, not an audit — and it cannot be corrected later,
            // because the table is append-only.
            $this->actors->bind(AuditActor::serviceClient($identity->clientId));

            try {
                return $next($request);
            } finally {
                $this->actors->forget();
            }
        }

        // No service identity means a person's session — and ventSSO is not
        // wired up yet, so no roles are recorded at sign-in and nothing can
        // satisfy a scope. Refusing is the honest answer; a role table
        // consulted here would be code that never runs, and an assertion
        // about it would be vacuously true. It arrives with the ventSSO
        // integration (TODO ventSSO), together with its own tests.
        abort(403);
    }
}

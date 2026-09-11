<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Domain\ServiceIdentity;
use App\Modules\Identity\Infrastructure\Tenancy\RequestTenantResolver;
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
    /**
     * Which ventPay role satisfies which scope. Ordered from most to least
     * authority; a role grants everything listed under it.
     *
     * @var array<string, list<string>>
     */
    private const ROLE_SCOPES = [
        'owner' => ['catalog.read', 'catalog.write', 'billing.read', 'billing.write', 'subscriptions.read', 'subscriptions.write'],
        'admin' => ['catalog.read', 'catalog.write', 'billing.read', 'billing.write', 'subscriptions.read', 'subscriptions.write'],
        'finance' => ['catalog.read', 'billing.read', 'billing.write', 'subscriptions.read'],
        'support' => ['catalog.read', 'billing.read', 'subscriptions.read'],
        'readonly' => ['catalog.read', 'billing.read', 'subscriptions.read'],
    ];

    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $identity = $request->attributes->get(RequestTenantResolver::IDENTITY_ATTRIBUTE);

        if ($identity instanceof ServiceIdentity) {
            if (! $identity->allows($scope)) {
                abort(403);
            }

            return $next($request);
        }

        if (! $this->sessionRoleAllows($request, $scope)) {
            abort(403);
        }

        return $next($request);
    }

    /**
     * A person's roles come from ventSSO and were recorded at sign-in.
     */
    private function sessionRoleAllows(Request $request, string $scope): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        $roles = $request->session()->get(RequestTenantResolver::SESSION_KEY.'.roles', []);

        if (! is_array($roles)) {
            return false;
        }

        foreach ($roles as $role) {
            if (is_string($role) && in_array($scope, self::ROLE_SCOPES[$role] ?? [], true)) {
                return true;
            }
        }

        return false;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Domain\AdminSessionUnavailable;
use App\Modules\Identity\Domain\SsoIdentity;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who is looking at the admin interface — and the refusal when nobody can be.
 *
 * VENTPAY DOES NOT AUTHENTICATE. The seventh rule of the platform names
 * ventSSO as the owner of identity, login and tokens, and `GuestGuard` says
 * the same in code: a guard defined so that nothing can ever produce a user,
 * precisely so no local password path gets reintroduced by accident. That
 * guard is still there, and this middleware does not go around it.
 *
 * WHAT IS MISSING IS NOT VENTPAY'S TO BUILD. The admin interface needs a
 * browser session, which needs the OIDC authorisation-code flow against
 * ventSSO, which needs a registered client — an id, a secret and a redirect
 * URI that only the owner can create. Until that exists this middleware
 * REFUSES, in the same shape every other unconfigured integration in this
 * system refuses: loudly, naming what is missing, and without inventing a
 * stand-in.
 *
 * A DEVELOPMENT STAND-IN WOULD BE THE WORST OF THE OPTIONS. An admin
 * interface that lets somebody in because the environment is not production
 * is one environment variable away from letting them in when it is — and the
 * thing it guards is every customer's billing data. So the absence of an
 * identity provider is an outage of the admin interface, not a reason to
 * have no identity.
 *
 * The session is populated by the OIDC callback when it exists; this reads
 * it and nothing else. Tests bind an identity directly, which is not a way in
 * — there is no route that does it.
 */
final class RequireAdminSession
{
    public const SESSION_KEY = 'ventpay.admin.identity';

    public function handle(Request $request, Closure $next): Response
    {
        if (! is_string(Config::get('ventpay.family.ventsso_issuer'))) {
            // Not "log in": there is nowhere to log in to. Saying that
            // plainly is what stops somebody spending an afternoon looking
            // for a login form that was never written.
            throw AdminSessionUnavailable::becauseVentSsoIsNotConfigured();
        }

        $identity = $request->session()->get(self::SESSION_KEY);

        if (! $identity instanceof SsoIdentity) {
            throw AdminSessionUnavailable::becauseNobodyIsSignedIn();
        }

        $request->attributes->set('admin_identity', $identity);

        return $next($request);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Domain\AdminRole;
use App\Modules\Admin\Domain\AdminSessionKey;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who is looking at the admin interface, what they may see — and the refusal.
 *
 * VENTPAY DOES NOT AUTHENTICATE. The seventh rule of the platform names
 * ventSSO as the owner of identity, login and tokens, and `GuestGuard` says
 * the same in code: a guard defined so that nothing can ever produce a user,
 * precisely so no local password path gets reintroduced by accident. This
 * middleware does not go around it — it reads what the OIDC callback will put
 * in the session, and refuses when there is nothing there.
 *
 * THE IDENTITY IS WRITTEN BY ONE CONTROLLER. `SignInController` runs the
 * OIDC authorisation-code flow against ventSSO and stores the identity only
 * after the tokens pass every check. Without an issuer this refuses in the
 * shape every other unconfigured integration refuses: naming what is missing,
 * without inventing a stand-in. An admin interface that lets somebody in
 * because the environment is not production is one variable away from doing
 * it when it is, and what it guards is every customer's billing data.
 *
 * AND AUTHENTICATION IS NOT AUTHORISATION. The first version of this asked
 * one question — is there an identity — which would have given any ventSSO
 * subject, with any role or none, the whole revenue picture and the state of
 * the live switches. The second reviewer put it against the API, where the
 * same figures sit behind `scope:reporting.read`. So the role is a parameter
 * of the route: `admin.session:readonly` to look, `admin.session:owner` for
 * the screens that exchange secrets.
 *
 * IT RETURNS A RESPONSE RATHER THAN THROWING. An exception here reports as a
 * server error — every unauthenticated crawler writing an ERROR line, and an
 * outage indistinguishable from a fault in the monitoring — and in debug mode
 * renders a stack trace. A refusal is an answer, not a failure.
 */
final class RequireAdminSession
{
    public const SESSION_KEY = AdminSessionKey::IDENTITY;

    /** When the identity was written (unix time): the session's absolute end counts from here. */
    public const SIGNED_IN_AT = 'ventpay.admin.signed_in_at';

    public function __construct(private readonly CurrentActor $actors) {}

    public function handle(Request $request, Closure $next, string $role = 'readonly'): Response
    {
        $issuer = Config::get('ventpay.family.ventsso_issuer');

        // `filled`, not `is_string`. `VENTSSO_ISSUER=` left in an env file —
        // the likeliest shape of a half-finished deployment — reaches config
        // as an empty STRING, and the first version read that as configured:
        // it would have said "not signed in" on a deployment where nobody can
        // ever sign in, sending somebody to look for a login form with
        // nothing behind it. The two messages exist precisely to prevent that.
        if (! is_string($issuer) || trim($issuer) === '') {
            return $this->refuse($request, 'noSso', 503);
        }

        $identity = $request->session()->get(self::SESSION_KEY);

        if (! $identity instanceof SsoIdentity) {
            return $this->refuse($request, 'signedOut', 401);
        }

        // An absolute end, not only the sliding idle timeout: the roles were
        // read at sign-in. A session without a sign-in time (one written
        // before this check existed) is as old as it can be.
        if (self::freshIdentity($request) === null) {
            $request->session()->invalidate();

            return $this->refuse($request, 'signedOut', 401);
        }

        if (! AdminRole::named($role)->satisfiedBy($identity)) {
            // 403 and not 404: the person is known, and hiding the screen's
            // existence from somebody who is signed in buys nothing while
            // costing them the ability to ask for the right role.
            return $this->refuse($request, 'forbidden', 403);
        }

        $request->attributes->set('admin_identity', $identity);

        // The person, with their roles, for every write behind a contract
        // that checks them (HUMAN-QUEUE #58). Unbound, the request would run
        // as the system — which an admin screen must never be.
        $this->actors->bind(AuditActor::member($identity->subject), $identity->roles);

        try {
            return $next($request);
        } finally {
            $this->actors->forget();
        }
    }

    /**
     * The session's identity while it is still within its absolute lifetime,
     * or null. ONE reading of "signed in", for this middleware and for the
     * props every page shares — an identity past its end must not reach a
     * screen through a page that skips this middleware (second review,
     * PR #119).
     */
    public static function freshIdentity(Request $request): ?SsoIdentity
    {
        if (! $request->hasSession()) {
            return null;
        }

        $identity = $request->session()->get(self::SESSION_KEY);
        $signedInAt = $request->session()->get(self::SIGNED_IN_AT);
        $maxSeconds = (int) Config::get('ventpay.identity.oidc.max_session_hours', 10) * 3600;

        if (! $identity instanceof SsoIdentity || ! is_int($signedInAt) || now()->getTimestamp() - $signedInAt > $maxSeconds) {
            return null;
        }

        return $identity;
    }

    /**
     * The refusal, as a screen rather than as a crash.
     *
     * @param  'noSso'|'signedOut'|'forbidden'  $reason  the i18n key the page renders
     */
    private function refuse(Request $request, string $reason, int $status): Response
    {
        // The request in hand, not the one in the container. The same object
        // under ordinary HTTP, and not guaranteed to be under Octane or
        // anything else that clones a request — and there was never a reason
        // to look it up when it is a parameter.
        // A signed-out browser gets the way in; the others have nothing to sign into.
        $props = ['reason' => $reason];

        if ($reason === 'signedOut') {
            $props['signInUrl'] = '/auth/login?'.http_build_query(['to' => $request->getRequestUri()]);

            if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
                // Straight there, not a page with a button on it: opening
                // the admin signed out means wanting to sign in. Only for a
                // read — a write's body would be lost in a redirect, so it
                // keeps the 401 below. An Inertia visit is an XHR, and a 302
                // there would be followed to ventSSO and fail on CORS: it
                // gets Inertia's own full-page location instead.
                return Inertia::location($props['signInUrl']);
            }
        }

        return Inertia::render('Unavailable', $props)
            ->toResponse($request)
            ->setStatusCode($status);
    }
}

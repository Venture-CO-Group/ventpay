<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\Contracts\OidcSignIn;
use App\Modules\Identity\Domain\InvalidSsoToken;
use App\Modules\Identity\Domain\SsoUnavailable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin's browser sign-in through ventSSO — the callback the session
 * middleware has been waiting for (HUMAN-QUEUE #68).
 *
 * THIS IS THE ONE PLACE THAT WRITES THE ADMIN IDENTITY, and only after
 * ventSSO's tokens passed every check in `VentSsoOidc`: signature against the
 * issuer's JWK set, issuer, audience, expiry, nonce. `state` binds the
 * callback to the browser that started it (login CSRF); the session id is
 * regenerated on success (fixation). Authorisation stays where it was: the
 * role on each route, from `resource_access.<client>.roles`.
 *
 * Nothing here holds a password, a refresh token or an access token. The ID
 * token is kept only as the `id_token_hint` for logout.
 */
final class SignInController
{
    private const PENDING = 'ventpay.admin.oidc_pending';

    private const ID_TOKEN = 'ventpay.admin.id_token';

    public function __construct(private readonly OidcSignIn $sso) {}

    public function login(Request $request): Response
    {
        try {
            $authorization = $this->sso->begin($this->callbackUrl());
            $url = $this->sso->authorizationUrl($authorization);
        } catch (SsoUnavailable $e) {
            return $this->refuse($request, $e);
        }

        $request->session()->put(self::PENDING, [
            'state' => $authorization->state,
            'nonce' => $authorization->nonce,
            'verifier' => $authorization->codeVerifier,
            'to' => $this->safePath($request->query('to')),
        ]);

        return redirect()->away($url);
    }

    public function callback(Request $request): Response
    {
        // A step-up comes back to the same registered redirect URI. Its state
        // was put in the session by `StepUpController::start`; the code goes
        // on to the step-up's own route, under the tenant binding — it never
        // signs anybody in.
        $stepUp = $request->session()->get(StepUpController::PENDING);
        $state = $request->query('state');

        if (is_array($stepUp) && is_string($stepUp['state'] ?? null) && is_string($state) && hash_equals($stepUp['state'], $state)) {
            return redirect('/admin/step-up/complete?'.http_build_query($request->only(['code', 'state', 'error']), '', '&', PHP_QUERY_RFC3986));
        }

        /** @var array{state: string, nonce: string, verifier: string, to: string}|null $pending */
        $pending = $request->session()->pull(self::PENDING);
        $state = $request->query('state');
        $code = $request->query('code');

        // Pulled, not read: a callback works once. A second one with the
        // same state finds nothing pending.
        if (! is_array($pending) || ! is_string($state) || ! hash_equals($pending['state'], $state)) {
            return $this->render($request, 'signInFailed', 400);
        }

        if (! is_string($code) || $code === '') {
            // The person declined at ventSSO, or ventSSO refused (error=…).
            return $this->render($request, 'signInFailed', 400);
        }

        try {
            $signedIn = $this->sso->complete($code, $pending['verifier'], $pending['nonce'], $this->callbackUrl());
        } catch (InvalidSsoToken|SsoUnavailable $e) {
            return $this->refuse($request, $e);
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put(RequireAdminSession::SESSION_KEY, $signedIn->identity);
        $request->session()->put(self::ID_TOKEN, $signedIn->idToken);
        $request->session()->put(RequireAdminSession::SIGNED_IN_AT, now()->getTimestamp());

        return redirect($pending['to']);
    }

    public function logout(Request $request): RedirectResponse
    {
        $idToken = $request->session()->get(self::ID_TOKEN);

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $home = url((string) Config::get('ventpay.identity.oidc.post_logout_path', '/'));

        // Without ventSSO's own sign-out its session lives on, and `/` now
        // leads straight back through /admin to the sign-in — which would
        // sign the person in again at once. Those two paths stop on a page.
        $stop = url('/auth/signed-out');

        if (! is_string($idToken)) {
            return redirect($stop);
        }

        try {
            // ventSSO ends its own session too: single sign-out.
            return redirect()->away($this->sso->logoutUrl($idToken, $home));
        } catch (SsoUnavailable) {
            return redirect($stop);
        }
    }

    /**
     * Where a sign-out that could not end ventSSO's session lands: a page,
     * not a redirect, with the way back in.
     */
    public function signedOut(Request $request): Response
    {
        return $this->render($request, 'loggedOut', 200);
    }

    private function callbackUrl(): string
    {
        return url((string) Config::get('ventpay.identity.oidc.redirect_path', '/auth/callback'));
    }

    /**
     * Only a path on this site — not `https://…`, not `//host`, not `/\host`.
     */
    private function safePath(mixed $to): string
    {
        return is_string($to) && preg_match('#^/(?![/\\\\])#', $to) === 1 ? $to : '/admin';
    }

    private function refuse(Request $request, InvalidSsoToken|SsoUnavailable $e): Response
    {
        // The reason names the failed check, never a token, code or secret.
        Log::warning('ventSSO sign-in refused', ['reason' => $e->getMessage()]);

        return $e instanceof SsoUnavailable && $e->notConfigured
            ? $this->render($request, 'noSso', 503)
            : $this->render($request, 'signInFailed', $e instanceof SsoUnavailable ? 502 : 401);
    }

    /**
     * @param  'noSso'|'signInFailed'|'loggedOut'  $reason
     */
    private function render(Request $request, string $reason, int $status): Response
    {
        return Inertia::render('Unavailable', ['reason' => $reason, 'signInUrl' => '/auth/login'])
            ->toResponse($request)
            ->setStatusCode($status);
    }
}

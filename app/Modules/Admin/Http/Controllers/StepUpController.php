<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\Contracts\OidcSignIn;
use App\Modules\Identity\Domain\Contracts\StepUpCompletion;
use App\Modules\Identity\Domain\InvalidSsoToken;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Identity\Domain\SsoUnavailable;
use App\Modules\Identity\Domain\StepUpRejected;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The browser half of the step-up (ADR 0005, HUMAN-QUEUE #125; ventSSO
 * v1.6.1, owner decision D8 of 2026-10-28).
 *
 * `start` sends the person — the one whose session opened the challenge, in
 * the session's tenant and world — to ventSSO with `prompt=login`,
 * `max_age=0` and `acr_values`. ventSSO comes back to the ONE registered
 * redirect URI (`/auth/callback`); `SignInController` recognises the step-up
 * state and hands over to `complete`, under this tenant's binding again.
 * `complete` exchanges the code, verifies the ID token exactly like a sign-in
 * (signature, issuer, audience, expiry, nonce) and writes the evidence onto
 * the challenge — only if it holds up (`StepUpPolicy`).
 *
 * The admin session is never touched: a step-up proves a factor, it does not
 * sign anybody in. The screen that asked runs in the opener window and sends
 * the same request again; this page only says how it went.
 */
final class StepUpController
{
    public const PENDING = 'ventpay.admin.step_up_pending';

    public function __construct(
        private readonly OidcSignIn $sso,
        private readonly StepUpCompletion $challenges,
        private readonly AuditLog $audit,
    ) {}

    public function start(Request $request, string $challenge): Response
    {
        $identity = $this->identity($request);

        // Another person's, a spent one, an expired one, another tenant's:
        // all the same answer.
        if (! $this->challenges->isOpenFor($challenge, $identity->subject)) {
            return $this->render($request, 'expired', 404);
        }

        try {
            $authorization = $this->sso->beginStepUp($this->callbackUrl(), $identity->email);
            $url = $this->sso->authorizationUrl($authorization);
        } catch (SsoUnavailable $e) {
            Log::warning('ventSSO step-up could not start', ['reason' => $e->getMessage()]);

            return $this->render($request, 'unavailable', 503);
        }

        $request->session()->put(self::PENDING, [
            'state' => $authorization->state,
            'nonce' => $authorization->nonce,
            'verifier' => $authorization->codeVerifier,
            'challenge' => $challenge,
        ]);

        return redirect()->away($url);
    }

    public function complete(Request $request): Response
    {
        $identity = $this->identity($request);

        /** @var array{state: string, nonce: string, verifier: string, challenge: string}|null $pending */
        $pending = $request->session()->pull(self::PENDING);
        $state = $request->query('state');
        $code = $request->query('code');

        // Pulled, not read: one answer per start.
        if (! is_array($pending) || ! is_string($state) || ! hash_equals($pending['state'], $state)) {
            return $this->render($request, 'failed', 400);
        }

        if (! is_string($code) || $code === '') {
            // ventSSO refused: no second factor the app allows
            // (`interaction_required`), impersonation (`access_denied`), or
            // the person gave up. The OAuth code only, never the text.
            $error = $request->query('error');
            $cause = $error === 'interaction_required' ? 'no_second_factor' : 'declined';
            $this->record($identity, $pending['challenge'], 'step_up.rejected', ['cause' => $cause]);

            return $this->render($request, $cause, 403);
        }

        try {
            $evidence = $this->sso->completeStepUp($code, $pending['verifier'], $pending['nonce'], $this->callbackUrl());
            $this->challenges->satisfy($pending['challenge'], $identity->subject, $evidence);
        } catch (StepUpRejected $e) {
            $this->record($identity, $pending['challenge'], 'step_up.rejected', ['cause' => $e->cause]);

            return $this->render($request, 'failed', 403);
        } catch (InvalidSsoToken|SsoUnavailable $e) {
            Log::warning('ventSSO step-up refused', ['reason' => $e->getMessage()]);
            $this->record($identity, $pending['challenge'], 'step_up.rejected', ['cause' => $e instanceof InvalidSsoToken ? 'invalid_token' : 'sso_unavailable']);

            return $this->render($request, 'failed', $e instanceof SsoUnavailable ? 502 : 401);
        }

        $this->record($identity, $pending['challenge'], 'step_up.completed', ['amr' => $evidence->amr, 'acr' => $evidence->acr]);

        return $this->render($request, 'satisfied', 200);
    }

    private function identity(Request $request): SsoIdentity
    {
        $identity = $request->session()->get(RequireAdminSession::SESSION_KEY);

        abort_unless($identity instanceof SsoIdentity, 403);

        return $identity;
    }

    /**
     * The one redirect URI registered at ventSSO — the sign-in's.
     */
    private function callbackUrl(): string
    {
        return url((string) Config::get('ventpay.identity.oidc.redirect_path', '/auth/callback'));
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function record(SsoIdentity $identity, string $challenge, string $action, array $changes): void
    {
        $this->audit->record($action, 'step_up_challenge', $challenge, AuditActor::member($identity->subject), $changes);
    }

    /**
     * @param  'satisfied'|'failed'|'declined'|'no_second_factor'|'expired'|'unavailable'  $outcome
     */
    private function render(Request $request, string $outcome, int $status): Response
    {
        return Inertia::render('StepUpDone', ['outcome' => $outcome])
            ->toResponse($request)
            ->setStatusCode($status);
    }
}

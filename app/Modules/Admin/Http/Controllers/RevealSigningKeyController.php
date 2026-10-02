<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Admin\Http\Requests\IntegrationSetupVersionRequest;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Domain\SetupNotFound;
use App\Modules\Platform\Domain\Contracts\Tenants;
use Illuminate\Http\JsonResponse;

/**
 * ADR 0003 §2 step 6, "Titkok": the ONE reveal.
 *
 * A DIRECT JSON response, never a redirect-and-flash — a flashed session
 * value is a second place the key would sit after the response that carried
 * it, and `Cache-Control: no-store` so nothing downstream keeps a copy
 * either. The idempotency middleware runs in its `no-store` mode on this
 * route (`RequireIdempotencyKey`): a replayed key reaches this handler
 * again rather than receiving a stored copy of the first answer, and the
 * domain itself is what then refuses a second live reveal
 * (`AlreadyRevealed`, 409) — nothing here or in the store remembers the key
 * that answered the first call.
 *
 * `state` and `signingKeyRevealedAt` ride alongside the key (screens packet
 * 3, PR #99 review): the one write this page's own component state can make
 * WITHOUT asking the server again. The alternative — `router.reload()`
 * straight after this answers — sends a SECOND request between "the key is
 * on screen" and "the screen reflects that it was read", and the one moment
 * that second request can go wrong (a stale asset version forcing a full
 * reload, an expired session) is also the only moment that would have cost
 * the key: a Vue page torn down for a hard navigation takes every local ref
 * with it, secret included, before anyone had the chance to copy it.
 * Carrying the two facts here instead means the screen never has to ask
 * again at all for this transition.
 */
final class RevealSigningKeyController
{
    public function __invoke(string $setup, IntegrationSetupVersionRequest $request, IntegrationSetups $setups, Tenants $tenants): JsonResponse
    {
        $identity = $request->session()->get(RequireAdminSession::SESSION_KEY);

        abort_unless($identity instanceof SsoIdentity, 403);

        // BEFORE the reveal (security re-review, 2026-10-02): once
        // `revealKey()` returns, the domain has already done its one
        // irreversible thing — flipped `signing_key_revealed_at` and handed
        // back a key nothing will compute again the same way twice. Reading
        // the timezone AFTER that call means a failure in THIS line alone
        // (an unbound tenant context, anything) would 500 the response and
        // lose the key in transit, having already spent the only reveal.
        $tz = $tenants->timezone();

        try {
            $revealed = $setups->revealKey($setup, $request->expectedVersion(), $identity->name ?? $identity->subject);
        } catch (SetupNotFound) {
            abort(404);
        }

        return response()->json([
            'key' => $revealed->key,
            'keyVersion' => $revealed->setup->signingKeyVersion,
            'version' => $revealed->setup->version,
            'state' => $revealed->setup->state->value,
            'signingKeyRevealedAt' => $revealed->setup->signingKeyRevealedAt?->copy()->setTimezone($tz)->toIso8601String(),
        ])->withHeaders(['Cache-Control' => 'no-store']);
    }
}

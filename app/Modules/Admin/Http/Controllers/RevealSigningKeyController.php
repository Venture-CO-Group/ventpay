<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Admin\Http\Requests\IntegrationSetupVersionRequest;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Domain\SetupNotFound;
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
 */
final class RevealSigningKeyController
{
    public function __invoke(string $setup, IntegrationSetupVersionRequest $request, IntegrationSetups $setups): JsonResponse
    {
        $identity = $request->session()->get(RequireAdminSession::SESSION_KEY);

        abort_unless($identity instanceof SsoIdentity, 403);

        try {
            $revealed = $setups->revealKey($setup, $request->expectedVersion(), $identity->name ?? $identity->subject);
        } catch (SetupNotFound) {
            abort(404);
        }

        return response()->json([
            'key' => $revealed->key,
            'keyVersion' => $revealed->setup->signingKeyVersion,
            'version' => $revealed->setup->version,
        ])->withHeaders(['Cache-Control' => 'no-store']);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Domain\IntegrationSetup;
use App\Modules\Integrations\Domain\SetupNotFound;
use Illuminate\Support\Facades\Config;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One setup's own screen (ADR 0003 §2) — every field it needs to render
 * whichever step comes next.
 *
 * 404 for everything that is not this tenant's setup — another tenant's or
 * one that never existed — the same reading `CustomerController` already
 * gives (specifikáció 21.3). The signing key itself is never among these
 * props; `signingKeyVersion` and `signingKeyRevealedAt` say only that it was
 * read, and when.
 */
final class IntegrationSetupController
{
    public function __invoke(string $setup, AdminScope $scope, IntegrationSetups $setups): Response
    {
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        try {
            $row = $scope->forTenant($tenantId, fn (): IntegrationSetup => $setups->find($setup));
        } catch (SetupNotFound) {
            abort(404);
        }

        return Inertia::render('IntegrationSetup', [
            'tenant' => $tenantId,
            'setup' => [
                'id' => $row->id,
                'state' => $row->state->value,
                'version' => $row->version,
                'appName' => $row->appName,
                'customerRefPrefix' => $row->customerRefPrefix,
                'scopes' => $row->scopes,
                'planAllowList' => $row->planAllowList,
                'serviceClientId' => $row->serviceClientId,
                'webhookEndpointId' => $row->webhookEndpointId,
                'eventNames' => $row->eventNames,
                'signingKeyVersion' => $row->signingKeyVersion,
                'signingKeyRevealedAt' => $row->signingKeyRevealedAt?->toIso8601String(),
                'probeOutcome' => $row->probeOutcome,
                'completedAt' => $row->completedAt?->toIso8601String(),
                'abandonedAt' => $row->abandonedAt?->toIso8601String(),
                'createdAt' => $row->createdAt->toIso8601String(),
                'devTokenSample' => $this->devTokenSample($row, $tenantId),
            ],
        ]);
    }

    /**
     * ADR 0003 §2 step 4: "a computed, nowhere-stored dev-token sample" —
     * missing from this screen's props until now, added here rather than in
     * the `Integrations` module itself because it is PURE DISPLAY, built
     * from the same public config and encoding
     * `DevServiceTokenVerifier::decode()` already reads and expects, never
     * from a module's Application or Infrastructure layer (CLAUDE.md §3):
     * `'dev.' . base64(json({aud, azp, tenant_id, scope}))`.
     *
     * Shown exactly where the ADR's own words put it: "local/testing
     * environment", `VENTPAY_DEV_TOKENS=true`, and only once a service
     * client exists to name as `azp` — NOT the further condition
     * `DevServiceTokenVerifier::refuseOutsideDevelopment()` itself adds (no
     * configured ventSSO issuer). That second condition cannot be this
     * screen's own gate: `RequireAdminSession` refuses every wizard route
     * with no issuer configured at all (503, "noSso"), so a gate copying it
     * here would make the sample impossible to reach through the one route
     * that renders it. The two conditions answer different questions — "can
     * a person reach this screen" vs "would `/v1` actually accept this
     * token right now" — and the second is exactly why `devTokenNote`
     * (the screen's own copy) says the sample starts working only after an
     * owner attests the client, never a promise that it authenticates here
     * and now.
     */
    private function devTokenSample(IntegrationSetup $row, string $tenantId): ?string
    {
        if ($row->serviceClientId === null) {
            return null;
        }

        $eligible = app()->environment(['local', 'testing'])
            && Config::get('ventpay.identity.dev_tokens') === true;

        if (! $eligible) {
            return null;
        }

        $claims = [
            'aud' => (string) Config::get('ventpay.identity.audience'),
            'azp' => $row->serviceClientId,
            'tenant_id' => $tenantId,
            'scope' => implode(' ', $row->scopes),
        ];

        return 'dev.'.base64_encode((string) json_encode($claims));
    }
}

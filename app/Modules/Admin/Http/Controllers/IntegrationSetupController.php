<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Identity\Domain\ServiceScope;
use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Domain\SetupNotFound;
use App\Modules\Platform\Domain\Contracts\Tenants;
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
    public function __invoke(string $setup, AdminScope $scope, IntegrationSetups $setups, Tenants $tenants): Response
    {
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        try {
            [$row, $tz, $tenantOffboarded] = $scope->forTenant(
                $tenantId,
                fn (): array => [$setups->find($setup), $tenants->timezone(), $tenants->isOffboarded()],
            );
        } catch (SetupNotFound) {
            abort(404);
        }

        return Inertia::render('IntegrationSetup', [
            'tenant' => $tenantId,
            // HUMAN-QUEUE #80 review (PR #100), SHOULD #3: disables the
            // active step's write form — `abandon` stays enabled, it only
            // ever revokes.
            'tenantOffboarded' => $tenantOffboarded,
            // The closed scope catalogue and the owner-reserved subset of it
            // (ADR 0003 §2 step 2) — read from `ServiceScope` itself, so the
            // screen can never list a scope `/v1` does not also check, or
            // disagree with the domain about which two are reserved.
            'scopeCatalogue' => ServiceScope::values(),
            'ownerOnlyScopes' => ServiceScope::ownerOnly(),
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
                'signingKeyRevealedAt' => $row->signingKeyRevealedAt?->copy()->setTimezone($tz)->toIso8601String(),
                'probeOutcome' => $row->probeOutcome,
                'completedAt' => $row->completedAt?->copy()->setTimezone($tz)->toIso8601String(),
                'abandonedAt' => $row->abandonedAt?->copy()->setTimezone($tz)->toIso8601String(),
                'createdAt' => $row->createdAt->copy()->setTimezone($tz)->toIso8601String(),
            ],
        ]);
    }
}

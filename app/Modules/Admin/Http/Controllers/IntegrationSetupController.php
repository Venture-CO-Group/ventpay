<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Domain\IntegrationSetup;
use App\Modules\Integrations\Domain\SetupNotFound;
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
            ],
        ]);
    }
}

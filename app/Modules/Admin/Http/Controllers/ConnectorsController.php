<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\LiveSwitches;
use App\Modules\Admin\Domain\AdminRole;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Fx\Domain\Contracts\FxSourceCheck;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Invoicing\Domain\Contracts\InvoicerAccountBrowse;
use App\Modules\Invoicing\Domain\Contracts\InvoicerCredentials;
use App\Modules\Invoicing\Domain\InvoicerAccountView;
use App\Modules\Payments\Domain\Contracts\GatewayAccountBrowse;
use App\Modules\Payments\Domain\Contracts\GatewayCredentials;
use App\Modules\Payments\Domain\GatewayAccountView;
use App\Modules\Payments\Domain\StopInterval;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Secrets\CredentialStatus;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Connectors (specifikáció 20.1, 2.4): provider accounts, the invoicer and the
 * live switches. READ ONLY, and `owner`.
 *
 * No secret is ever shown: a stored one is sealed and write-only (ADR 0014),
 * the screen says whether one is set, when and by whom. The spec's "gateway
 * toggle" has no column to toggle, and switching the active invoicer switches
 * the fiscal serial range — both are owner decisions (HUMAN-QUEUE #71), not
 * screens.
 */
final class ConnectorsController
{
    public function __invoke(
        AdminScope $scope,
        LiveSwitches $switches,
        GatewayAccountBrowse $gateways,
        InvoicerAccountBrowse $invoicers,
        Tenants $tenants,
        FxSourceCheck $fx,
        GatewayCredentials $gatewayCredentials,
        InvoicerCredentials $invoicerCredentials,
        SecretSealer $sealer,
        Request $request,
    ): Response {
        $identity = $request->session()->get(RequireAdminSession::SESSION_KEY);
        $tenantId = $scope->sessionTenant();

        [$gatewayRows, $invoicerRows, $tenantOffboarded, $statuses] = $tenantId === null
            ? [[], [], false, []]
            : $scope->forTenant($tenantId, fn (): array => [
                $gateways->all(), $invoicers->all(), $tenants->isOffboarded(),
                $gatewayCredentials->statuses() + $invoicerCredentials->statuses(),
            ]);

        return Inertia::render('Connectors', [
            'tenant' => $tenantId,
            // The stop, resume and activate controls are the owner's (UI v2 U8).
            'canManage' => $identity instanceof SsoIdentity && AdminRole::named('owner')->satisfiedBy($identity),
            // HUMAN-QUEUE #80 review (PR #100), (4): the resume and the
            // invoicer-activate forms disable themselves on this,
            // client-side, before the admin's own `X-Inertia` request to a
            // guarded route ever goes out. `stop` stays enabled — it is not
            // guarded (it only stops, never starts).
            'tenantOffboarded' => $tenantOffboarded,
            // The last owner write, for the screen to confirm (HUMAN-QUEUE #71).
            'written' => $request->session()->get('connectorWritten'),
            'gateways' => array_map(fn (GatewayAccountView $g): array => [
                'id' => $g->id,
                'provider' => $g->provider,
                // The tenant's chosen gateway for this account's world.
                'active' => $g->active,
                'displayName' => $g->displayName,
                'livemode' => $g->livemode,
                'credentialSource' => $g->credentialSource,
                'webhookConfigured' => $g->webhookConfigured,
                'verifiedAt' => $g->verifiedAt?->toDateString(),
                'lastCheckedAt' => $g->lastCheckedAt?->toDateTimeString(),
                'lastCheckOutcome' => $g->lastCheckOutcome,
                'stops' => array_map(fn (StopInterval $s): array => [
                    'stoppedAt' => $s->stoppedAt->toDateString(),
                    'resumedAt' => $s->resumedAt?->toDateString(),
                ], $g->stops),
                'newChargesStoppedAt' => $g->newChargesStoppedAt?->toDateString(),
                'newChargesStoppedReason' => $g->newChargesStoppedReason,
            ], $gatewayRows),
            'invoicers' => array_map(fn (InvoicerAccountView $i): array => [
                'id' => $i->id,
                'provider' => $i->provider,
                'displayName' => $i->displayName,
                'active' => $i->active,
                'livemode' => $i->livemode,
                'verifiedAt' => $i->verifiedAt?->toDateString(),
                'lastCheckedAt' => $i->lastCheckedAt?->toDateTimeString(),
                'lastCheckOutcome' => $i->lastCheckOutcome,
            ], $invoicerRows),
            // The index guarantees AT MOST one active invoicer, not one: a tenant
            // whose only account was deactivated can invoice nothing.
            'hasActiveInvoicer' => $invoicerRows !== [] && array_filter($invoicerRows, fn (InvoicerAccountView $i): bool => $i->active) !== [],
            // ADR 0014: write-only. Per account: where the credential comes from, and — when one is stored — when and
            // by whom it was last changed. No value, no hash, no length. `available` false (no ring, no library): the
            // entry forms are closed and say why; everything keeps working from the environment.
            'secrets' => [
                'available' => $sealer->available(),
                'reason' => $sealer->unavailableReason(),
                'accounts' => array_map(fn (CredentialStatus $c): array => [
                    'source' => $c->source,
                    'set' => $c->set,
                    'setAt' => $c->setAt?->toDateTimeString(),
                    'setBy' => $c->setBy,
                ], $statuses),
            ],
            'switches' => $switches->all(),
            // The test's own answer, shown once (UI v2 U8): which connector,
            // and an outcome code the screen translates.
            'tested' => $request->session()->get('connectorTested'),
            // The FX source: its newest quotation and how old it is.
            'fx' => $this->fxPanel($fx),
            // The family connectors, from their own switches: ventMail and
            // ventVault have no connection test yet (they are `TODO` hosts).
            'family' => [
                'ventmail' => $switches->isOn('VENTMAIL_ENABLED'),
                'ventvault' => $switches->isOn('VENTVAULT_ENABLED'),
            ],
            // The bound world, so the screen can tell which accounts a test reaches.
            'world' => $scope->sessionMode()->value,
            // A switch that is on with the null driver moves nothing; the two
            // together say what is actually live.
            'drivers' => [
                'payments' => $gateways->configuredDriver(),
                'invoicing' => $invoicers->configuredDriver(),
            ],
        ]);
    }

    /**
     * @return array{source: string, latestQuoteDate: string|null, ageDays: int|null, maxStaleDays: int, outcome: string}
     */
    private function fxPanel(FxSourceCheck $fx): array
    {
        $status = $fx->current();

        return [
            'source' => $status->source,
            'latestQuoteDate' => $status->latestQuoteDate,
            'ageDays' => $status->ageDays,
            'maxStaleDays' => $status->maxStaleDays,
            'outcome' => $status->outcome->value,
        ];
    }
}

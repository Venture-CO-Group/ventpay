<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\GatewayAccountBrowse;
use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use App\Modules\Payments\Domain\GatewayAccountView;
use App\Modules\Payments\Domain\StopInterval;
use App\Modules\Platform\Domain\Contracts\Reasons;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;

/**
 * Row level security scopes this to the bound tenant. Named columns: the
 * provider's account and endpoint ids never leave the database for this read.
 */
final class DatabaseGatewayAccountBrowse implements GatewayAccountBrowse
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly GatewayProviders $providers,
        private readonly Reasons $reasons,
    ) {}

    public function configuredDriver(): string
    {
        $driver = $this->providers->configured();

        return array_key_exists($driver, GatewayFactory::ADAPTERS) ? $driver : 'unknown';
    }

    public function all(): array
    {
        $rows = $this->database->connection()->table('gateway_accounts')
            ->select(['id', 'provider', 'active', 'display_name', 'livemode', 'credential_source', 'verified_at', 'last_checked_at', 'last_check_outcome', 'new_charges_stopped_at', 'new_charges_stopped_reason_ref'])
            ->selectRaw('webhook_endpoint_id is not null as webhook_configured')
            ->orderBy('provider')
            ->get();

        // The stop reason through its reference only (#108 (a)). The old text
        // column is no longer read: it is emptied and dropped (owner approval,
        // 2026-10-15), and this release is the one that must not need it.
        $texts = $this->reasons->findMany(array_values(array_filter($rows->pluck('new_charges_stopped_reason_ref')->map(fn ($id) => $id === null ? null : (string) $id)->all())));

        $stops = $this->stops();

        return $rows
            ->map(fn (object $row): GatewayAccountView => new GatewayAccountView(
                id: (string) $row->id,
                provider: (string) $row->provider,
                active: (bool) $row->active,
                displayName: (string) $row->display_name,
                livemode: (bool) $row->livemode,
                credentialSource: (string) $row->credential_source,
                webhookConfigured: (bool) $row->webhook_configured,
                verifiedAt: $row->verified_at === null ? null : Carbon::parse((string) $row->verified_at),
                newChargesStoppedAt: $row->new_charges_stopped_at === null ? null : Carbon::parse((string) $row->new_charges_stopped_at),
                newChargesStoppedReason: $row->new_charges_stopped_reason_ref === null
                    ? null
                    : ($texts[(string) $row->new_charges_stopped_reason_ref] ?? null),
                lastCheckedAt: $row->last_checked_at === null ? null : Carbon::parse((string) $row->last_checked_at),
                lastCheckOutcome: $row->last_check_outcome === null ? null : (string) $row->last_check_outcome,
                stops: $stops[(string) $row->id] ?? [],
            ))
            ->values()
            ->all();
    }

    /**
     * Each account's stop events, paired back into intervals, oldest first.
     * The same pairing `DatabaseGatewayStopHistory` does, but per account.
     *
     * @return array<string, list<StopInterval>>
     */
    private function stops(): array
    {
        $events = $this->database->connection()->table('gateway_account_stops')
            ->orderBy('gateway_account_id')->orderBy('occurred_at')->orderBy('seq')
            ->get(['gateway_account_id', 'event', 'occurred_at']);

        $open = [];
        $out = [];

        foreach ($events as $event) {
            $account = (string) $event->gateway_account_id;
            $at = Carbon::parse((string) $event->occurred_at);

            if ((string) $event->event === 'stopped') {
                $open[$account] = $at;

                continue;
            }

            if (array_key_exists($account, $open)) {
                $out[$account][] = new StopInterval($open[$account], $at);
                unset($open[$account]);
            }
        }

        foreach ($open as $account => $stoppedAt) {
            $out[$account][] = new StopInterval($stoppedAt, null);
        }

        return $out;
    }
}

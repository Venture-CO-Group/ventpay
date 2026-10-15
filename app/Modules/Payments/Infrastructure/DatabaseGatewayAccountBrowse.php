<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\GatewayAccountBrowse;
use App\Modules\Payments\Domain\GatewayAccountView;
use App\Modules\Platform\Domain\Contracts\Reasons;
use Illuminate\Contracts\Config\Repository;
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
        private readonly Repository $config,
        private readonly Reasons $reasons,
    ) {}

    public function configuredDriver(): string
    {
        $driver = $this->config->get('ventpay.payments.driver');

        return is_string($driver) && array_key_exists($driver, GatewayFactory::ADAPTERS) ? $driver : 'unknown';
    }

    public function all(): array
    {
        $rows = $this->database->connection()->table('gateway_accounts')
            ->select(['id', 'provider', 'display_name', 'livemode', 'credential_source', 'verified_at', 'new_charges_stopped_at', 'new_charges_stopped_reason', 'new_charges_stopped_reason_ref'])
            ->selectRaw('webhook_endpoint_id is not null as webhook_configured')
            ->orderBy('provider')
            ->get();

        // The stop reason through its reference only (#108 (a)). The old text
        // column is no longer read: it is emptied and dropped (owner approval,
        // 2026-10-15), and this release is the one that must not need it.
        $texts = $this->reasons->findMany(array_values(array_filter($rows->pluck('new_charges_stopped_reason_ref')->map(fn ($id) => $id === null ? null : (string) $id)->all())));

        return $rows
            ->map(fn (object $row): GatewayAccountView => new GatewayAccountView(
                id: (string) $row->id,
                provider: (string) $row->provider,
                displayName: (string) $row->display_name,
                livemode: (bool) $row->livemode,
                credentialSource: (string) $row->credential_source,
                webhookConfigured: (bool) $row->webhook_configured,
                verifiedAt: $row->verified_at === null ? null : Carbon::parse((string) $row->verified_at),
                newChargesStoppedAt: $row->new_charges_stopped_at === null ? null : Carbon::parse((string) $row->new_charges_stopped_at),
                newChargesStoppedReason: $row->new_charges_stopped_reason_ref === null
                    ? null
                    : ($texts[(string) $row->new_charges_stopped_reason_ref] ?? null),
            ))
            ->values()
            ->all();
    }
}

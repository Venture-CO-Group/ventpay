<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\GatewayAccountBrowse;
use App\Modules\Payments\Domain\GatewayAccountView;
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
    ) {}

    public function configuredDriver(): string
    {
        $driver = $this->config->get('ventpay.payments.driver');

        return is_string($driver) && array_key_exists($driver, GatewayFactory::ADAPTERS) ? $driver : 'unknown';
    }

    public function all(): array
    {
        return $this->database->connection()->table('gateway_accounts')
            ->select(['id', 'provider', 'display_name', 'livemode', 'credential_source', 'verified_at', 'new_charges_stopped_at', 'new_charges_stopped_reason'])
            ->selectRaw('webhook_endpoint_id is not null as webhook_configured')
            ->orderBy('provider')
            ->get()
            ->map(fn (object $row): GatewayAccountView => new GatewayAccountView(
                id: (string) $row->id,
                provider: (string) $row->provider,
                displayName: (string) $row->display_name,
                livemode: (bool) $row->livemode,
                credentialSource: (string) $row->credential_source,
                webhookConfigured: (bool) $row->webhook_configured,
                verifiedAt: $row->verified_at === null ? null : Carbon::parse((string) $row->verified_at),
                newChargesStoppedAt: $row->new_charges_stopped_at === null ? null : Carbon::parse((string) $row->new_charges_stopped_at),
                newChargesStoppedReason: $row->new_charges_stopped_reason === null ? null : (string) $row->new_charges_stopped_reason,
            ))
            ->values()
            ->all();
    }
}

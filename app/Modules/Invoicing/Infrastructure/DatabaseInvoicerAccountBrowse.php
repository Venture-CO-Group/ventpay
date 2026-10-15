<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\InvoicerAccountBrowse;
use App\Modules\Invoicing\Domain\InvoicerAccountView;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;

final class DatabaseInvoicerAccountBrowse implements InvoicerAccountBrowse
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly Repository $config,
    ) {}

    public function configuredDriver(): string
    {
        $driver = $this->config->get('ventpay.invoicing.driver');

        return is_string($driver) && array_key_exists($driver, InvoicerFactory::ADAPTERS) ? $driver : 'unknown';
    }

    public function all(): array
    {
        return $this->database->connection()->table('invoicer_accounts')
            ->select(['id', 'provider', 'display_name', 'active', 'livemode', 'verified_at', 'last_checked_at', 'last_check_outcome'])
            ->orderByDesc('active')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (object $row): InvoicerAccountView => new InvoicerAccountView(
                id: (string) $row->id,
                provider: (string) $row->provider,
                displayName: (string) $row->display_name,
                active: (bool) $row->active,
                livemode: (bool) $row->livemode,
                verifiedAt: $row->verified_at === null ? null : Carbon::parse((string) $row->verified_at),
                lastCheckedAt: $row->last_checked_at === null ? null : Carbon::parse((string) $row->last_checked_at),
                lastCheckOutcome: $row->last_check_outcome === null ? null : (string) $row->last_check_outcome,
            ))
            ->values()
            ->all();
    }
}

<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\MaintenanceLog;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * A tenant leaves (M6.6c — HUMAN-QUEUE #14, #48, #50).
 *
 * Not a delete: the tenant's accounting records — documents, fiscal
 * documents, determinations, payments, the ledger — are kept for the
 * retention period, and the database refuses to delete a tenant that has any
 * (`tenants_keep_accounting_records`). What leaving means instead:
 *
 * - the tenant is marked offboarded;
 * - its family applications lose API access (service clients revoked) and
 *   its webhook endpoints stop receiving;
 * - every customer is forgotten, the same way as on a data subject's request
 *   (`ventpay:forget-customer`).
 *
 * The invoicer and gateway accounts stay: a correction or a refund may still
 * be owed on a document inside the retention period.
 *
 * Refused while any subscription is live: ending them is a decision about
 * money — a final invoice, a refund — that a person makes first.
 */
final class VentpayOffboardTenantCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:offboard-tenant
        {tenant : The tenant id}
        {--force : Do not ask for confirmation}
        {--connection=pgsql_owner : The owner connection to run as}';

    /** @var string */
    protected $description = 'Offboard a tenant: remove its access and forget its customers, keeping the accounting records.';

    private const TERMINAL = ['canceled', 'incomplete_expired'];

    public function __construct(
        private readonly CurrentActor $actors,
        private readonly MaintenanceLog $maintenance,
    ) {
        parent::__construct();
    }

    public function handle(DatabaseManager $database): int
    {
        $tenantId = (string) $this->argument('tenant');
        $connectionName = (string) $this->option('connection');

        if (! Str::isUuid($tenantId)) {
            $this->error('The tenant must be an id.');

            return self::FAILURE;
        }

        if ($connectionName === '' || $connectionName === (string) Config::get('database.default')) {
            $this->error('--connection must be the owner connection, not the application one.');

            return self::FAILURE;
        }

        $owner = $database->connection($connectionName);

        if (! $owner->table('tenants')->where('id', $tenantId)->exists()) {
            $this->error("No tenant {$tenantId}.");

            return self::FAILURE;
        }

        if ($this->option('force') !== true && ! $this->confirm("Offboard tenant {$tenantId}? Its customers will be forgotten.", false)) {
            return self::FAILURE;
        }

        $variable = (string) Config::get('ventpay.tenancy.session_variable');

        try {
            $owner->statement('select set_config(?, ?, false)', [$variable, $tenantId]);

            $live = $owner->table('subscriptions')
                ->where('tenant_id', $tenantId)
                ->whereNotIn('state', self::TERMINAL)
                ->count();

            if ($live > 0) {
                $this->error("Tenant {$tenantId} has {$live} live subscription(s); end them first — a final invoice or a refund is a person's decision.");

                return self::FAILURE;
            }

            $access = $owner->transaction(function () use ($owner, $tenantId, $connectionName): int {
                $now = Date::now();

                $owner->table('tenants')->where('id', $tenantId)->whereNull('offboarded_at')
                    ->update(['offboarded_at' => $now, 'updated_at' => $now]);

                $revoked = $owner->table('service_clients')->where('tenant_id', $tenantId)->whereNull('revoked_at')
                    ->update(['revoked_at' => $now, 'updated_at' => $now]);

                $silenced = $owner->table('webhook_endpoints')->where('tenant_id', $tenantId)->where('active', true)
                    ->update(['active' => false, 'updated_at' => $now]);

                $this->maintenance->record(
                    connection: $connectionName,
                    command: 'ventpay:offboard-tenant',
                    target: 'tenant_access',
                    affected: $revoked + $silenced,
                    actor: $this->actors->actor(),
                    options: ['tenant_id' => $tenantId, 'service_clients_revoked' => $revoked, 'webhook_endpoints_silenced' => $silenced],
                );

                return $revoked + $silenced;
            });

            $customers = $owner->table('customers')
                ->where('tenant_id', $tenantId)
                ->whereNull('forgotten_at')
                ->orderBy('created_at')
                ->pluck('id');
        } finally {
            $owner->statement('select set_config(?, ?, false)', [$variable, '']);
        }

        $forgotten = 0;
        $refused = 0;

        foreach ($customers as $customerId) {
            // One by one, through the same path as a data subject's request —
            // each inside its own failure boundary, so one customer with an
            // unsettled document does not leave the rest remembered.
            $exit = Artisan::call('ventpay:forget-customer', [
                'customer' => (string) $customerId,
                '--tenant' => $tenantId,
                '--force' => true,
                '--connection' => $connectionName,
            ]);

            $exit === self::SUCCESS ? $forgotten++ : $refused++;
        }

        $this->info("Tenant {$tenantId} offboarded: {$access} access grant(s) removed, {$forgotten} customer(s) forgotten.");

        if ($refused > 0) {
            $this->warn("{$refused} customer(s) could not be forgotten yet (unsettled documents or invoices not yet issued); settle them and run this again.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}

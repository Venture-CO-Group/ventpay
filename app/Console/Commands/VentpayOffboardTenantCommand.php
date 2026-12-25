<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\MaintenanceLog;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Throwable;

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
        $terminal = array_values(array_map(
            fn (SubscriptionState $state): string => $state->value,
            array_filter(SubscriptionState::cases(), fn (SubscriptionState $state): bool => $state->isTerminal()),
        ));

        try {
            $owner->statement('select set_config(?, ?, false)', [$variable, $tenantId]);

            // One transaction, the tenant row held: the access is taken FIRST
            // and the live-subscription check runs after it; a live one found
            // rolls the whole of it back. Under READ COMMITTED a request that
            // authenticated before this commits can still insert after the
            // check — the subscription paths do not take this row yet
            // (HUMAN-QUEUE #80) — and the forget then refuses that customer
            // and lists its id, so it is seen, not lost.
            /** @var array{access: int, reasons: int} $outcome */
            $outcome = $owner->transaction(function () use ($owner, $tenantId, $connectionName, $terminal): array {
                $owner->table('tenants')->where('id', $tenantId)->lockForUpdate()->first();
                $now = Date::now();

                $clients = $owner->table('service_clients')->where('tenant_id', $tenantId)->whereNull('revoked_at')->pluck('id')->all();
                $owner->table('service_clients')->where('tenant_id', $tenantId)->whereIn('id', $clients)
                    ->update(['revoked_at' => $now, 'updated_at' => $now]);

                $live = $owner->table('subscriptions')->where('tenant_id', $tenantId)->whereNotIn('state', $terminal)->count();

                if ($live > 0) {
                    throw new LiveSubscriptions($live);
                }

                $endpoints = $owner->table('webhook_endpoints')->where('tenant_id', $tenantId)->where('active', true)->pluck('id')->all();
                $owner->table('webhook_endpoints')->where('tenant_id', $tenantId)->whereIn('id', $endpoints)
                    ->update(['active' => false, 'updated_at' => $now]);

                // The tenant's own people: their names and e-mails have no
                // accounting purpose, and a membership of a workspace that is
                // gone is access nobody should keep.
                $members = $owner->table('workspace_members')->where('tenant_id', $tenantId)->delete();

                // Every free-text reason this tenant's admins ever typed
                // (HUMAN-QUEUE #72, #95 c; coordinator SHOULD 1) — a gateway
                // stop/resume, an invoicer activation, a webhook "who asked",
                // whatever is not tied to a customer this run's
                // `ventpay:forget-customer` pass below will reach. Offboarding
                // only MARKS the tenant row (`offboarded_at`) rather than
                // deleting it — the accounting-records CHECK refuses an
                // actual delete for as long as there is one — so the
                // `tenant_id` cascade `reasons` otherwise relies on never
                // fires here. Explicit, in the same transaction as the mark,
                // rather than waiting for a tenant purge that may never come.
                $reasons = $owner->table('reasons')->where('tenant_id', $tenantId)->delete();

                // ADR 0007 (GDPR): every live card update link of the tenant,
                // in both worlds, answers as unknown from now on — the
                // forget pass below reaches only customers not forgotten yet.
                $links = $owner->table('card_update_links')->where('tenant_id', $tenantId)
                    ->whereNull('used_at')->whereNull('revoked_at')
                    ->update(['revoked_at' => $now, 'revoke_reason' => 'tenant_offboarded', 'revoked_by_sub' => $this->actors->actor()->type.':'.($this->actors->actor()->id ?? ''), 'updated_at' => $now]);

                // M7.7 (ADR 0007, GDPR): the same for every live public
                // document link — the page and its PDF answer 404 from now on.
                $documentLinks = $owner->table('document_links')->where('tenant_id', $tenantId)
                    ->whereNull('revoked_at')
                    ->update(['revoked_at' => $now, 'revoke_reason' => 'tenant_offboarded', 'revoked_by_sub' => $this->actors->actor()->type.':'.($this->actors->actor()->id ?? ''), 'updated_at' => $now]);

                $owner->table('tenants')->where('id', $tenantId)->whereNull('offboarded_at')
                    ->update(['offboarded_at' => $now, 'updated_at' => $now]);

                $details = [
                    'service_clients_revoked' => $clients,
                    'webhook_endpoints_silenced' => $endpoints,
                    'workspace_members_removed' => $members,
                    'reasons_removed' => $reasons,
                    'card_update_links_revoked' => $links,
                    'document_links_revoked' => $documentLinks,
                ];

                $this->maintenance->record(
                    connection: $connectionName,
                    command: 'ventpay:offboard-tenant',
                    target: 'tenant_access',
                    affected: count($clients) + count($endpoints) + $members + $reasons,
                    actor: $this->actors->actor(),
                    options: [
                        'tenant_id' => $tenantId,
                        'service_clients_revoked' => implode(',', $clients),
                        'webhook_endpoints_silenced' => implode(',', $endpoints),
                        'workspace_members_removed' => $members,
                        'reasons_removed' => $reasons,
                        'card_update_links_revoked' => $links,
                        'document_links_revoked' => $documentLinks,
                    ],
                );

                // And into the tenant's own trail, where "who took our access,
                // and when" will be asked.
                $owner->table('audit_logs')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'actor_type' => $this->actors->actor()->type,
                    'actor_id' => $this->actors->actor()->id,
                    'action' => 'tenant.offboarded',
                    'resource_type' => 'tenant',
                    'resource_id' => $tenantId,
                    'changes' => json_encode($details, JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                ]);

                return ['access' => count($clients) + count($endpoints) + $members, 'reasons' => $reasons];
            });

            $access = (int) $outcome['access'];
            $reasonsRemoved = (int) $outcome['reasons'];

            $customers = $owner->table('customers')
                ->where('tenant_id', $tenantId)
                ->whereNull('forgotten_at')
                ->orderBy('created_at')
                ->pluck('id');
        } catch (LiveSubscriptions $e) {
            $this->error("Tenant {$tenantId} has {$e->count} live subscription(s); end them first — a final invoice or a refund is a person's decision.");

            return self::FAILURE;
        } finally {
            $owner->statement('select set_config(?, ?, false)', [$variable, '']);
        }

        $forgotten = 0;
        $refused = [];

        foreach ($customers as $customerId) {
            // One by one, through the same path as a data subject's request —
            // each inside its own failure boundary, so one customer with an
            // unsettled document, or one that throws, does not leave the rest
            // remembered.
            try {
                $exit = Artisan::call('ventpay:forget-customer', [
                    'customer' => (string) $customerId,
                    '--tenant' => $tenantId,
                    '--force' => true,
                    '--connection' => $connectionName,
                ]);
            } catch (Throwable $e) {
                $exit = self::FAILURE;
            }

            if ($exit === self::SUCCESS) {
                $forgotten++;
            } else {
                $refused[] = (string) $customerId;
            }
        }

        $this->info("Tenant {$tenantId} offboarded: {$access} access grant(s) removed, {$reasonsRemoved} reason(s) removed, {$forgotten} customer(s) forgotten.");

        if ($refused !== []) {
            // Ids only: the reason is in the forget command's own refusal,
            // and a name here would be the very data being erased.
            $this->warn(count($refused).' customer(s) could not be forgotten yet (unsettled documents, invoices not yet issued, or an error); settle them and run this again:');

            foreach ($refused as $id) {
                $this->line('  '.$id);
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}

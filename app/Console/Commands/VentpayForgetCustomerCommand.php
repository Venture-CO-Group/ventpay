<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Customers\Application\ForgetCustomer;
use App\Modules\Customers\Domain\CustomerNotForgettable;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * Forgets one customer on a data subject's request (M6.6 — HUMAN-QUEUE #10,
 * #15, #47, #53). The model: anonymise the person, keep the documents.
 *
 * Two halves. The application half (`ForgetCustomer`) empties the customer
 * row, deletes addresses and tax identities, and detaches the cards. The
 * owner half — this command's own work — reaches what the application role
 * deliberately cannot, because those tables are append-only by grant:
 *
 * - the free text of the customer's subscription changes (`reason`, `note`);
 * - the consuming app's reference in the customer's own audit rows;
 * - the entitlement snapshots, which say who the customer was and that they
 *   stopped paying;
 * - VIES checks of the customer's VAT numbers that no tax determination
 *   rests on (for a sole trader the number identifies a person; a check a
 *   determination cites is tax evidence and stays);
 * - billed usage references, reduced to the `[retention]` marker the usage
 *   trigger allows.
 *
 * Documents, payments, tax determinations, the ledger and fiscal documents
 * are not touched: they are the accounting record (eight years).
 *
 * A human act with a reason behind it, so it asks — `--force` for a
 * scripted run that has already been approved.
 */
final class VentpayForgetCustomerCommand extends Command
{
    private const FORGOTTEN = '[forgotten]';

    private const RETENTION = '[retention]';

    /** @var string */
    protected $signature = 'ventpay:forget-customer
        {customer : The customer id}
        {--tenant= : The tenant the customer belongs to}
        {--force : Do not ask for confirmation}
        {--connection=pgsql_owner : The owner connection to run as}';

    /** @var string */
    protected $description = 'Forget a customer on request: anonymise the person, keep the accounting record.';

    public function handle(TenantContext $context, ForgetCustomer $forget, DatabaseManager $database): int
    {
        $customerId = (string) $this->argument('customer');
        $tenantId = (string) $this->option('tenant');

        if ($tenantId === '') {
            $this->error('--tenant is required: a customer id means nothing outside its tenant.');

            return self::FAILURE;
        }

        if ($this->option('force') !== true && ! $this->confirm("Forget customer {$customerId}? This cannot be undone.", false)) {
            return self::FAILURE;
        }

        $owner = $this->owner($database, $tenantId);

        // Before the application half deletes them: which VAT numbers this
        // customer ever had, so their unreferenced checks can go too.
        $vatNumbers = $owner->table('tax_identities')->where('customer_id', $customerId)->pluck('value')
            ->map(fn (mixed $value): string => (string) $value)->all();

        try {
            $unreached = $context->runFor($tenantId, fn (): int => $forget->handle($customerId));
        } catch (CustomerNotForgettable|InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $counts = $owner->transaction(function () use ($owner, $customerId, $vatNumbers): array {
            $subscriptions = $owner->table('subscriptions')->where('customer_id', $customerId)->pluck('id')->all();

            $events = $subscriptions === [] ? 0 : $owner->table('subscription_events')
                ->whereIn('subscription_id', $subscriptions)
                ->where(fn ($query) => $query->whereNotNull('note')->orWhere('reason', '!=', self::FORGOTTEN))
                ->update(['note' => null, 'reason' => self::FORGOTTEN]);

            $audit = $owner->table('audit_logs')
                ->where('resource_type', 'customer')
                ->where('resource_id', $customerId)
                // `->>`, not `?`: the query builder reads a bare `?` as a binding.
                ->whereRaw("changes->>'external_ref' is not null")
                ->update(['changes' => $owner->raw("changes || jsonb_build_object('external_ref', '".self::FORGOTTEN."')")]);

            $snapshots = $owner->table('entitlement_snapshots')->where('customer_id', $customerId)->delete();

            $checks = $vatNumbers === [] ? 0 : $owner->table('vies_checks')
                ->whereIn('vat_number', $vatNumbers)
                ->whereNotExists(fn ($query) => $query->from('tax_determinations')->whereColumn('tax_determinations.vies_check_id', 'vies_checks.id'))
                ->delete();

            $usage = $subscriptions === [] ? 0 : $owner->table('usage_records')
                ->whereIn('subscription_id', $subscriptions)
                ->whereNotNull('billed_on_document_id')
                ->where('reference', 'not like', self::RETENTION.'%')
                ->update(['reference' => $owner->raw("'".self::RETENTION."-' || id")]);

            return compact('events', 'audit', 'snapshots', 'checks', 'usage');
        });

        $this->info(sprintf(
            'Customer %s forgotten. Cleared: %d change reason(s)/note(s), %d audit reference(s), %d entitlement snapshot(s), %d VIES check(s), %d usage reference(s).',
            $customerId, $counts['events'], $counts['audit'], $counts['snapshots'], $counts['checks'], $counts['usage'],
        ));

        if ($unreached > 0) {
            $this->warn("{$unreached} card(s) are detached here but the provider could not be told; detach them at the provider by hand.");
        }

        return self::SUCCESS;
    }

    /**
     * The owner connection, scoped to the tenant: every table is under FORCE
     * row level security, so even the owner sees nothing until the session
     * variable names a tenant.
     */
    private function owner(DatabaseManager $database, string $tenantId): ConnectionInterface
    {
        $name = $this->option('connection');
        $connection = $database->connection(is_string($name) && $name !== '' ? $name : 'pgsql_owner');

        $connection->statement('select set_config(?, ?, false)', [(string) Config::get('ventpay.tenancy.session_variable'), $tenantId]);

        return $connection;
    }
}

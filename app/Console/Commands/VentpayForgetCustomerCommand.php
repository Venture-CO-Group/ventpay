<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Customers\Application\ForgetCustomer;
use App\Modules\Customers\Domain\CustomerNotForgettable;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\MaintenanceLog;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Tax\Domain\VatNumber;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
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
 * - `mail_dispatches` rows about the customer (M6 ventMail activation
 *   review, second-reviewer pass): the row carries the recipient address and
 *   the template's own variables in full, and there is no `customer_id`
 *   column to join on. Matched primarily by `subject_ref` — an opaque
 *   'customer:<id>' a caller such as Dunning writes and Platform never reads
 *   — which does not move when the address on file changes after the mail
 *   was sent. A caller that names none, and every row from before
 *   `subject_ref` existed, still matches by address: `lower(to)` against
 *   both the billing profile's `invoice_email` and the signup `email`,
 *   captured BEFORE the application half clears them.
 * - billed usage references, reduced to the `[retention]` marker the usage
 *   trigger allows.
 * - the consuming app's own reference (`customer_ref`, M6 family-integration)
 *   wherever it sits in an event payload already written to the outbox or
 *   already queued for — or already attempted at — a webhook endpoint. Both
 *   `outbox_events` and `webhook_deliveries` are append-only by grant, and an
 *   unpublished or dead-lettered row would otherwise carry the forgotten
 *   customer's reference indefinitely — the relay retries it for weeks, and a
 *   dead letter sits until an operator resends it.
 * - the free text behind this customer's own dunning overrides
 *   (`reasons` where `subject_type = 'dunning_process'`, HUMAN-QUEUE #72):
 *   the dunning process row stays — forgetting the customer does not unmake
 *   the chase — but an admin's own words about them do not have a reason to
 *   outlive the person they are about either.
 * - the customer's free-text cancellation feedback (`reasons` where
 *   `action = 'subscription.cancellation_feedback'`, M7.5), before its 730 days.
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

    public function __construct(
        private readonly CurrentActor $actors,
        private readonly MaintenanceLog $maintenance,
    ) {
        parent::__construct();
    }

    public function handle(TenantContext $context, ForgetCustomer $forget, DatabaseManager $database): int
    {
        $customerId = (string) $this->argument('customer');
        $tenantId = (string) $this->option('tenant');

        if (! Str::isUuid($tenantId) || ! Str::isUuid($customerId)) {
            $this->error('The customer and --tenant must both be ids: a customer id means nothing outside its tenant.');

            return self::FAILURE;
        }

        $connectionName = (string) $this->option('connection');

        if ($connectionName === '' || $connectionName === (string) Config::get('database.default')) {
            // The application role cannot touch the append-only tables, and
            // finding that out AFTER the application half has committed would
            // leave the erasure half done.
            $this->error('--connection must be the owner connection, not the application one.');

            return self::FAILURE;
        }

        if ($this->option('force') !== true && ! $this->confirm("Forget customer {$customerId}? This cannot be undone.", false)) {
            return self::FAILURE;
        }

        $owner = $database->connection($connectionName);
        $variable = (string) Config::get('ventpay.tenancy.session_variable');

        try {
            $owner->statement('select set_config(?, ?, false)', [$variable, $tenantId]);

            // Before the application half deletes them: which VAT numbers this
            // customer ever had — canonical, the way VIES checks are stored —
            // so their unreferenced checks can go too.
            $vatNumbers = $owner->table('tax_identities')
                ->where('tenant_id', $tenantId)
                ->where('customer_id', $customerId)
                ->pluck('value')
                ->map(fn (mixed $value): ?string => VatNumber::looksValid((string) $value) ? VatNumber::parse((string) $value)->value : null)
                ->filter()
                ->values()
                ->all();

            // Also before the application half clears them: the fallback for
            // a mail_dispatches row with no subject_ref is its address, and
            // both fields that can supply one — raw, the same way the VAT
            // numbers above are read, because this is a second correlation
            // key on the SAME two columns `Customers::billingEmail()` already
            // picks a winner from, not a place to call it twice.
            $emails = collect([
                $owner->table('customers')->where('tenant_id', $tenantId)->where('id', $customerId)->value('email'),
                $owner->table('customer_billing_profiles')->where('tenant_id', $tenantId)->where('customer_id', $customerId)->value('invoice_email'),
            ])
                ->filter(fn (mixed $value): bool => is_string($value) && $value !== '')
                ->map(fn (string $value): string => mb_strtolower($value))
                ->unique()
                ->values()
                ->all();

            // The customer's own world: the owner reads both, the application
            // half sees only the one it is bound to (ADR 0004). An unknown id
            // falls through to test, where the application half says so.
            $livemode = $owner->table('customers')->where('tenant_id', $tenantId)->where('id', $customerId)->value('livemode');

            try {
                $unreached = $context->runFor($tenantId, fn (): int => $forget->handle($customerId), Mode::fromLivemode($livemode === true));
            } catch (CustomerNotForgettable|InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $counts = $owner->transaction(fn (): array => $this->scrub($owner, $connectionName, $tenantId, $customerId, $vatNumbers, $emails));
        } finally {
            // Reset whatever happened: a reused owner connection must not run
            // its next job inside this tenant.
            $owner->statement('select set_config(?, ?, false)', [$variable, '']);
        }

        $this->info(sprintf(
            'Customer %s forgotten. Cleared: %d change reason(s)/note(s), %d audit row(s), %d entitlement snapshot(s), %d VIES check(s), %d usage reference(s), %d mail dispatch row(s), %d outbox customer_ref(s), %d webhook delivery customer_ref(s), %d dunning override reason(s), %d usage void reason(s), %d cancellation feedback text(s).',
            $customerId, $counts['events'], $counts['audit'], $counts['snapshots'], $counts['checks'], $counts['usage'], $counts['mail'],
            $counts['outbox_customer_ref'], $counts['delivery_customer_ref'], $counts['dunning_reasons'], $counts['usage_reasons'],
            $counts['cancellation_feedback'],
        ));

        if ($unreached > 0) {
            $this->warn("{$unreached} card(s) are detached here but the provider could not be told; detach them at the provider by hand.");
        }

        // What stays, said out loud — an answer to the data subject must not
        // claim more than was done (HUMAN-QUEUE #77).
        $this->line('Kept by design: billing and fiscal documents, the retained invoice buyer, payments, tax determinations and the ledger (accounting retention).');
        $this->line('Not reached here: provider-side records (ask the provider), gateway event payloads (pruned after their retention), unbilled usage references.');

        return self::SUCCESS;
    }

    /**
     * The owner half. Every query names the tenant: an owner that bypasses
     * row level security (a superuser — dev and CI, and nothing in the
     * repository says production is not) would otherwise reach every tenant.
     *
     * @param  list<string>  $vatNumbers
     * @param  list<string>  $emails  lowercased, the fallback match for a row
     *                                with no `subject_ref`
     * @return array{events: int, audit: int, snapshots: int, checks: int, usage: int, mail: int, outbox_customer_ref: int, delivery_customer_ref: int, dunning_reasons: int, usage_reasons: int, cancellation_feedback: int}
     */
    private function scrub(ConnectionInterface $owner, string $connectionName, string $tenantId, string $customerId, array $vatNumbers, array $emails): array
    {
        $subscriptions = $owner->table('subscriptions')->where('tenant_id', $tenantId)->where('customer_id', $customerId)->pluck('id')->all();
        $methods = $owner->table('payment_methods')->where('tenant_id', $tenantId)->where('customer_id', $customerId)->pluck('id')->all();

        $events = $subscriptions === [] ? 0 : $owner->table('subscription_events')
            ->where('tenant_id', $tenantId)
            ->whereIn('subscription_id', $subscriptions)
            ->where(fn ($query) => $query->whereNotNull('note')->orWhere('reason', '!=', self::FORGOTTEN))
            ->update(['note' => null, 'reason' => self::FORGOTTEN]);

        // `->>`, not `?`: the query builder reads a bare `?` as a binding.
        $audit = $owner->table('audit_logs')
            ->where('tenant_id', $tenantId)
            ->where('resource_type', 'customer')
            ->where('resource_id', $customerId)
            ->whereRaw("changes->>'external_ref' is not null")
            ->update(['changes' => $owner->raw("changes || jsonb_build_object('external_ref', '".self::FORGOTTEN."')")]);

        // The card's brand and last four, which `payment_method.stored`
        // carried into an eight-year trail the forget is meant to empty.
        $audit += $methods === [] ? 0 : $owner->table('audit_logs')
            ->where('tenant_id', $tenantId)
            ->where('resource_type', 'payment_method')
            ->whereIn('resource_id', $methods)
            ->whereRaw("(changes->>'brand' is not null or changes->>'last_four' is not null)")
            ->update(['changes' => $owner->raw("changes || jsonb_build_object('brand', '".self::FORGOTTEN."', 'last_four', '".self::FORGOTTEN."')")]);

        $snapshots = $owner->table('entitlement_snapshots')->where('tenant_id', $tenantId)->where('customer_id', $customerId)->delete();

        // The free text behind this customer's own dunning overrides
        // (HUMAN-QUEUE #72, coordinator SHOULD 1): `reasons.subject_id` is
        // not a real foreign key (the subject table varies by
        // `subject_type`), so nothing else ties a reason to the process it
        // is about once the CUSTOMER is forgotten — the process row itself
        // stays (forgetting a customer does not erase the chase, only the
        // person), but a reason naming them, in their own words, is exactly
        // what this command exists to remove. A subquery, not a plucked id
        // array: the set of this customer's processes is read and matched in
        // the SAME query, so nothing can drift between the two.
        $dunningReasons = $owner->table('reasons')
            ->where('tenant_id', $tenantId)
            ->where('subject_type', 'dunning_process')
            ->whereIn('subject_id', fn ($query) => $query->select('id')->from('dunning_processes')
                ->where('tenant_id', $tenantId)
                ->where('customer_id', $customerId))
            ->delete();

        // And the reasons this customer's usage records were voided for
        // (#108 (b)): the text lives in `reasons` since the void reason became
        // a reference, and a reason may name the customer in an operator's words.
        $usageReasons = $subscriptions === [] ? 0 : $owner->table('reasons')
            ->where('tenant_id', $tenantId)
            ->where('subject_type', 'usage_record')
            ->whereIn('subject_id', fn ($query) => $query->select('id')->from('usage_records')
                ->where('tenant_id', $tenantId)
                ->whereIn('subscription_id', $subscriptions))
            ->delete();

        // The customer's own words about why they cancelled (M7.5, ADR 0009):
        // kept 730 days for the statistics' sake, but an erasure does not wait
        // for that — the reason codes on `cancellation_requests` stay, the
        // text goes (PR #179 review).
        $cancellationFeedback = $subscriptions === [] ? 0 : $owner->table('reasons')
            ->where('tenant_id', $tenantId)
            ->where('subject_type', 'subscription')
            ->where('action', 'subscription.cancellation_feedback')
            ->whereIn('subject_id', $subscriptions)
            ->delete();

        // Only this tenant's checks of this customer's numbers, only those no
        // determination cites, and none of a number another customer of the
        // tenant still holds — a company with two accounts keeps its cache.
        $checks = $vatNumbers === [] ? 0 : $owner->table('vies_checks')
            ->where('tenant_id', $tenantId)
            ->whereIn('vat_number', $vatNumbers)
            ->whereNotExists(fn ($query) => $query->from('tax_determinations')->whereColumn('tax_determinations.vies_check_id', 'vies_checks.id'))
            ->whereNotIn('vat_number', $owner->table('tax_identities')
                ->where('tenant_id', $tenantId)
                ->where('customer_id', '!=', $customerId)
                ->pluck('value')
                ->map(fn (mixed $value): string => VatNumber::looksValid((string) $value) ? VatNumber::parse((string) $value)->value : (string) $value)
                ->all())
            ->delete();

        $usage = $subscriptions === [] ? 0 : $owner->table('usage_records')
            ->where('tenant_id', $tenantId)
            ->whereIn('subscription_id', $subscriptions)
            ->whereNotNull('billed_on_document_id')
            ->where('reference', 'not like', self::RETENTION.'%')
            ->update(['reference' => $owner->raw("'".self::RETENTION."-' || id")]);

        // subject_ref first — stable across an address change — with the
        // address fallback for a row from before it existed or a caller
        // that never set one. `lower(...)`: an address is not case-sensitive
        // in practice, and the two sources it is compared against were never
        // normalised against each other before being stored.
        $subjectRef = "customer:{$customerId}";

        $mail = $owner->table('mail_dispatches')
            ->where('tenant_id', $tenantId)
            ->where(function ($query) use ($subjectRef, $emails, $owner): void {
                $query->where('subject_ref', $subjectRef);

                if ($emails !== []) {
                    $query->orWhereIn($owner->raw('lower("to")'), $emails);
                }
            })
            ->delete();

        // `customer_ref` (M6 family-integration) in every event payload
        // already written about this customer — matched by the payload's OWN
        // `customer_id`, because `outbox_events` and `webhook_deliveries` have
        // no `customer_id` column to join on. `jsonb_exists`, not the `?`
        // operator: Laravel's PDO layer reads a bare `?` in raw SQL as a
        // bind-parameter placeholder, and this query supplies none. The
        // `!= '[forgotten]'` guard is what makes a second run report zero,
        // the same shape `audit_logs` and `subscription_events` already use
        // above — without it a rerun would rewrite the same rows and count
        // them again, though never to a different value.
        $outboxCustomerRef = $owner->table('outbox_events')
            ->where('tenant_id', $tenantId)
            ->whereRaw("payload->>'customer_id' = ?", [$customerId])
            ->whereRaw("jsonb_exists(payload, 'customer_ref')")
            ->whereRaw("payload->>'customer_ref' != ?", [self::FORGOTTEN])
            ->update(['payload' => $owner->raw("payload || jsonb_build_object('customer_ref', '".self::FORGOTTEN."')")]);

        // Every status — pending, delivered, dead-lettered — on purpose: a
        // dead letter sits until an operator resends it, and a pending row is
        // retried for the length of the ladder. Neither expires on its own.
        $deliveryCustomerRef = $owner->table('webhook_deliveries')
            ->where('tenant_id', $tenantId)
            ->whereRaw("payload->>'customer_id' = ?", [$customerId])
            ->whereRaw("jsonb_exists(payload, 'customer_ref')")
            ->whereRaw("payload->>'customer_ref' != ?", [self::FORGOTTEN])
            ->update(['payload' => $owner->raw("payload || jsonb_build_object('customer_ref', '".self::FORGOTTEN."')")]);

        $counts = [
            'events' => $events,
            'audit' => $audit,
            'snapshots' => $snapshots,
            'checks' => $checks,
            'usage' => $usage,
            'mail' => $mail,
            'outbox_customer_ref' => $outboxCustomerRef,
            'delivery_customer_ref' => $deliveryCustomerRef,
            'dunning_reasons' => $dunningReasons,
            'usage_reasons' => $usageReasons,
            'cancellation_feedback' => $cancellationFeedback,
        ];

        // In the same transaction: thinning append-only tables is exactly
        // the operation that has to leave a record of itself. Counts and ids,
        // nothing that names the person.
        $this->maintenance->record(
            connection: $connectionName,
            command: 'ventpay:forget-customer',
            target: 'customer_records',
            affected: array_sum($counts),
            actor: $this->actors->actor(),
            options: ['tenant_id' => $tenantId, 'customer_id' => $customerId] + $counts,
        );

        return $counts;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Billing\Domain\Documents\LineKind;
use App\Modules\Billing\Domain\Documents\NextInvoiceLine;
use App\Modules\Billing\Domain\Documents\NextInvoicePreview;
use App\Modules\Billing\Domain\Proration\ProrationLine;
use App\Modules\Catalog\Domain\Contracts\PriceResolver;
use App\Modules\Catalog\Domain\PriceRef;
use App\Modules\Metering\Domain\Contracts\UsageRecords;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Contracts\Trace;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\Period;
use App\Modules\Subscriptions\Domain\PeriodCalculator;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The billing run of specifikáció 10.1.
 *
 * Written to be killed. The run keeps its own ledger of what it has done —
 * one `billing_run_items` row per subscription — so a restart reads what is
 * left rather than starting over, and the unique index on
 * `(subscription_id, period_start)` makes "one document per period" a fact
 * about the database rather than a promise about the code's reading order.
 *
 * The order within a subscription matters and is the opposite of what it
 * looks like: the document is raised for the period that is *closing*, and
 * only then is the subscription rolled forward. Rolling first would leave the
 * closing period unreadable from the subscription, which is exactly the
 * shape that made proration answer about the wrong month.
 */
final class DatabaseBillingRun implements BillingRun
{
    /**
     * Rows per insert statement.
     *
     * Postgres binds at most 65 535 parameters per statement, and a run item
     * carries seven columns. A thousand leaves room for a column to be added
     * without anybody rediscovering the limit at three in the morning.
     */
    private const INSERT_CHUNK = 1_000;

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly Subscriptions $subscriptions,
        private readonly PriceResolver $prices,
        private readonly ProrationPlanner $proration,
        private readonly Currencies $currencies,
        private readonly Trace $trace,
        private readonly Tenants $tenantDirectory,
        private readonly AuditLog $audit,
        private readonly CurrentActor $actors,
        private readonly UsageRecords $usage,
        private readonly Outbox $outbox,
        private readonly DocumentTax $tax,
        private readonly PeriodCalculator $periods,
        private readonly TaxDeterminations $determinations,
    ) {}

    public function execute(Carbon $scheduledFor): int
    {
        $runId = $this->claimRun($scheduledFor);

        $this->enqueue($runId, $scheduledFor);

        $raised = 0;

        foreach ($this->pendingItems($runId) as $item) {
            try {
                if ($this->billOne($runId, (string) $item->subscription_id, $scheduledFor)) {
                    $raised++;
                }
            } catch (Throwable $e) {
                // One subscription's failure is one item's failure. Letting it
                // out would end the run, and every customer after this one in
                // the ordering would go uninvoiced for the month with nothing
                // but a stack trace to say so.
                $this->markItem($runId, (string) $item->subscription_id, 'failed', null, $e::class);

                Log::warning('ventPay billing run skipped one subscription.', [
                    'exception' => $e::class,
                    'trace_id' => $this->trace->id(),
                    'subscription_id' => (string) $item->subscription_id,
                ]);
            }
        }

        // Advance billing (HUMAN-QUEUE #119 (a)) AFTER the period ends above:
        // a period that closed has just been rolled, and the period it rolled
        // into is billed on this same pass rather than an hour later.
        //
        // Not run items. The selection is a frontier on the subscription, so
        // a restarted pass reads what is left without a list of its own — and
        // a run item per subscription per period start would be a second row
        // keyed by a customer for every row the period end already writes.
        if ($this->inAdvance()) {
            $moment = Date::now()->max($scheduledFor);

            foreach ($this->subscriptions->dueForAdvanceBilling($moment) as $subscriptionId) {
                try {
                    if ($this->billAhead($runId, $subscriptionId, $moment)) {
                        $raised++;
                    }
                } catch (Throwable $e) {
                    // The same boundary as above: one customer's failure must
                    // not leave the rest of the tenant unbilled. Selected again
                    // next hour — the frontier did not move.
                    Log::warning('ventPay advance billing skipped one subscription.', [
                        'exception' => $e::class,
                        'trace_id' => $this->trace->id(),
                        'subscription_id' => $subscriptionId,
                    ]);
                }
            }
        }

        $this->closeRun($runId);

        return $raised;
    }

    /**
     * Raises the running period's document at its start (HUMAN-QUEUE #119 (a)).
     *
     * The fee is the whole period at the plan in force when it began — the
     * same recurring line the period end would have raised — plus the
     * proration of changes made in the period before, which were made after
     * that period's own document was raised. Every change is billed once,
     * on the first document raised after it.
     *
     * The period end still closes and rolls it: it finds this document,
     * settles the frontier and moves on (`billOne()`, "document already
     * raised"). A metered price is left to the period end entirely.
     */
    private function billAhead(string $runId, string $subscriptionId, Carbon $moment): bool
    {
        return (bool) $this->database->connection()->transaction(function () use ($runId, $subscriptionId, $moment): bool {
            // Held, and asked again: two passes must not both see the period
            // as unbilled. The unique index stops the second document either
            // way; the lock is what stops the second one being attempted.
            $subscription = $this->subscriptions->lockAndFind($subscriptionId);
            $period = new Period($subscription->currentPeriodStart, $subscription->currentPeriodEnd);

            if ($subscription->state !== SubscriptionState::Active
                || $subscription->endedAt !== null
                || $period->start->greaterThan($moment)
                || ! $period->end->greaterThan($moment)
                || ($subscription->advanceBilledPeriodStart !== null
                    && ! $subscription->advanceBilledPeriodStart->lessThan($period->start))) {
                return false;
            }

            if ($this->subscriptions->hasScheduleDueBy($subscriptionId, $period->start)) {
                // A change scheduled for this boundary has not been applied
                // yet — the lifecycle sweep runs after this pass. Billing now
                // prices the period at the plan the customer is leaving, and
                // nothing afterwards corrects it: a change AT the period's
                // start prorates to nothing. Not marked, so the next pass
                // bills it on the new plan; a schedule the sweep gives up on
                // stops holding it.
                return false;
            }

            if ($this->opensOnUsagePrice($subscription, $period) || $this->documentExists($subscription->id, $period)) {
                // Metered: usage is only known at the end. Already raised: by
                // the period end of a pass that ran before this mode was on,
                // or by an operator. Either way nothing to raise now, and the
                // mark stops the hourly selection asking again.
                $this->subscriptions->billedInAdvance($subscriptionId, $period->start);

                return false;
            }

            $currency = $this->currencies->get($subscription->currency);
            $documentId = $this->raiseDocument(
                $runId,
                $subscription,
                $period,
                $this->advanceLines($subscription, $period),
                inAdvance: true,
            );

            $this->subscriptions->billedInAdvance($subscriptionId, $period->start);

            return $documentId !== null;
        });
    }

    private function inAdvance(): bool
    {
        return config('ventpay.billing.timing') === 'advance';
    }

    private function opensOnUsagePrice(SubscriptionRef $subscription, Period $period): bool
    {
        $phases = $this->subscriptions->phasesIn($subscription->id, $period->start, $period->end);

        if ($phases === []) {
            return false;
        }

        // Through the resolver with the phase's pin: a model question, but an
        // FX-derived phase has no price row in the subscription's currency to
        // ask the catalogue about (HUMAN-QUEUE #178 (e)).
        return $this->prices->resolve(
            $phases[0]->planVersionId,
            $subscription->currency,
            $subscription->billingInterval,
            $subscription->intervalCount,
            null,
            $phases[0]->fxPin,
        )->price->definition->model->isUsageBased();
    }

    /**
     * The whole period's fee, at the plan in force when the period began.
     *
     * Never shortened: nothing has been served yet, and a cancellation later
     * in the period does not take it back — that is a refund, and a refund is
     * a person's decision (ÁSZF), not the run's.
     *
     * @return list<array{kind: LineKind, quantity: int, unit: Money, amount: Money, period_start: Carbon, period_end: Carbon, tax_point_at: Carbon, plan_version_id: ?string, inclusive?: bool}>
     */
    private function advanceFeeLines(SubscriptionRef $subscription, Period $period): array
    {
        $phases = $this->subscriptions->phasesIn($subscription->id, $period->start, $period->end);

        if ($phases === []) {
            return [];
        }

        $opening = $phases[0];
        // Through the resolver, at the country the phase was pinned to (ADR
        // 0008): the same call the arrears line, the proration and the
        // preview make — one calculator.
        $price = $this->prices->resolve(
            $opening->planVersionId,
            $subscription->currency,
            $subscription->billingInterval,
            $subscription->intervalCount,
            $opening->priceCountry,
            $opening->fxPin,
        )->price;

        if ($price->amount === null) {
            return [];
        }

        return [[
            'kind' => LineKind::Subscription,
            'quantity' => $opening->quantity,
            'unit' => $price->amount,
            'amount' => $price->amount->times($opening->quantity),
            'period_start' => $period->start,
            'period_end' => $period->end,
            // The period's own start, as in arrears: the fee is for the
            // period, and the rate in force when it began applies.
            'tax_point_at' => $period->start,
            'plan_version_id' => $opening->planVersionId,
            'inclusive' => $price->taxBehavior->isInclusive(),
        ]];
    }

    /**
     * The proration of changes made in the period that just closed — unless a
     * document already carries it.
     *
     * Asked of the documents, not of the timing. A period billed in arrears
     * carries its own proration on its own document; a period billed in
     * advance cannot, because the changes came after it. Asking "is there a
     * proration line dated inside that period already" bills each change
     * exactly once whichever way the period was billed — including across a
     * switch between the two modes.
     *
     * @return list<array{kind: LineKind, quantity: int, unit: Money, amount: Money, period_start: Carbon, period_end: Carbon, tax_point_at: Carbon, plan_version_id: ?string, inclusive?: bool}>
     */
    private function carriedProrationLines(SubscriptionRef $subscription, ?Period $previous = null): array
    {
        if ($previous === null) {
            if ($subscription->previousPeriodStart === null) {
                return [];
            }

            $previous = new Period($subscription->previousPeriodStart, $subscription->currentPeriodStart);
        }

        if ($this->prorationBilledWithin($subscription->id, $previous)) {
            return [];
        }

        return $this->prorationRows($this->proration->forRecordedChange($subscription->id, $previous)->lines);
    }

    private function prorationBilledWithin(string $subscriptionId, Period $period): bool
    {
        return $this->table('billing_document_lines')
            ->join('billing_documents', 'billing_documents.id', '=', 'billing_document_lines.billing_document_id')
            ->where('billing_documents.subscription_id', $subscriptionId)
            // Voided ones count too: a change billed on a document that was
            // later withdrawn is a person's to re-bill, the same as the month
            // itself (the run never makes up a voided period on its own).
            ->whereIn('billing_document_lines.kind', [LineKind::ProrationCredit->value, LineKind::ProrationDebit->value])
            ->where('billing_document_lines.period_start', '>=', $period->start)
            ->where('billing_document_lines.period_start', '<', $period->end)
            ->exists();
    }

    /**
     * A period billed in advance that ends with nothing after it — cancelled,
     * or ending at the boundary — has no next document for its changes to be
     * carried to. Said out loud, once (the frontier settles right after), so
     * that a person raises the correction: a downgrade's credit is the
     * customer's money.
     */
    private function warnUnbilledProration(SubscriptionRef $subscription, Carbon $servedEnd): void
    {
        $full = new Period($subscription->currentPeriodStart, $subscription->currentPeriodEnd);

        if ($this->prorationBilledWithin($subscription->id, $full)) {
            return;
        }

        $result = $servedEnd->lessThan($full->end)
            ? $this->proration->forServedWindow($subscription->id, $full, $servedEnd)
            : $this->proration->forRecordedChange($subscription->id, $full);

        if ($result->lines === []) {
            return;
        }

        Log::warning('ventPay could not bill a proration: the period was billed in advance and no later period follows.', [
            'subscription_id' => $subscription->id,
            'period_start' => $full->start->toIso8601String(),
            'line_count' => count($result->lines),
            'net_minor' => array_sum(array_map(fn ($line): int => $line->amount->amountMinor, $result->lines)),
            'currency' => $subscription->currency,
        ]);
    }

    /**
     * Takes the run row for this scheduled moment, or joins the one that
     * exists.
     *
     * The scheduler is at-least-once — an overlapping cron, a restarted
     * worker — and two runs for the same hour are the same run. Joining
     * rather than refusing is what makes a restart a continuation.
     */
    private function claimRun(Carbon $scheduledFor): string
    {
        $existing = $this->table('billing_runs')->where('scheduled_for', $scheduledFor)->value('id');

        if ($existing !== null) {
            return (string) $existing;
        }

        $id = (string) Str::uuid();
        $now = Date::now();

        try {
            $this->table('billing_runs')->insert([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'scheduled_for' => $scheduledFor,
                'started_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another worker claimed the same hour between the read and the
            // write. It is the same run, so join it.
            return (string) $this->table('billing_runs')->where('scheduled_for', $scheduledFor)->value('id');
        }

        return $id;
    }

    /**
     * Writes down what this run is going to do, before it does any of it.
     *
     * The list is the run's memory. Deciding again on restart would pick up
     * subscriptions that have since rolled forward and miss ones that have
     * not — the same run would mean a different thing each time it was
     * resumed.
     */
    private function enqueue(string $runId, Carbon $scheduledFor): void
    {
        $due = $this->subscriptions->dueForBilling($scheduledFor);

        if ($due === []) {
            return;
        }

        $now = Date::now();
        $tenantId = $this->tenants->id();

        $rows = array_map(fn (string $subscriptionId): array => [
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'billing_run_id' => $runId,
            'subscription_id' => $subscriptionId,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ], $due);

        // In chunks, because Postgres takes at most 65 535 bound parameters
        // in one statement and each row here carries seven. A single insert
        // broke outright somewhere above nine thousand subscriptions — which
        // is a size a tenant reaches, and the run would not have started at
        // all. The nightly ten-thousand measurement is what found it.
        //
        // Ignoring conflicts rather than reading first: the unique index on
        // (billing_run_id, subscription_id) is what stops the same
        // subscription being queued twice, and a resumed run re-enqueues the
        // same list by design.
        foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
            $this->table('billing_run_items')->insertOrIgnore($chunk);
        }

        $this->table('billing_runs')->where('id', $runId)->update([
            'selected_count' => $this->table('billing_run_items')->where('billing_run_id', $runId)->count(),
            'updated_at' => $now,
        ]);
    }

    /**
     * @return iterable<object>
     */
    private function pendingItems(string $runId): iterable
    {
        return $this->table('billing_run_items')
            ->where('billing_run_id', $runId)
            ->whereIn('status', ['pending', 'failed'])
            ->orderBy('id')
            ->get();
    }

    private function billOne(string $runId, string $subscriptionId, Carbon $scheduledFor): bool
    {
        return (bool) $this->database->connection()->transaction(function () use (
            $runId, $subscriptionId, $scheduledFor
        ): bool {
            // Read with the row held: two runs on the same subscription would
            // otherwise both see a period that is closing and both roll it,
            // and the period they skipped would never be invoiced. Through the
            // contract, because the table is the Subscriptions module's — a
            // lock taken from here would be a boundary crossing that no import
            // check would notice.
            $subscription = $this->subscriptions->lockAndFind($subscriptionId);

            // The window actually served, which is the period's end unless the
            // subscription ended sooner — or stopped serving sooner.
            $servedEnd = $this->servedEndFor($subscription);

            if ($servedEnd->greaterThan($scheduledFor)) {
                // It moved on between the queue and here — another run, or a
                // customer's own change. Not an error; the work is done.
                $this->markItem($runId, $subscriptionId, 'skipped', skipReason: 'moved on');

                return false;
            }

            if ($subscription->billedThrough !== null
                && ! $subscription->billedThrough->lessThan($servedEnd)) {
                // Already settled this far. The frontier, not the state: an
                // ended subscription has to stay selectable until its last
                // served month is invoiced, and stop being selected the moment
                // it is.
                //
                // Redundant today — dueForBilling() applies the same
                // comparison, and removing this fails no test. It is here
                // because that one runs unlocked and this one runs with the
                // row held, which is the difference between "was true when we
                // chose the work" and "is true now".
                $this->markItem($runId, $subscriptionId, 'skipped', skipReason: 'already settled');

                return false;
            }

            if (! $servedEnd->greaterThan($subscription->currentPeriodStart)) {
                // Cancelled in the very first instant of a period: nothing was
                // served, so there is nothing to bill — and a document whose
                // window has no width is refused by the database, which would
                // have left the item failing for ever instead.
                //
                // The frontier, not the window — see settle(). `dueForBilling`
                // measures the frontier against the period's end, so carrying
                // a shortened window here would leave the row selectable for
                // ever.
                $this->subscriptions->billedThrough($subscriptionId, $subscription->servedThrough());
                $this->markItem($runId, $subscriptionId, 'skipped', skipReason: 'nothing served');

                return false;
            }

            $closing = new Period($subscription->currentPeriodStart, $servedEnd);

            if (! $this->owesForServedPeriod($subscription, $servedEnd)) {
                // `isBillable()`, not `hasDocumentForPeriod()`. The two answer
                // different questions and only one of them is this caller's:
                // "should a document be raised for this period" against "was
                // one raised for a period spent in this state", which is what
                // proration asks looking backwards. They differ on `past_due`,
                // and getting it wrong meant a customer whose card failed in
                // March was handed a second invoice in May while dunning was
                // still chasing the first.
                //
                // A cancelled subscription is the exception the rule needs: it
                // is terminal now, but it served the period under `active`,
                // and that month is real revenue.
                //
                // The period does not roll either. A subscription gets its
                // next period when the last one has been invoiced; rolling a
                // past_due one forward would leave a month nobody ever billed
                // and nobody could bill afterwards.
                //
                // A terminal subscription that is not owed for will never be
                // owed for: nothing more can happen to it. Carrying the
                // frontier stops it being selected every hour for the rest of
                // the tenant's life. A past_due one is not carried — it still
                // owes, and the run has to keep asking.
                if ($subscription->state->isTerminal()) {
                    $this->subscriptions->billedThrough($subscriptionId, $subscription->servedThrough());
                }

                $this->markItem(
                    $runId,
                    $subscriptionId,
                    'skipped',
                    skipReason: 'served under '.$subscription->state->value,
                );

                return false;
            }

            if ($this->documentExists($subscription->id, $closing)) {
                // Already raised — by an earlier run, or by one that died
                // after writing it. Read with the subscription's row locked,
                // so another run cannot be between its own check and its own
                // write while this one looks.
                //
                // Not a correctness guard: the unique index below already
                // makes a second document impossible, and removing this check
                // fails no test. What it buys is the difference between a
                // resumed run doing nothing and a resumed run raising and
                // rolling back one savepoint per already-billed subscription
                // — ten thousand exceptions on a nightly retry, which is
                // where the ten-minute budget goes.
                if ($subscription->state->isTerminal() || $subscription->cancelAtPeriodEnd) {
                    try {
                        $this->warnUnbilledProration($subscription, $servedEnd);
                    } catch (Throwable $e) {
                        // A diagnostic must never hold the period open: the
                        // frontier has to settle below whatever this says.
                        Log::warning('ventPay could not check a final period for unbilled proration.', [
                            'subscription_id' => $subscription->id,
                            'exception' => $e::class,
                        ]);
                    }
                }

                $this->settle($subscriptionId, $subscription, $servedEnd);
                $this->markItem($runId, $subscriptionId, 'skipped', skipReason: 'document already raised');

                return false;
            }

            // Every path, not only the one that raises a document. In
            // raiseDocument it was silent exactly where it matters: a metered
            // product's quiet month takes the "no usage to bill" branch, no
            // document is raised, and a late gauge reading for the closed
            // period sat there unbilled, unvoided and unannounced.
            $this->announceLateGaugeReadings($subscription, $closing);

            if ($this->nothingMeteredToBill($subscription, $closing)) {
                // A metered subscription that used nothing. There is no
                // document to raise — a zero line is refused by the schema and
                // would say something false anyway — but the period is over
                // and has to close.
                //
                // Checked AFTER "document already raised", so a resumed run
                // still reports the more precise reason — and so a period that
                // linesFor() would refuse outright keeps going down that path
                // rather than this one.
                //
                // Without this the run threw "nothing to bill", marked the
                // item failed, and never settled: the frontier stayed put, the
                // subscription was selected again every hour, and it failed
                // again, for ever. The customer got the period free and the
                // next invoice would have been for a window a month behind.
                // Measured, before the fix: two runs, two failed items, no
                // document, `billed_through` null.
                $this->settle($subscriptionId, $subscription, $servedEnd);
                $this->markItem($runId, $subscriptionId, 'skipped', skipReason: 'no usage to bill');

                return false;
            }

            $documentId = $this->raiseDocument($runId, $subscription, $closing);

            // Raised by somebody else between the check and the write: the
            // unique index doing its job, not work this run did. "done" with
            // no document is a line in the log that claims something that did
            // not happen.
            $this->markItem(
                $runId,
                $subscriptionId,
                $documentId === null ? 'skipped' : 'done',
                $documentId,
                skipReason: $documentId === null ? 'raised by another run' : null,
            );

            // Only after the document exists. Settled first, the closing
            // period would no longer be readable from the subscription, and a
            // run killed in between would leave a period nobody ever invoices.
            $this->settle($subscriptionId, $subscription, $servedEnd);

            return $documentId !== null;
        });
    }

    /**
     * Where the served window really ends.
     *
     * Normally the period's end, or the moment the subscription ended. The
     * exception is a subscription that ended *out of a pause*: the clock
     * stopped when it paused, and no resume is coming to finish the period, so
     * the days before the pause are all it ever served. Billing to the
     * cancellation would charge for the paused weeks; billing nothing — which
     * is what happened before — handed the customer every served day free, and
     * pausing before cancelling was a repeatable way to get a month for
     * nothing.
     */
    private function servedEndFor(SubscriptionRef $subscription): Carbon
    {
        $servedEnd = $subscription->servedThrough();

        if (! $subscription->state->isTerminal()) {
            return $servedEnd;
        }

        if ($this->subscriptions->stateWhenEnded($subscription->id) !== SubscriptionState::Paused) {
            return $servedEnd;
        }

        $left = $this->subscriptions->leftBillableStateAt($subscription->id);

        return $left !== null && $left->lessThan($servedEnd) ? $left : $servedEnd;
    }

    /**
     * Whether the period this subscription just served is owed for.
     *
     * `isBillable()` answers it for a living subscription. A cancelled one is
     * the case the predicate cannot answer: it is terminal now, and it served
     * the period under `active` — which is a month of real revenue, and the
     * one this run used to lose entirely.
     *
     * `incomplete_expired` is the other terminal state and served nothing: no
     * first payment ever arrived.
     */
    private function owesForServedPeriod(SubscriptionRef $subscription, Carbon $servedEnd): bool
    {
        if (! $subscription->state->isTerminal()) {
            if ($subscription->state->isBillable()) {
                return true;
            }

            // Not billable now — but when did it stop being? A subscription
            // paused a minute after its month closed served that whole month
            // under `active`, and owes for it in full. Asking only the current
            // state made the two indistinguishable, and pausing just after
            // every renewal handed the customer month after month for nothing:
            // three months of uninterrupted service, no document, no failed
            // item, nothing in a log.
            //
            // A pause that began *inside* the period is the genuinely open
            // question — which days were served — and is left alone
            // (HUMAN-QUEUE #18). This decides only the half that is not
            // ambiguous.
            $left = $this->subscriptions->leftBillableStateAt($subscription->id);

            return $left !== null && ! $left->lessThan($servedEnd);
        }

        // What it was doing while it served, not what it is now. Asking the
        // current state made every cancelled subscription billable — including
        // one cancelled during its free trial, which the hourly trial sweep
        // then invoiced for a fortnight nobody was ever going to be charged
        // for. Under-billing turned into over-billing, and that is the
        // customer's money going the wrong way.
        $ended = $this->subscriptions->stateWhenEnded($subscription->id);

        if ($ended?->isBillable() ?? false) {
            return true;
        }

        if ($ended !== SubscriptionState::Paused) {
            return false;
        }

        // Ended out of a pause. The days before the pause were served under a
        // billable state and are owed for; `servedEndFor()` has already cut
        // the window back to that moment. A subscription that paused out of
        // its trial never left a billable state inside this period, and owes
        // nothing.
        $left = $this->subscriptions->leftBillableStateAt($subscription->id);

        return $left !== null && $left->greaterThan($subscription->currentPeriodStart);
    }

    /**
     * Records the invoice, and moves the subscription on if it has anywhere to
     * go.
     *
     * Two different facts, which used to be one. `billed_through` says what
     * has been charged for; the period says what the customer is entitled to
     * next. Rolling the period was the only marker, so a subscription that was
     * not going to get another period — cancelled at the boundary, or ended
     * outright — could not be marked as billed at all: advancePeriod() refused
     * it, and refusing after the document was written took the document back
     * with it.
     *
     * The period is left alone for anything that is ending, which is also what
     * lets the cancellation sweep still find it at the boundary.
     */
    private function settle(string $subscriptionId, SubscriptionRef $subscription, Carbon $servedEnd): void
    {
        // The frontier, not the document's window. They differ for a
        // subscription that ended out of a pause: the document closes at the
        // pause, but `dueForBilling()` measures the frontier against the
        // period's end, so leaving it at the pause meant the comparison never
        // turned false. The row was queued and skipped every hour, for ever —
        // a `billing_run_items` row an hour, keyed by the subscription id of a
        // customer who has left and may ask to be forgotten.
        $this->subscriptions->billedThrough($subscriptionId, $subscription->servedThrough());

        if ($subscription->state->isTerminal() || $subscription->cancelAtPeriodEnd) {
            return;
        }

        $this->subscriptions->advancePeriod($subscriptionId);
    }

    /**
     * The figures a document for these lines carries: subtotal, the tax the
     * Tax module decided (or the reason it could not), and the total.
     *
     * ONE function for the document the run writes and for the next-invoice
     * preview an operator reads — a second calculation is how the two would
     * come to disagree by a forint.
     *
     * @param  list<array{kind: LineKind, quantity: int, unit: Money, amount: Money, period_start: Carbon, period_end: Carbon, tax_point_at: Carbon, plan_version_id: ?string, inclusive?: bool}>  $lines
     * @return array{0: Money, 1: AssessedTax, 2: Money}
     */
    private function priced(SubscriptionRef $subscription, array $lines, Period $closing, mixed $currency, Carbon $raisedAt, bool $preview = false): array
    {
        $subtotal = array_reduce(
            $lines,
            fn (Money $carry, array $line): Money => $carry->plus($line['amount']),
            Money::zero($currency),
        );

        // Asked of the Tax module, never decided here (HUMAN-QUEUE #73). Until
        // this, every document carried a hardcoded zero. An undecidable one
        // stays a draft with the reason on it — `finalize()` and the database
        // both refuse to issue it. NOTHING re-assesses it yet: that is #73
        // (2/2), which rewrites this draft's tax in place rather than raising
        // a new document — the period is settled below either way.
        //
        // Inside the subscription's lock, and that includes a VIES call for a
        // cross-border business customer. Accepted for now and said out loud:
        // the check is cached (`ventpay.tax.vies_cache_days`), so the slow
        // path is the first document of a VIES outage, not every month.
        $assessed = $this->tax->assess(
            $subscription->customerId,
            $subtotal,
            array_map(fn (array $line): array => [
                'amount' => $line['amount'],
                'tax_point_at' => $line['tax_point_at'],
                // A gross-priced line (M7.4) has its tax extracted, not added;
                // the same call for every line, whichever the price says.
                'inclusive' => $line['inclusive'] ?? false,
            ], $lines),
            $closing->end,
            // The row's own `created_at`: in advance, the day of supply.
            $raisedAt,
            // Same tree, same rates; a preview only answers from a VIES check
            // already on file instead of asking the service from a page load.
            withoutNetwork: $preview,
        );

        // The document's NET: the lines' nets once the tax is decided (a gross
        // line gives its tax up), the lines as listed while it is not. Net plus
        // the document's tax is what the customer pays, for a gross price too.
        $net = $assessed->subtotal($subtotal);
        $total = $net->plus($assessed->tax);

        return [$net, $assessed, $total];
    }

    /**
     * The lines of the document the period's END raises: the recurring fee (or
     * the metered usage) of the closing window, plus the proration of changes
     * no document carries yet.
     *
     * @return list<array{kind: LineKind, quantity: int, unit: Money, amount: Money, period_start: Carbon, period_end: Carbon, tax_point_at: Carbon, plan_version_id: ?string, inclusive?: bool}>
     */
    private function periodEndLines(SubscriptionRef $subscription, Period $closing, mixed $currency): array
    {
        return [
            ...$this->linesFor($subscription, $closing, $currency),
            ...$this->carriedProrationLines($subscription),
        ];
    }

    /**
     * The lines of the document raised at a period's START when billing in
     * advance: the whole period's fee, plus the proration carried from the
     * period before.
     *
     * @return list<array{kind: LineKind, quantity: int, unit: Money, amount: Money, period_start: Carbon, period_end: Carbon, tax_point_at: Carbon, plan_version_id: ?string, inclusive?: bool}>
     */
    private function advanceLines(SubscriptionRef $subscription, Period $period, ?Period $previous = null): array
    {
        return [...$this->advanceFeeLines($subscription, $period), ...$this->carriedProrationLines($subscription, $previous)];
    }

    /**
     * What the next run will raise for this subscription — computed by the
     * run's OWN line builders and tax step, writing nothing.
     *
     * Four cases, mirroring what `execute()` does:
     *  - billing in advance and the running period's fee is not yet billed:
     *    that fee is the next document (`billAhead()`);
     *  - billing in advance and it is billed: the document at the period's
     *    end is the NEXT period's fee, which has no phase of its own yet — the
     *    plan in force at the boundary prices it (`billAhead()` after the
     *    roll);
     *  - billing in arrears, or a metered price: the closing window's document
     *    at the period's end (`billOne()`);
     *  - nothing is owed: null.
     */
    public function previewNext(string $subscriptionId): ?NextInvoicePreview
    {
        try {
            $subscription = $this->subscriptions->find($subscriptionId);
        } catch (InvalidArgumentException) {
            return null;
        }

        if ($subscription->endedAt !== null && ! $subscription->state->isBillable()) {
            return null;
        }

        $currency = $this->currencies->get($subscription->currency);
        $current = new Period($subscription->currentPeriodStart, $subscription->currentPeriodEnd);
        $now = Date::now();

        if ($this->inAdvance() && $subscription->state === SubscriptionState::Active && $subscription->endedAt === null
            && ! $this->opensOnUsagePrice($subscription, $current)) {
            $billedAhead = $subscription->advanceBilledPeriodStart !== null
                && ! $subscription->advanceBilledPeriodStart->lessThan($current->start);

            if (! $billedAhead && ! $this->documentExists($subscription->id, $current)) {
                return $this->previewOf($subscription, $current, $this->advanceLines($subscription, $current), $currency, true, $now->max($current->start));
            }

            if ($subscription->cancelAtPeriodEnd) {
                return null;
            }

            $next = $this->periods->following(
                $current,
                $subscription->anchorAt,
                $subscription->billingInterval,
                $subscription->intervalCount,
                $this->tenantDirectory->timezone(),
            );

            return $this->previewOf($subscription, $next, $this->advanceLines($subscription, $next, $current), $currency, true, $current->end);
        }

        $servedEnd = $this->servedEndFor($subscription);

        if (! $servedEnd->greaterThan($subscription->currentPeriodStart)
            || ! $this->owesForServedPeriod($subscription, $servedEnd)
            || $this->documentExists($subscription->id, $current)
            || $this->nothingMeteredToBill($subscription, new Period($subscription->currentPeriodStart, $servedEnd))) {
            return null;
        }

        $closing = new Period($subscription->currentPeriodStart, $servedEnd);

        return $this->previewOf($subscription, $closing, $this->periodEndLines($subscription, $closing, $currency), $currency, false, $servedEnd);
    }

    /**
     * @param  list<array{kind: LineKind, quantity: int, unit: Money, amount: Money, period_start: Carbon, period_end: Carbon, tax_point_at: Carbon, plan_version_id: ?string, inclusive?: bool}>  $lines
     */
    private function previewOf(SubscriptionRef $subscription, Period $period, array $lines, mixed $currency, bool $inAdvance, Carbon $raisedAt): ?NextInvoicePreview
    {
        if ($lines === []) {
            return null;
        }

        [$subtotal, $assessed, $total] = $this->priced($subscription, $lines, $period, $currency, $raisedAt, preview: true);

        return new NextInvoicePreview(
            subscriptionId: $subscription->id,
            periodStart: $period->start,
            periodEnd: $period->end,
            inAdvance: $inAdvance,
            raisedAt: $raisedAt,
            subtotal: $subtotal,
            tax: $assessed->tax,
            total: $total,
            taxReviewReason: $assessed->reviewReason,
            // Each line as the document will state it: its NET, and the tax in it.
            lines: array_map(fn (array $line, int $number): NextInvoiceLine => new NextInvoiceLine(
                kind: $line['kind'],
                quantity: $line['quantity'],
                amount: $assessed->lineNet($number, $line['amount']),
                periodStart: $line['period_start'],
                periodEnd: $line['period_end'],
                tax: Money::of($assessed->lineTax($number), $line['amount']->currency),
            ), $lines, array_keys($lines)),
        );
    }

    /**
     * @param  list<array{kind: LineKind, quantity: int, unit: Money, amount: Money, period_start: Carbon, period_end: Carbon, tax_point_at: Carbon, plan_version_id: ?string, inclusive?: bool, meter_key?: string, usage_record_ids?: list<string>}>|null  $lines  null: the closing period's own lines
     */
    private function raiseDocument(string $runId, SubscriptionRef $subscription, Period $closing, ?array $lines = null, bool $inAdvance = false): ?string
    {
        if ($this->database->connection()->transactionLevel() === 0) {
            // The document and the mark that says which usage it billed have
            // to commit together. Separately, a run dying between them leaves
            // a document that exists while the usage still looks unbilled —
            // and the next run charges for it a second time. `billOne()` wraps
            // this today; said out loud so a refactor that unwraps it fails
            // here rather than on somebody's invoice.
            throw new RuntimeException('A billing document must be raised inside a transaction.');
        }

        $currency = $this->currencies->get($subscription->currency);
        $id = (string) Str::uuid();
        $now = Date::now();

        // Whatever the mode, the period before's changes ride along if no
        // document carries them yet: a period billed in advance cannot carry
        // its own, and the mode may have changed since — advance to arrears
        // lost them silently otherwise. Deduplicated on the documents, so a
        // period billed in arrears (which carries its own) adds nothing.
        $lines ??= $this->periodEndLines($subscription, $closing, $currency);

        if ($lines === []) {
            // No phase in the period, or a plan with no periodic amount. A
            // zero-forint document would be raised, finalised and then handed
            // to a payment attempt — better a failed item somebody can see
            // than an invoice for nothing.
            throw new RuntimeException(
                "Subscription {$subscription->id} has nothing to bill for the period starting "
                .$closing->start->toIso8601String().'.'
            );
        }

        [$subtotal, $assessed, $total] = $this->priced($subscription, $lines, $closing, $currency, $now);

        try {
            // Inside a savepoint. The unique index is the backstop for
            // anything that did not take the subscription's lock, and in
            // Postgres a violation poisons the whole transaction — so the
            // backstop firing would take the run item's bookkeeping with it,
            // and the run would lose track of what it had done.
            $this->database->connection()->transaction(function () use ($id, $runId, $subscription, $closing, $currency, $subtotal, $assessed, $total, $now): void {
                $this->table('billing_documents')->insert([
                    'id' => $id,
                    'tenant_id' => $this->tenants->id(),
                    'subscription_id' => $subscription->id,
                    'customer_id' => $subscription->customerId,
                    'billing_run_id' => $runId,
                    'status' => DocumentStatus::Draft->value,
                    'currency' => $currency->code,
                    'period_start' => $closing->start,
                    'period_end' => $closing->end,
                    'subtotal_minor' => $subtotal->amountMinor,
                    'discount_minor' => 0,
                    'tax_minor' => $assessed->tax->amountMinor,
                    'total_minor' => $total->amountMinor,
                    'tax_review_reason' => $assessed->reviewReason,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // Somebody else raised it for this period. That is the guarantee
            // working, not a failure: the index is what makes "one document
            // per period" true when two runs read the same absence.
            return null;
        }

        foreach ($lines as $number => $line) {
            $net = $assessed->lineNet($number, $line['amount']);
            // A gross-priced line (M7.4) keeps its listed gross beside the net;
            // once the tax is decided its net is no longer unit x quantity, so
            // it is stated as one unit at the net (the table refuses otherwise).
            // A parked line (no decision yet) is still its gross, which IS unit x quantity.
            $grossPriced = (bool) ($line['inclusive'] ?? false);
            $restated = $grossPriced && $assessed->decision !== null;

            $this->table('billing_document_lines')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'billing_document_id' => $id,
                'line_number' => $number + 1,
                'kind' => $line['kind']->value,
                'quantity' => $restated ? 1 : $line['quantity'],
                'unit_amount_minor' => $restated ? $net->amountMinor : $line['unit']->amountMinor,
                'amount_minor' => $net->amountMinor,
                'gross_amount_minor' => $grossPriced ? $line['amount']->amountMinor : null,
                'currency' => $currency->code,
                'tax_rate_id' => $assessed->decision?->taxRateId,
                'tax_amount_minor' => $assessed->lineTax($number),
                'period_start' => $line['period_start'],
                'period_end' => $line['period_end'],
                'tax_point_at' => $line['tax_point_at'],
                'plan_version_id' => $line['plan_version_id'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // What this document billed is now billed, by row id. Inside the
        // caller's transaction — `billOne()` wraps the whole of this, and the
        // savepoint above is only a savepoint — so a run that dies between the
        // document and the mark takes both back. Were they ever to commit
        // separately, the document would exist while the usage still looked
        // unbilled, and the next run would charge for it a second time.
        $this->usage->markBilled($this->billedUsageIdsOf($lines), $id);

        if ($assessed->decision !== null) {
            // After the lines, in the same transaction: the determination is
            // the document's tax evidence, and a document without one cannot
            // be issued (the invoicer refuses it) — committing them apart
            // would leave exactly that.
            $this->determinations->record($id, $assessed->decision);
        }

        // Every domain write goes into the audit (venture-platform rules).
        // A billing document coming into existence is the most domain-ish
        // write in this packet, and `billing_run_items` is an operational log
        // — it says what the run did, not what happened to a customer's money.
        // One row per document a night is a cost worth paying for being able
        // to answer "where did this amount come from" a year later.
        $this->audit->record(
            action: 'billing_document.raised',
            resourceType: 'billing_document',
            resourceId: $id,
            actor: $this->actors->actor(),
            changes: [
                'subscription_id' => $subscription->id,
                'billing_run_id' => $runId,
                'period_start' => $closing->start->toIso8601String(),
                'period_end' => $closing->end->toIso8601String(),
                'total_minor' => $total->amountMinor,
                'tax_minor' => $assessed->tax->amountMinor,
                'tax_review_reason' => $assessed->reviewReason,
                'currency' => $currency->code,
                'line_count' => count($lines),
                // Where this leaves the subscription's settled-up-to mark.
                // Without it, a document later voided leaves no trace of how
                // the frontier moved, and "what is still owed" becomes a
                // question nobody can answer from the record. An advance
                // document moves a different mark — the period end still
                // settles this one.
                ...($inAdvance
                    ? ['billed_in_advance_from' => $closing->start->toIso8601String()]
                    : ['billed_through' => $closing->end->toIso8601String()]),
            ],
        );

        return $id;
    }

    /**
     * The usage rows this document's lines were made of.
     *
     * @param  list<array{kind: LineKind, quantity: int, unit: Money, amount: Money, period_start: Carbon, period_end: Carbon, tax_point_at: Carbon, plan_version_id: ?string, inclusive?: bool, meter_key?: string, usage_record_ids?: list<string>}>  $lines
     * @return list<string>
     */
    private function billedUsageIdsOf(array $lines): array
    {
        $ids = [];

        foreach ($lines as $line) {
            if ($line['kind'] === LineKind::Usage) {
                foreach ($line['usage_record_ids'] ?? [] as $id) {
                    $ids[] = $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Gauge readings that belong to a period already invoiced.
     *
     * Not billed — a May peak on a June document would say something false
     * about June — and not discarded: somebody has to decide whether the
     * earlier document needs a credit note.
     *
     * ONCE per reading. The row is never marked billed and nothing else
     * settles it, so `lateGaugeReadingsFor()` returns it on every future run —
     * an alarm that repeats monthly for ever stops being an alarm after the
     * second month. `recordOnce` keyed on the record is what makes it one
     * message about one fact.
     */
    private function announceLateGaugeReadings(SubscriptionRef $subscription, Period $closing): void
    {
        foreach ($this->usage->lateGaugeReadingsFor($subscription->id, $closing->start) as $late) {
            $this->outbox->recordOnce(
                new OutboxEvent('usage.late_for_closed_period', [
                    'subscription_id' => $subscription->id,
                    'usage_record_id' => $late->id,
                    'meter_key' => $late->meterKey,
                    'quantity' => $late->quantity,
                    'occurred_at' => $late->occurredAt->toIso8601String(),
                ]),
                dedupeKey: 'usage-late:'.$late->id,
            );
        }
    }

    /**
     * Whether this period has nothing to bill BECAUSE nothing was used.
     *
     * The difference that matters is between "no lines because the plan is
     * metered and the customer used nothing" — normal, and the period still
     * closes — and "no lines because something is wrong", which has to stay
     * loud. Collapsing the two is how a legitimate quiet month became a
     * subscription that could never be invoiced again.
     */
    private function nothingMeteredToBill(SubscriptionRef $subscription, Period $closing): bool
    {
        $phases = $this->subscriptions->phasesIn($subscription->id, $closing->start, $closing->end);

        if ($phases === []) {
            return false;
        }

        $price = $this->prices->resolve(
            $phases[0]->planVersionId,
            $subscription->currency,
            $subscription->billingInterval,
            $subscription->intervalCount,
            null,
            $phases[0]->fxPin,
        )->price;

        if (! $price->definition->model->isUsageBased()) {
            return false;
        }

        // And nothing else on the period either: a proration line from a plan
        // change is still a charge, and a period carrying one is not quiet.
        return $this->linesFor($subscription, $closing, $this->currencies->get($subscription->currency)) === [];
    }

    /**
     * The measured lines for a metered price.
     *
     * No usage, no line. A zero-quantity line would be refused by the schema
     * and would say something false anyway: the customer used nothing, which
     * is not the same as having been charged nothing for something.
     *
     * What is billed is what is UNBILLED, not what falls in a date range. A
     * report can arrive after its own period was invoiced — the reporter had
     * an outage, the batch was late — and a range query would bill it twice or
     * never depending on which end somebody wrote.
     *
     * @return list<array{kind: LineKind, quantity: int, unit: Money, amount: Money, period_start: Carbon, period_end: Carbon, tax_point_at: Carbon, plan_version_id: ?string, inclusive?: bool, meter_key?: string, usage_record_ids?: list<string>}>
     */
    private function usageLines(SubscriptionRef $subscription, PriceRef $price, Period $closing): array
    {
        $meterKey = $price->definition->meterKey;

        if ($meterKey === null || $price->amount === null) {
            return [];
        }

        // Up to the end of the window being closed, and no further. A run
        // never fires exactly on the boundary, so without the bound every
        // metered invoice would carry a slice of the NEXT period — labelled
        // with this period's dates and a tax point earlier than the usage it
        // charges for. What arrived late for an already-invoiced period still
        // comes through: the lower end is not a date, it is "not yet billed".
        // Both ends of the window. The lower one binds only the non-additive
        // meters — a `sum` that arrives late is merely delayed and its total
        // still comes out right, while a late `max` rolled forward becomes
        // this month's peak, which this month never had.
        $unbilled = $this->usage->unbilledFor($subscription->id, $closing->start, $closing->end)[$meterKey] ?? null;

        if ($unbilled === null || $unbilled['quantity'] <= 0) {
            // The zero arm is unreachable: every record carries a positive
            // quantity by CHECK, so a meter with any rows has a positive sum,
            // max or last. It is a guard rail, not a case — and saying so
            // stops the next reader looking for the test that covers it.
            return [];
        }

        return [[
            'kind' => LineKind::Usage,
            'quantity' => $unbilled['quantity'],
            'unit' => $price->amount,
            'amount' => $price->amount->times($unbilled['quantity']),
            'period_start' => $closing->start,
            'period_end' => $closing->end,
            // The END of the period, not its start. A metered charge is for
            // what happened during it, and the supply is complete when the
            // period is — unlike a subscription fee, which is for the period
            // itself and takes the rate in force when it began.
            'tax_point_at' => $closing->end,
            'plan_version_id' => null,
            'inclusive' => $price->taxBehavior->isInclusive(),
            // The exact rows this line was made of, carried so the mark can
            // name them. Marking by predicate instead would also catch
            // whatever committed between the read and the mark — rows stamped
            // with a document whose lines do not include them.
            'meter_key' => $meterKey,
            'usage_record_ids' => $unbilled['record_ids'],
        ]];
    }

    /**
     * The period's lines: the recurring fee, then what the changes in it did
     * to that fee.
     *
     * PURE READ, and it has to stay one: `nothingMeteredToBill()` calls this
     * as well, so a period with nothing to bill builds its lines twice. Today
     * every path underneath only reads. The day a discount arrives with a
     * redemption counter, or an exchange rate is pinned while building a line,
     * that side effect happens twice — and the second time is invisible.
     *
     * The recurring line is priced at the plan the period *started* on, and
     * the proration lines adjust it — the model M1.3 pinned in a test, because
     * taking the recurring line from today's plan instead would count every
     * change twice.
     *
     * @return list<array{kind: LineKind, quantity: int, unit: Money, amount: Money, period_start: Carbon, period_end: Carbon, tax_point_at: Carbon, plan_version_id: ?string, inclusive?: bool, meter_key?: string, usage_record_ids?: list<string>}>
     */
    private function linesFor(SubscriptionRef $subscription, Period $closing, mixed $currency): array
    {
        $full = new Period($subscription->currentPeriodStart, $subscription->currentPeriodEnd);
        $shortened = $closing->end->lessThan($full->end);

        $phases = $this->subscriptions->phasesIn($subscription->id, $closing->start, $closing->end);
        $opening = $phases === [] ? null : $phases[0];

        $lines = [];

        if ($opening !== null) {
            $price = $this->prices->resolve(
                $opening->planVersionId,
                $subscription->currency,
                $subscription->billingInterval,
                $subscription->intervalCount,
                $opening->priceCountry,
                $opening->fxPin,
            )->price;

            if ($price->definition->model->isUsageBased()) {
                // A metered price's quantity is the MEASUREMENT, never the
                // seat count. Multiplying the unit by the seats was the
                // previous behaviour, and it invoiced a customer who made ten
                // thousand calls for one unit — silently, because the line
                // looked perfectly well formed.
                foreach ($this->usageLines($subscription, $price, $closing) as $usageLine) {
                    $lines[] = $usageLine;
                }
            } elseif ($price->amount !== null) {
                $whole = $price->amount->times($opening->quantity);
                $amount = $shortened ? $this->servedPart($whole, $full, $closing) : $whole;

                $lines[] = [
                    'kind' => LineKind::Subscription,
                    // One seat's worth times the seats, unless the window was
                    // cut short — then the unit price is what was served, and
                    // the seats are already inside it. A line whose amount is
                    // not its unit times its quantity is one the invoicer
                    // would re-price by its own arithmetic, and the database
                    // refuses it.
                    'quantity' => $shortened ? 1 : $opening->quantity,
                    'unit' => $shortened ? $amount : $price->amount,
                    'amount' => $amount,
                    'period_start' => $closing->start,
                    'period_end' => $closing->end,
                    // The period's own start: the fee is for the period, and
                    // the rate that applies is the one in force when it began.
                    'tax_point_at' => $closing->start,
                    'plan_version_id' => $opening->planVersionId,
                    'inclusive' => $price->taxBehavior->isInclusive(),
                ];
            }
        }

        // A window cut short — an immediate cancellation — with changes inside
        // it: each change is prorated to the day the service ended, a day
        // priced from the whole period (owner decision, HUMAN-QUEUE #20). The
        // recurring line above is the opening plan's served part, so the two
        // together are what each plan was in force for.
        $proration = $shortened
            ? $this->proration->forServedWindow($subscription->id, $full, $closing->end)
            : $this->proration->forRecordedChange($subscription->id, $full);

        foreach ($this->prorationRows($proration->lines) as $row) {
            $lines[] = $row;
        }

        return $lines;
    }

    /**
     * Proration lines as document rows.
     *
     * @param  list<ProrationLine>  $lines
     * @return list<array{kind: LineKind, quantity: int, unit: Money, amount: Money, period_start: Carbon, period_end: Carbon, tax_point_at: Carbon, plan_version_id: ?string, inclusive?: bool}>
     */
    private function prorationRows(array $lines): array
    {
        return array_map(fn (ProrationLine $line): array => [
            'kind' => LineKind::fromProration($line->kind),
            // One, and the unit is the whole amount. The proration is
            // already multiplied by the seats and then cut to the days
            // left, so there is no unit price left in it that times the
            // seat count gives the amount — and a line claiming otherwise
            // is one the invoicer would re-price by its own arithmetic.
            // The seat count for the period lives on the phase, and how a
            // fiscal document should present it is the invoicer's format
            // question (BACKLOG).
            'quantity' => 1,
            'unit' => $line->amount,
            'amount' => $line->amount,
            'period_start' => $line->periodStart,
            'period_end' => $line->periodEnd,
            // Carried from the proration, not recomputed: the credit's
            // tax point is the original transaction's and the charge's is
            // the day of the change, and that difference is the point.
            'tax_point_at' => $line->taxPointAt,
            'plan_version_id' => $line->planVersionId,
            'inclusive' => $line->taxBehavior->isInclusive(),
        ], $lines);
    }

    private function documentExists(string $subscriptionId, Period $closing): bool
    {
        return $this->table('billing_documents')
            ->where('subscription_id', $subscriptionId)
            ->where('period_start', $closing->start)
            // A voided one is a record of something withdrawn, not a claim on
            // the month.
            //
            // Held forward for M5 rather than doing anything today: the
            // frontier guard above returns first, so this condition's true
            // branch is unreachable from the run, and removing it fails no
            // test. It is here so that the admin path which composes the
            // corrected invoice does not have to remember the run's side of
            // the rule as well.
            ->where('status', '!=', DocumentStatus::Void->value)
            ->exists();
    }

    /**
     * The part of a period's fee that was actually served.
     *
     * Through allocate(), so the served and unserved parts add back up to the
     * whole to the minor unit — the same largest-remainder split proration
     * uses, for the same reason: two halves of a fee that do not sum to it are
     * money invented or lost, and forint amounts have no decimals to hide it
     * in.
     */
    private function servedPart(Money $whole, Period $full, Period $served): Money
    {
        // Calendar days in the tenant's zone, the same as proration counts
        // them: a clock change must not move what a day of service costs.
        $timezone = $this->tenantDirectory->timezone();

        $total = $full->days($timezone);
        // At least a day for the recurring line: a service that began and
        // ended on one day was a day of service. The proration has no such
        // floor on purpose — a change on the day the service ended moved
        // nothing that was served.
        $used = max(1, $served->days($timezone));

        return $whole->allocate([$used, $total - $used])[0];
    }

    private function markItem(
        string $runId,
        string $subscriptionId,
        string $status,
        ?string $documentId = null,
        ?string $error = null,
        ?string $skipReason = null,
    ): void {
        $this->table('billing_run_items')
            ->where('billing_run_id', $runId)
            ->where('subscription_id', $subscriptionId)
            // Not over a finished one. Two workers on the same run would
            // otherwise let the second write `skipped` with no document over
            // the first's `done` — the money is untouched either way, but the
            // run's own log would then say something that did not happen, and
            // that log is what an operator reads six months later.
            ->whereIn('status', ['pending', 'failed'])
            ->update([
                'status' => $status,
                'billing_document_id' => $documentId,
                'skip_reason' => $skipReason === null ? null : Str::limit($skipReason, 60, ''),
                // Truncated: a class name longer than the column would make
                // the failure handler itself throw, outside the transaction —
                // killing the whole run, which is the one thing the catch
                // around it exists to prevent.
                'last_error' => $error === null ? null : Str::limit($error, 120, ''),
                'updated_at' => Date::now(),
            ]);
    }

    private function closeRun(string $runId): void
    {
        $items = $this->table('billing_run_items')->where('billing_run_id', $runId);

        $this->table('billing_runs')->where('id', $runId)->update([
            'processed_count' => (clone $items)->whereIn('status', ['done', 'skipped'])->count(),
            'failed_count' => (clone $items)->where('status', 'failed')->count(),
            'finished_at' => Date::now(),
            'updated_at' => Date::now(),
        ]);
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}

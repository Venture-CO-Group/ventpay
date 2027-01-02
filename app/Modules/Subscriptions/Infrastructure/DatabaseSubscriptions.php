<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Infrastructure;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\PriceResolver;
use App\Modules\Catalog\Domain\FxPricePin;
use App\Modules\Catalog\Domain\PriceNotAvailable;
use App\Modules\Catalog\Domain\PriceRef;
use App\Modules\Catalog\Domain\Pricing\NotProratableByDay;
use App\Modules\Catalog\Domain\Pricing\SeatQuantity;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Contracts\Trace;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Subscriptions\Domain\ChangeReason;
use App\Modules\Subscriptions\Domain\ConcurrentPeriodAdvance;
use App\Modules\Subscriptions\Domain\ConcurrentScheduleApply;
use App\Modules\Subscriptions\Domain\ConcurrentStateChange;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\ForbiddenTransition;
use App\Modules\Subscriptions\Domain\Period;
use App\Modules\Subscriptions\Domain\PeriodCalculator;
use App\Modules\Subscriptions\Domain\PeriodNotCurrent;
use App\Modules\Subscriptions\Domain\PlanOfAnotherProduct;
use App\Modules\Subscriptions\Domain\SubscriptionPaused;
use App\Modules\Subscriptions\Domain\SubscriptionPhaseRef;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use App\Modules\Subscriptions\Domain\SubscriptionStateMachine;
use App\Modules\Tax\Domain\ConfirmedCustomerCountry;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The lifecycle, on PostgreSQL.
 *
 * Every transition is one transaction: the state, the event row and the
 * outbox entry go together or not at all. Any other arrangement has a moment
 * where a subscription is active and nothing records why — or where a family
 * application has been told about a change that then rolled back.
 */
final class DatabaseSubscriptions implements Subscriptions
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly PeriodCalculator $periods,
        private readonly SubscriptionStateMachine $machine,
        private readonly AuditLog $audit,
        private readonly CurrentActor $actors,
        private readonly Outbox $outbox,
        private readonly Catalogue $catalogue,
        private readonly Trace $trace,
        private readonly Tenants $tenantDirectory,
        private readonly Customers $customers,
        private readonly ConfirmedCustomerCountry $countries,
        private readonly PriceResolver $prices,
    ) {}

    public function create(
        string $customerId,
        string $planVersionId,
        string $currency,
        string $interval = 'month',
        int $intervalCount = 1,
        ?int $trialDays = null,
        int $quantity = 1,
    ): SubscriptionRef {
        if ($trialDays !== null && $trialDays < 1) {
            throw new InvalidArgumentException('A trial lasts at least a day, or there is no trial.');
        }

        if ($quantity < 1) {
            // A subscription to nothing bills nothing, and nobody meant to
            // create one.
            throw new InvalidArgumentException('A subscription needs a quantity of at least one.');
        }

        // Through the catalogue's own contract: reading its tables here would
        // cross a module boundary, and a query without the interval would pick
        // between a monthly and a yearly price at random.
        //
        // A currency the plan has no price in is the resolver's question (the
        // tenant's FX fallback, HUMAN-QUEUE #178 (e)): its answer is pinned on
        // the first phase below, so no later resolution asks a rate again.
        [$price, $fxPin] = $this->priceForPhase($planVersionId, $currency, $interval, $intervalCount);
        // Pinned on the first phase (ADR 0008 6.): the country the customer is
        // CONFIRMED in right now, or null. Asked before the transaction — it
        // reads other modules, and nothing here depends on it being atomic.
        $priceCountry = $this->countries->for($customerId);
        $now = Date::now();
        $timezone = $this->timezone();

        $period = $this->periods->next($now, $interval, $intervalCount, $timezone);

        // A trial is a state, not a discount: the customer has full
        // entitlement and owes nothing until it ends.
        $state = $trialDays === null ? SubscriptionState::Incomplete : SubscriptionState::Trialing;
        $id = (string) Str::uuid();

        $this->database->connection()->transaction(function () use (
            $id, $customerId, $planVersionId, $currency, $price, $period, $state,
            $trialDays, $quantity, $now, $interval, $intervalCount, $timezone, $priceCountry, $fxPin
        ): void {
            // Inside the transaction, under the customer's share lock: a
            // subscription for somebody forgotten would be invoiced next month
            // to a name that no longer exists (M6.6a).
            $this->customers->assertWritable($customerId);

            $this->table('subscriptions')->insert([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'customer_id' => $customerId,
                'plan_version_id' => $planVersionId,
                'state' => $state->value,
                'currency' => $currency,
                'billing_interval' => $interval,
                'interval_count' => $intervalCount,
                'anchor_at' => $period->start,
                // Nothing has closed yet, said out loud rather than left to
                // the column default: every write that moves the period start
                // says which window it left behind, and a new subscription
                // leaves none. A contract test holds the rule.
                'previous_period_start' => null,
                'current_period_start' => $period->start,
                'current_period_end' => $period->end,
                // Through the calculator, in the tenant's zone: this is the
                // billing anchor now, and a trial that spans a clock change
                // would otherwise move the customer's billing time of day.
                'trial_end' => $trialDays === null
                    ? null
                    : $this->periods->next($now, 'day', $trialDays, $timezone)->end,
                'cancel_at_period_end' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->table('subscription_items')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'subscription_id' => $id,
                'price_id' => $price->id,
                'quantity' => $quantity,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->table('subscription_phases')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'subscription_id' => $id,
                'plan_version_id' => $planVersionId,
                'quantity' => $quantity,
                'started_at' => $period->start,
                // Whether this phase's period is being invoiced, decided now.
                // Reading the subscription's state later would let a card
                // failing next week erase proration that was already earned.
                // The subscription is being written in this same statement,
                // so the question is asked of the values going in: a trial's
                // first phase begins before the trial ends, and that is the
                // one period nobody is invoiced for.
                'prorates' => $trialDays === null,
                'price_country' => $priceCountry,
                ...$this->fxPinColumns($fxPin),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->recordEvent($id, null, $state, 'subscription created', null, ChangeReason::System);

            $this->outbox->record(new OutboxEvent('subscription.created', [
                'subscription_id' => $id,
                'customer_id' => $customerId,
                'plan_version_id' => $planVersionId,
                'state' => $state->value,
                'currency' => $currency,
            ]));

            $this->audit->record(
                action: 'subscription.created',
                resourceType: 'subscription',
                resourceId: $id,
                actor: $this->actors->actor(),
                changes: ['plan_version_id' => $planVersionId, 'currency' => $currency, 'trial_days' => $trialDays, ...$this->fxPinAudit($fxPin)],
            );
        });

        return $this->find($id);
    }

    public function find(string $subscriptionId): SubscriptionRef
    {
        return $this->toRef($this->row($subscriptionId));
    }

    public function forCustomer(string $customerId): array
    {
        /** @var list<SubscriptionRef> $refs */
        $refs = $this->table('subscriptions')
            ->where('customer_id', $customerId)
            // Ordered so the answer does not depend on the planner: two
            // subscriptions that grant the same access are told apart by the
            // caller, and it should see them in the same sequence every time.
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (object $row): SubscriptionRef => $this->toRef($row))
            ->all();

        return $refs;
    }

    public function quantityOf(string $subscriptionId): int
    {
        $this->row($subscriptionId);

        return $this->currentQuantity($subscriptionId);
    }

    public function quantitiesOf(array $subscriptionIds): array
    {
        if ($subscriptionIds === []) {
            return [];
        }

        $open = $this->table('subscription_phases')
            ->whereIn('subscription_id', $subscriptionIds)
            ->whereNull('ended_at')
            ->pluck('quantity', 'subscription_id');

        $quantities = [];

        foreach ($subscriptionIds as $id) {
            $quantities[$id] = (int) ($open[$id] ?? 1);
        }

        return $quantities;
    }

    public function priceCountryForChange(string $subscriptionId, string $planVersionId): ?string
    {
        return $this->countryForNewPhase($this->row($subscriptionId), $planVersionId);
    }

    public function fxPinForChange(string $subscriptionId, string $planVersionId): ?FxPricePin
    {
        return (string) $this->row($subscriptionId)->plan_version_id === $planVersionId
            ? $this->openPhaseFxPin($subscriptionId)
            : null;
    }

    /**
     * ADR 0008 6.: where a phase opened now takes its price country from.
     *
     * The same version is a seat change and inherits the open phase's pin; a
     * move onto another version is the one place a price is looked at afresh.
     */
    private function countryForNewPhase(object $subscription, string $planVersionId): ?string
    {
        if ((string) $subscription->plan_version_id === $planVersionId) {
            $pin = $this->table('subscription_phases')
                ->where('subscription_id', (string) $subscription->id)
                ->whereNull('ended_at')
                ->value('price_country');

            return $pin === null ? null : (string) $pin;
        }

        return $this->countries->for((string) $subscription->customer_id);
    }

    /**
     * The price a phase about to open is sold at, and the derivation to pin on
     * it when the price is MNB-derived (HUMAN-QUEUE #178 (e)).
     *
     * The catalogue's own price first — the one lookup, unchanged for every
     * plan that has a price in the currency. Only its "no such price" goes to
     * the resolver, which says yes to a tenant with `fx_fallback_enabled` and
     * rethrows otherwise. `$inherit` is the pin a same-version phase already
     * carries: the resolver then asks no rate.
     *
     * @return array{0: PriceRef, 1: ?FxPricePin}
     */
    private function priceForPhase(string $planVersionId, string $currency, string $interval, int $intervalCount, ?FxPricePin $inherit = null, ?string $onDate = null): array
    {
        if ($inherit === null) {
            try {
                return [$this->catalogue->priceFor($planVersionId, $currency, $interval, $intervalCount), null];
            } catch (PriceNotAvailable) {
                // Fall through: the resolver's third step, or its refusal.
            }
        }

        $resolved = $this->prices->resolve($planVersionId, $currency, $interval, $intervalCount, null, $inherit, $onDate);

        return [$resolved->price, $resolved->fxPin];
    }

    /**
     * @return array<string, mixed> what an audit row says about a derived price
     */
    private function fxPinAudit(?FxPricePin $pin): array
    {
        return $pin === null ? [] : [
            'price_source' => 'fx_derived',
            'price_amount_minor' => $pin->amountMinor,
            'price_currency' => $pin->currency,
            'price_base_currency' => $pin->baseCurrency,
            'fx_rate_ids' => $pin->rateIds,
            'fx_quote_date' => $pin->quoteDate,
        ];
    }

    private function openPhaseFxPin(string $subscriptionId): ?FxPricePin
    {
        $row = $this->table('subscription_phases')
            ->where('subscription_id', $subscriptionId)
            ->whereNull('ended_at')
            ->first();

        return $row === null ? null : $this->fxPinOf($row);
    }

    private function fxPinOf(object $phase): ?FxPricePin
    {
        if ($phase->price_source === null) {
            return null;
        }

        /** @var list<string> $rateIds */
        $rateIds = json_decode((string) $phase->price_fx_rate_ids, true, 8, JSON_THROW_ON_ERROR);

        return new FxPricePin(
            (int) $phase->price_amount_minor,
            $rateIds,
            substr((string) $phase->price_fx_quote_date, 0, 10),
            (string) $phase->price_currency,
            (string) $phase->price_base_currency,
        );
    }

    /**
     * @return array<string, mixed> the four pin columns; all null for no pin
     */
    private function fxPinColumns(?FxPricePin $pin): array
    {
        return [
            'price_source' => $pin === null ? null : 'fx_derived',
            'price_amount_minor' => $pin?->amountMinor,
            'price_currency' => $pin?->currency,
            'price_base_currency' => $pin?->baseCurrency,
            'price_fx_rate_ids' => $pin === null ? null : json_encode($pin->rateIds, JSON_THROW_ON_ERROR),
            'price_fx_quote_date' => $pin?->quoteDate,
        ];
    }

    public function lockAndFind(string $subscriptionId): SubscriptionRef
    {
        $this->table('subscriptions')->where('id', $subscriptionId)->lockForUpdate()->first();

        // Re-read through the ordinary path, so the caller gets the resolved
        // view rather than the stored row — the lock is about holding it, not
        // about what it says.
        return $this->find($subscriptionId);
    }

    public function dueForBilling(Carbon $moment): array
    {
        // The end of the window actually served: a subscription that ended
        // mid-period served up to that moment and no further.
        $servedEnd = 'least(current_period_end, coalesce(ended_at, current_period_end))';

        return $this->table('subscriptions')
            ->whereRaw("{$servedEnd} <= ?", [$moment])
            // Not yet invoiced that far. This, rather than the state, is what
            // stops an ended subscription being selected for ever — and what
            // lets it be selected at all, which is the whole of the last
            // month's revenue for every customer who leaves.
            ->whereRaw("(billed_through is null or billed_through < {$servedEnd})")
            // A first payment that never arrived served nothing.
            ->where('state', '!=', SubscriptionState::IncompleteExpired->value)
            // A pause taken *inside* the period stopped the clock, so the
            // boundary has not arrived: selecting the row would queue it and
            // skip it every hour, for as long as the pause lasts, leaving a
            // `billing_run_items` row an hour behind. That table is keyed by
            // `subscription_id` — personal data, grown without limit for a
            // customer who is using nothing.
            //
            // A pause taken *after* the boundary is the opposite case: that
            // month was served in full and is owed for, and pausing a minute
            // after every renewal was once a repeatable free month.
            ->where(function (Builder $query): void {
                $query->where('state', '!=', SubscriptionState::Paused->value)
                    ->orWhereColumn('paused_at', '>=', 'current_period_end');
            })
            // Oldest first, so a run that is killed halfway has caught up the
            // furthest-behind subscriptions rather than a random half.
            ->orderByRaw($servedEnd)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();
    }

    public function dueForAdvanceBilling(Carbon $moment): array
    {
        return $this->table('subscriptions')
            // Active only. A trial bills nothing, an incomplete one has not
            // been paid for, and a past_due one is still owed for the period
            // it has — the same allow-list the period end applies.
            ->where('state', SubscriptionState::Active->value)
            ->whereNull('ended_at')
            ->where('current_period_start', '<=', $moment)
            ->where('current_period_end', '>', $moment)
            ->where(function (Builder $query): void {
                $query->whereNull('advance_billed_period_start')
                    ->orWhereColumn('advance_billed_period_start', '<', 'current_period_start');
            })
            ->orderBy('current_period_start')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();
    }

    public function hasScheduleDueBy(string $subscriptionId, Carbon $moment): bool
    {
        // The sweep's own selection, minus the pause (a paused subscription is
        // never billed ahead): a schedule the sweep has given up on is not
        // waiting for anything, and must not hold the bill back for ever.
        return $this->table('subscription_schedules')
            ->where('subscription_id', $subscriptionId)
            ->whereNull('applied_at')
            ->whereNull('revoked_at')
            ->where('attempts', '<', (int) Config::get('ventpay.subscriptions.max_schedule_attempts'))
            ->where('effective_at', '<=', $moment)
            ->exists();
    }

    public function billedInAdvance(string $subscriptionId, Carbon $periodStart): void
    {
        $this->table('subscriptions')->where('id', $subscriptionId)->update([
            'advance_billed_period_start' => $periodStart,
            'updated_at' => Date::now(),
        ]);
    }

    public function stateWhenEnded(string $subscriptionId): ?SubscriptionState
    {
        $from = $this->table('subscription_events')
            ->where('subscription_id', $subscriptionId)
            ->whereIn('to_state', [
                SubscriptionState::Canceled->value,
                SubscriptionState::IncompleteExpired->value,
            ])
            // By the sequence, not the timestamp: a subscription can only end
            // once, but a re-read has to be deterministic, and several events
            // in one request share a clock reading.
            ->orderByDesc('sequence')
            ->value('from_state');

        return $from === null ? null : SubscriptionState::from((string) $from);
    }

    public function leftBillableStateAt(string $subscriptionId): ?Carbon
    {
        $billable = array_values(array_filter(
            SubscriptionState::cases(),
            fn (SubscriptionState $state): bool => $state->isBillable(),
        ));

        $moment = $this->table('subscription_events')
            ->where('subscription_id', $subscriptionId)
            ->whereIn('from_state', array_map(fn (SubscriptionState $s): string => $s->value, $billable))
            ->whereNotIn('to_state', array_map(fn (SubscriptionState $s): string => $s->value, $billable))
            // By the sequence: several transitions in one request share a
            // clock reading, and the latest one is the whole question.
            ->orderByDesc('sequence')
            ->value('occurred_at');

        return $moment === null ? null : Carbon::parse((string) $moment);
    }

    public function billedThrough(string $subscriptionId, Carbon $moment): void
    {
        $this->table('subscriptions')->where('id', $subscriptionId)->update([
            'billed_through' => $moment,
            'updated_at' => Date::now(),
        ]);
    }

    public function phasesIn(string $subscriptionId, Carbon $from, Carbon $to): array
    {
        // Overlapping, not "started inside": the phase a renewal inherits
        // began in some earlier period and is still open, and it is exactly
        // the one proration measures from.
        return $this->table('subscription_phases')
            ->where('subscription_id', $subscriptionId)
            ->where('started_at', '<', $to)
            ->where(function (Builder $query) use ($from): void {
                $query->whereNull('ended_at')->orWhere('ended_at', '>', $from);
            })
            // By the sequence as well as the timestamp: started_at is stored
            // to the second, and two changes inside one second would otherwise
            // come back in whatever order Postgres liked — pairing the wrong
            // plans, and pricing the wrong difference.
            ->orderBy('started_at')
            ->orderBy('ordinal')
            ->get()
            ->map(fn (object $row): SubscriptionPhaseRef => new SubscriptionPhaseRef(
                planVersionId: (string) $row->plan_version_id,
                quantity: (int) $row->quantity,
                startedAt: Carbon::parse((string) $row->started_at),
                endedAt: $row->ended_at === null ? null : Carbon::parse((string) $row->ended_at),
                prorates: (bool) $row->prorates,
                priceCountry: $row->price_country === null ? null : (string) $row->price_country,
                fxPin: $this->fxPinOf($row),
            ))
            ->all();
    }

    public function transition(string $subscriptionId, SubscriptionState $to, string $reason): SubscriptionRef
    {
        // The trial's end moves the period onto the first paid one, and it has
        // to happen on every route out of `trialing` — not only the sweep's.
        // This one is public, and it is exactly what Payments calls when the
        // first payment lands: without the re-anchor the period kept covering
        // the free trial days, and proration then priced them. A fortnight of
        // a fourteen-day trial, invoiced.
        $row = $this->row($subscriptionId);
        $leavingTrial = (string) $row->state === SubscriptionState::Trialing->value;

        // Pausing stops the period's clock and resuming starts it again. The
        // customer pays for a month and gets a month: no proration, and no
        // need to know which days were served, because every day paid for is
        // a day given.
        if ($to === SubscriptionState::Paused) {
            // A trial that has already run out but has not been swept yet is
            // not what the customer is pausing: the sweep runs hourly, and in
            // that hour `paused_from` would record `trialing` for a
            // subscription whose free days ended. Resuming then re-anchored
            // the period from a trial end months in the past, and the run
            // invoiced every month of the pause — a customer who served
            // nothing, billed six times.
            $this->endTrialIfOver($subscriptionId);
            $row = $this->row($subscriptionId);

            return $this->applyTransition($subscriptionId, $to, $reason, [
                'paused_at' => Date::now(),
                'paused_from' => (string) $row->state,
            ]);
        }

        if ((string) $row->state === SubscriptionState::Paused->value
            && $to !== SubscriptionState::Canceled
            && $to->value !== (string) $row->paused_from) {
            // Resuming puts it back where it was. Anything else would be the
            // caller deciding a state the pause already recorded — and for a
            // paused trial, "active" is a claim that a paid period has begun
            // while free days are still owed.
            throw ForbiddenTransition::between(SubscriptionState::Paused, $to);
        }

        // Not "are we leaving the trial", but "does the period still cover
        // it". Keyed on the state we came from, a subscription paused during
        // its trial came back with the trial's period still in place: the
        // check constraint then refused the write, and because the trial sweep
        // only looks at `trialing` rows, nothing would ever fix it — the
        // subscription could not be activated again, ever.
        //
        // A past_due or paused subscription whose period is already past its
        // trial is left alone, which is the case the previous version was
        // protecting: re-anchoring there would throw a mid-cycle customer's
        // period back to the month after a trial that ended long ago.
        $coversTrial = $row->trial_end !== null
            && Carbon::parse((string) $row->current_period_start)
                ->lessThan(Carbon::parse((string) $row->trial_end));

        if ($to === SubscriptionState::Active && $coversTrial && (bool) $row->cancel_at_period_end) {
            // The customer asked not to be renewed, and a trial ending is when
            // billing would start — endExpiredTrials() ends such a
            // subscription rather than activating it. Activating it here would
            // put an invoiced period on top of the free trial days, which the
            // check constraint then refuses as a raw 500. The rule belongs in
            // the domain, where the caller gets an answer it can act on.
            throw ForbiddenTransition::between(SubscriptionState::Trialing, SubscriptionState::Active);
        }

        // Coming back from a pause is not a re-anchor. The period was frozen,
        // not abandoned: its start stays where it was because those days were
        // served, and its end moves by the time away. Re-anchoring as well
        // would push the boundary twice and hand the customer the pause for
        // free on top of it.
        // One reading of the clock for the whole resume. Computing the shift
        // twice — once for the boundary, once for the schedules and the audit
        // row — put a midnight between them: the boundary moved N days and the
        // scheduled change N+1, so the change fell due inside the new period
        // and was prorated, at a moment nobody agreed to.
        $shift = $row->paused_at === null ? null : $this->pauseShift($row, Date::now());

        $extra = match (true) {
            $shift !== null && $to !== SubscriptionState::Canceled => $this->periodAfterPause($row, $shift),
            $to === SubscriptionState::Active => $this->periodOnActivation($row, $leavingTrial, $coversTrial),
            default => [],
        };

        // The row the decision was made from, not another reading of it.
        // applyTransition() used to read its own, and the conditional UPDATE
        // then restated *that* row — so the window it guarded was not the
        // window the decision crossed. A billing run committing in the wider
        // gap had `old_end + pause` written over its fresh period: a five-day
        // period at a full month's price, and a permanently displaced anchor.
        return $this->applyTransition($subscriptionId, $to, $reason, $extra, decidedFrom: $row, shift: $shift);
    }

    /**
     * Moves a pending schedule by the days a pause took.
     *
     * The customer's intent was "at the boundary", and the boundary moved with
     * the clock — so the schedule follows it by the same number of days rather
     * than snapping to the new boundary, which would lose the difference
     * between "at the next renewal" and "in three weeks". Audited, because a
     * moment somebody agreed to has changed.
     */
    private function shiftSchedulesBy(
        string $subscriptionId,
        int $days,
        Carbon $periodStart,
        AuditActor $actor,
    ): void {
        $zone = $this->timezone();

        $pending = $this->table('subscription_schedules')
            ->where('subscription_id', $subscriptionId)
            ->whereNull('applied_at')
            ->whereNull('revoked_at')
            ->get(['id', 'effective_at']);

        foreach ($pending as $schedule) {
            $was = Carbon::parse((string) $schedule->effective_at);

            $boundaryPassed = ! $was->greaterThan($periodStart);

            if ($boundaryPassed) {
                // The boundary it was made against has already gone: a pause
                // taken after the renewal lets the run bill and roll the
                // period underneath a schedule the sweep is holding back.
                //
                // The renewal it asked for is the start of the period now
                // running — which, billing being in arrears, has not been
                // invoiced yet. Applying it there runs the whole period on the
                // new plan with no proration line, which is the agreement.
                // Shifting by the days away landed it mid-period, with two
                // proration lines and the paused days at the old plan's price;
                // moving it on to the *next* boundary delayed the change by a
                // whole period instead — 31 000 HUF under-billed on an
                // upgrade, the same over-billed on a downgrade, and a day's
                // pause at every renewal deferred it for ever.
                //
                // Usually this changes nothing: the run rolls the period to
                // exactly the boundary the schedule names, so the two are
                // equal and the loop moves on without writing. The work here
                // is for the rarer case of a period that rolled more than
                // once under a long pause.
                $now = $periodStart->copy()->utc();
            } elseif ($days > 0) {
                // In the tenant's zone, like every other boundary: the change
                // is meant to happen at the same hour of the day it was set
                // for.
                $now = $was->copy()->setTimezone($zone)->addDays($days)->utc();
            } else {
                continue;
            }

            if ($now->equalTo($was)) {
                continue;
            }

            $this->table('subscription_schedules')
                ->where('id', (string) $schedule->id)
                ->whereNull('applied_at')
                ->whereNull('revoked_at')
                ->update(['effective_at' => $now, 'updated_at' => Date::now()]);

            $this->audit->record(
                action: 'subscription.change_rescheduled',
                resourceType: 'subscription',
                resourceId: $subscriptionId,
                actor: $actor,
                changes: [
                    'schedule_id' => (string) $schedule->id,
                    'was_effective_at' => $was->toIso8601String(),
                    'now_effective_at' => $now->toIso8601String(),
                    'paused_days' => $days,
                    'cause' => $boundaryPassed
                        ? 'the boundary it was made against passed during the pause'
                        : 'the period boundary moved with a pause',
                ],
            );
        }
    }

    /**
     * Moves a pending schedule to the boundary that just moved under it.
     *
     * A change scheduled during a trial is scheduled for the trial period's
     * end, and the trial ending re-anchors that boundary a fortnight or more
     * away. Left where it was, the schedule fell due inside the new period:
     * the customer was told the switch happens at renewal and costs nothing,
     * and instead got moved early and prorated for it.
     *
     * The customer's intent was "at the boundary", so the boundary is what
     * follows them. Audited, because a moment somebody agreed to has changed.
     */
    private function moveSchedulesToBoundary(string $subscriptionId, Carbon $boundary, AuditActor $actor): void
    {
        $pending = $this->table('subscription_schedules')
            ->where('subscription_id', $subscriptionId)
            ->whereNull('applied_at')
            ->whereNull('revoked_at')
            ->get(['id', 'effective_at']);

        foreach ($pending as $schedule) {
            $was = Carbon::parse((string) $schedule->effective_at);

            if ($was->equalTo($boundary)) {
                continue;
            }

            $this->table('subscription_schedules')
                ->where('id', (string) $schedule->id)
                ->whereNull('applied_at')
                ->whereNull('revoked_at')
                ->update(['effective_at' => $boundary, 'updated_at' => Date::now()]);

            $this->audit->record(
                action: 'subscription.change_rescheduled',
                resourceType: 'subscription',
                resourceId: $subscriptionId,
                actor: $actor,
                changes: [
                    'schedule_id' => (string) $schedule->id,
                    'was_effective_at' => $was->toIso8601String(),
                    'now_effective_at' => $boundary->toIso8601String(),
                    'cause' => 'the period boundary moved when the trial ended',
                ],
            );
        }
    }

    /**
     * A transition that may carry the columns belonging to the same decision.
     *
     * Private, and no longer behind a whitelist: a public parameter that
     * accepts period columns is a second, unguarded way to move the billing
     * period — one that skips every check advancePeriod() makes and leaves no
     * audit row. The two legitimate callers are a cancellation and a trial
     * ending, and both are in this class.
     *
     * @param  array<string, mixed>  $extraColumns
     * @param  array{days: int, remainder: int}|null  $shift
     */
    private function applyTransition(
        string $subscriptionId,
        SubscriptionState $to,
        string $reason,
        array $extraColumns = [],
        ?AuditActor $actor = null,
        ?ChangeReason $code = null,
        ?string $note = null,
        ?object $decidedFrom = null,
        ?array $shift = null,
    ): SubscriptionRef {
        // The clock ends a trial, not whoever happened to be holding the
        // request when it noticed. Attributing it to the caller puts a member
        // in the audit trail beside a decision they did not make.
        $actor ??= $this->actors->actor();
        $row = $decidedFrom ?? $this->row($subscriptionId);
        $from = SubscriptionState::from((string) $row->state);

        $this->machine->assert($from, $to, $reason);

        $movesPeriod = array_intersect_key($extraColumns, [
            'anchor_at' => true,
            'current_period_start' => true,
            'current_period_end' => true,
            // The window a proration quote is measured against. Left off this
            // list it could be moved without the optimistic guard and without
            // an audit row — a money-bearing column with neither.
            'previous_period_start' => true,
        ]) !== [];

        $this->database->connection()->transaction(function () use (
            $subscriptionId, $row, $from, $to, $reason, $extraColumns, $movesPeriod, $actor, $code, $note, $shift
        ): void {
            $changes = $extraColumns + ['state' => $to->value, 'updated_at' => Date::now()];

            if ($from === SubscriptionState::Paused && $to !== SubscriptionState::Paused) {
                // Every route out of a pause clears it, cancellation included.
                // The check constraint holds the state and these columns to
                // each other, so a caller that forgot would get a constraint
                // violation instead of a cancelled subscription — and a
                // customer who paused could then never leave.
                $changes += ['paused_at' => null, 'paused_from' => null];
            }

            if ($to->isTerminal()) {
                $changes['ended_at'] = Date::now();
            }

            // Conditional on the state we decided from. Without it a webhook
            // that read `active` could write `past_due` over a cancellation
            // that happened in between — a terminal state left behind, and a
            // cancelled customer entitled again. The database trigger would
            // not notice: the event row exists, it is just no longer true.
            $write = $this->table('subscriptions')
                ->where('id', $subscriptionId)
                ->where('state', $from->value);

            if ($from === SubscriptionState::Paused) {
                // The pause the shift was computed from — restated whether or
                // not the period moved. Tied to `$movesPeriod` instead, a
                // pause shorter than a day guarded nothing: a resume and a new
                // pause slipping in between the decision and the write were
                // overwritten silently, taking the new pause and up to a day's
                // carried remainder with them.
                $write->where('paused_at', $row->paused_at)
                    ->where('pause_remainder_seconds', (int) ($row->pause_remainder_seconds ?? 0))
                    // The schedule shift reads the period start from this same
                    // row, and a pause shorter than a day writes no period
                    // columns — so without this the one condition the shift
                    // depends on is the one condition nothing restates.
                    ->where('current_period_start', $row->current_period_start);
            }

            if ($movesPeriod) {
                // Every condition the decision depended on, restated here. The
                // new boundary was computed from the old one in an unlocked
                // read: a billing run that rolled the period in between would
                // otherwise have `old_end + pause` written over its fresh
                // period — a full month's fee for a window spent entirely
                // paused, and for a pause shorter than a day a period of no
                // width at all, which the ordering constraint answers with a
                // raw 500.
                $write->where('current_period_end', $row->current_period_end)
                    ->where('anchor_at', $row->anchor_at)
                    // And the start, which a re-anchor carries into
                    // `previous_period_start` from an unlocked read. Nobody
                    // moves the start without the end today, so the line above
                    // covers it — but that is unwritten, and advancePeriod()
                    // restates it for exactly the same reason.
                    ->where('current_period_start', $row->current_period_start);

                if ($from !== SubscriptionState::Paused) {
                    // A cancellation at period end changes no state, so
                    // restating the state would let one arriving between the
                    // read and the write slip through — and the boundary it
                    // was made against would move out from under it.
                    //
                    // Resuming is the one move that does not invalidate such a
                    // cancellation: the boundary moves *with* it, because the
                    // clock stopped for the whole subscription. Refusing here
                    // meant a customer who had given notice and then paused
                    // could never come back to the service they had paid for.
                    $write->where('cancel_at_period_end', false);
                }
            }

            $moved = $write->update($changes);

            if ($moved === 0) {
                throw new ConcurrentStateChange($subscriptionId, $from);
            }

            // Null means the system moved it on its own — a sweep, a trial
            // ending — and every such call site passes a literal it wrote
            // itself. A caller with a person's words behind it has to say so,
            // which is what cancel() does: the words go to `note`, where the
            // retention reaches them, and never to `reason`.
            $this->recordEvent($subscriptionId, $from, $to, $reason, $actor, $code ?? ChangeReason::System, $note);

            $customerId = (string) $row->customer_id;

            $this->outbox->record(new OutboxEvent($this->eventNameFor($to), [
                'subscription_id' => $subscriptionId,
                // Who it is about. A consumer that has to look the customer up
                // is a consumer reading this module's table — and the one that
                // did exactly that (entitlements) silently stopped reacting
                // when the field was missing, because there was nothing to
                // look up with.
                'customer_id' => $customerId,
                'from' => $from->value,
                'to' => $to->value,
                'reason' => $reason,
                'customer_ref' => $this->customerRefFor($customerId),
            ]));

            if ($from === SubscriptionState::Paused && $to !== SubscriptionState::Canceled) {
                $away = $shift['days'] ?? 0;

                // A change scheduled for the boundary moves with the boundary.
                // The clock stopped for the whole subscription, schedules
                // included — snapping them to the new boundary instead would
                // lose the difference between "at the next renewal" and "in
                // three weeks".
                $this->shiftSchedulesBy(
                    $subscriptionId,
                    $away,
                    Carbon::parse((string) $row->current_period_start),
                    $actor,
                );

                // The state event says it is running again; it does not say by
                // how much the renewal moved, and `paused_at` is cleared in the
                // same write. Without this row, "why is my billing day the
                // 11th" is answerable six months later only by replaying the
                // event table.
                $this->audit->record(
                    action: 'subscription.resumed',
                    resourceType: 'subscription',
                    resourceId: $subscriptionId,
                    actor: $actor,
                    changes: [
                        // No `reason`: the event row already carries the
                        // caller's words, under the retention rule that
                        // reaches them. Copying free text into `audit_logs`
                        // puts it where no retention rule does (HUMAN-QUEUE
                        // #10), and this row exists to record numbers.
                        'paused_days' => $away,
                        // What the pause left behind. A pause shorter than a
                        // day moves nothing today and buys a whole day later,
                        // so without this number "why did my renewal move by a
                        // day" is answerable only by replaying the events.
                        'pause_remainder_seconds' => $shift['remainder'] ?? 0,
                        'paused_at' => $this->iso($row->paused_at),
                        'resumed_to' => $to->value,
                        'anchor_at' => $this->iso($extraColumns['anchor_at'] ?? null),
                        'current_period_end' => $this->iso($extraColumns['current_period_end'] ?? null),
                        'trial_end' => $this->iso($extraColumns['trial_end'] ?? null),
                    ],
                );
            } elseif ($movesPeriod) {
                // A schedule made against the old boundary follows it.
                $this->moveSchedulesToBoundary(
                    $subscriptionId,
                    Carbon::parse((string) $extraColumns['current_period_end']),
                    $actor,
                );

                // The event says the trial ended; it does not say where the
                // billing day went. "Why is my renewal on the 15th" has to be
                // answerable six months later, and advancePeriod — a smaller
                // change — already records exactly this.
                $this->audit->record(
                    action: 'subscription.reanchored',
                    resourceType: 'subscription',
                    resourceId: $subscriptionId,
                    actor: $actor,
                    // ISO-8601 with the offset, like advancePeriod writes. In
                    // a module whose whole point is that the boundary is
                    // computed in the tenant's zone and stored in UTC, an
                    // audit value with no offset drops exactly the part in
                    // question.
                    changes: [
                        'reason' => $reason,
                        'anchor_at' => $this->iso($extraColumns['anchor_at'] ?? null),
                        // Which window we called closed. A customer-facing
                        // proration figure is measured against it, so "what
                        // did we say had ended" has to be answerable later
                        // without replaying the event table.
                        'previous_period_start' => $this->iso($extraColumns['previous_period_start'] ?? null),
                        'current_period_start' => $this->iso($extraColumns['current_period_start'] ?? null),
                        'current_period_end' => $this->iso($extraColumns['current_period_end'] ?? null),
                    ],
                );
            }

            // The guard is deferred so the event and the state can be written
            // in either order; forcing it here means a violation surfaces at
            // the write site rather than at some outer commit.
            $connection = $this->database->connection();
            $connection->statement('set constraints subscriptions_state_change_recorded immediate');
            $connection->statement('set constraints subscriptions_state_change_recorded deferred');
        });

        return $this->find($subscriptionId);
    }

    public function advancePeriod(string $subscriptionId): SubscriptionRef
    {
        // Committed, not merely derived. This method writes the period
        // columns, and computing them from a row whose trial has not been
        // swept yet produces a window no reader ever sees — which the trial
        // sweep then moves backwards over. `(subscription_id, period_start)`
        // is the billing run's idempotency key, so a document raised against
        // such a window can never be matched again.
        $this->endTrialIfOver($subscriptionId);

        $row = $this->row($subscriptionId);
        $state = SubscriptionState::from((string) $row->state);

        if ($state->isTerminal()) {
            throw ForbiddenTransition::between($state, $state);
        }

        if ((bool) $row->cancel_at_period_end) {
            // Rolling a cancelled subscription into another period is how a
            // customer who cancelled gets billed again.
            throw new InvalidArgumentException(
                'That subscription ends at the period boundary and cannot be rolled forward.'
            );
        }

        $current = new Period(
            Carbon::parse((string) $row->current_period_start),
            Carbon::parse((string) $row->current_period_end),
        );

        $next = $this->periods->following(
            $current,
            Carbon::parse((string) $row->anchor_at),
            (string) $row->billing_interval,
            (int) $row->interval_count,
            $this->timezone(),
        );

        // Conditional on the period we read: two billing runs that both read
        // the same boundary would otherwise both advance it, and the
        // subscription would skip a period that never gets invoiced.
        $this->database->connection()->transaction(function () use ($subscriptionId, $row, $next): void {
            // Every condition the read checked, restated here. Checking them
            // only in PHP left a cancellation that arrived in between with no
            // effect: the period rolled forward anyway, so the cancellation
            // fell due a whole period later — an extra period of entitlement,
            // and an extra invoice.
            $moved = $this->table('subscriptions')
                ->where('id', $subscriptionId)
                ->where('current_period_end', $row->current_period_end)
                // The value being carried into `previous_period_start`. Every
                // writer of the start writes the end too, so the line above
                // covers it today — but that is an unwritten invariant, and
                // this column is what a customer-facing figure is measured
                // against.
                ->where('current_period_start', $row->current_period_start)
                ->where('cancel_at_period_end', false)
                ->whereNotIn('state', [
                    SubscriptionState::Canceled->value,
                    SubscriptionState::IncompleteExpired->value,
                ])
                ->update([
                    // What just closed, recorded rather than derived. Derived
                    // from the anchor it is only right while every period is
                    // the same length, and a pause makes one longer.
                    'previous_period_start' => $row->current_period_start,
                    'current_period_start' => $next->start,
                    'current_period_end' => $next->end,
                    'updated_at' => Date::now(),
                ]);

            if ($moved === 0) {
                throw new ConcurrentPeriodAdvance($subscriptionId);
            }

            $this->audit->record(
                action: 'subscription.period_advanced',
                resourceType: 'subscription',
                resourceId: $subscriptionId,
                actor: $this->actors->actor(),
                changes: [
                    // What closed, as well as what opened. Proration measures
                    // a customer-facing figure against the closed window, so
                    // "which window did we call closed" has to be answerable
                    // six months later without replaying the event table.
                    //
                    // `period_start` / `period_end` are the window that
                    // *opens*, and keep those names because consumers already
                    // read them; the closed one is named for the column it is
                    // written to.
                    'previous_period_start' => Carbon::parse((string) $row->current_period_start)
                        ->toIso8601String(),
                    'period_start' => $next->start->toIso8601String(),
                    'period_end' => $next->end->toIso8601String(),
                ],
            );
        });

        return $this->find($subscriptionId);
    }

    public function cancel(string $subscriptionId, bool $immediately, string $reason): SubscriptionRef
    {
        $row = $this->row($subscriptionId);
        $from = SubscriptionState::from((string) $row->state);

        if (! $immediately) {
            // Already ending at the boundary: the state asked for is the state
            // it is in. A second mark would write a second event and a second
            // `subscription.changed` for nothing, and move `canceled_at` —
            // "when did the customer cancel" — to whoever asked last (a /v1
            // retry with a fresh Idempotency-Key, Vemoa M3.4).
            if ((bool) $row->cancel_at_period_end && ! $from->isTerminal()) {
                return $this->find($subscriptionId);
            }

            // The state does not move: entitlement runs to the end of the
            // period the customer already paid for, and it is the renewal
            // that stops, not the service (spec 9.4).
            $this->machine->assert($from, SubscriptionState::Canceled, $reason);

            $this->database->connection()->transaction(function () use ($subscriptionId, $reason, $from, $row): void {
                $marked = $this->table('subscriptions')
                    ->where('id', $subscriptionId)
                    ->where('state', $from->value)
                    ->update([
                        'cancel_at_period_end' => true,
                        'canceled_at' => Date::now(),
                        'updated_at' => Date::now(),
                    ]);

                if ($marked === 0) {
                    throw new ConcurrentStateChange($subscriptionId, $from);
                }

                // A plan change scheduled for the boundary this cancellation
                // ends on has nothing left to change.
                $this->revokePendingSchedules($subscriptionId);

                // An event even though the state is unchanged: the customer's
                // intent is part of the history, and the billing run reads it.
                $this->recordEvent(
                    $subscriptionId,
                    $from,
                    $from,
                    'cancel at period end',
                    null,
                    ChangeReason::CustomerRequest,
                    $reason,
                );

                // The code, not the words. The outbox goes to consumers
                // outside this system and keeps its payload for a month; a
                // person's sentence about a customer has no business on it.
                $customerId = (string) $row->customer_id;

                $this->outbox->record(new OutboxEvent('subscription.changed', [
                    'subscription_id' => $subscriptionId,
                    'customer_id' => $customerId,
                    'change' => 'cancel_at_period_end',
                    'reason' => ChangeReason::CustomerRequest->value,
                    'customer_ref' => $this->customerRefFor($customerId),
                ]));
            });

            return $this->find($subscriptionId);
        }

        // One transaction, and the refusal first: writing canceled_at before
        // asking the state machine left a subscription that had been refused a
        // cancellation carrying a cancellation date, with no event to explain
        // it — and an hour later the sweep expired it.
        $this->machine->assert($from, SubscriptionState::Canceled, $reason);

        // No proration credit: `prorate_on_cancel` defaults to false, and a
        // credit is money — which this module does not move.
        // Both inside one transaction: revoking first and then being refused
        // by the state machine left the customer's scheduled plan change
        // withdrawn — permanently, with no audit row — while the caller got a
        // 409. The same shape as the canceled_at bug, one method along.
        return $this->database->connection()->transaction(
            function () use ($subscriptionId, $reason): SubscriptionRef {
                $this->revokePendingSchedules($subscriptionId);

                return $this->applyTransition(
                    $subscriptionId,
                    SubscriptionState::Canceled,
                    'cancelled immediately',
                    ['canceled_at' => Date::now()],
                    null,
                    ChangeReason::CustomerRequest,
                    $reason,
                );
            }
        );
    }

    /**
     * The same question {@see SubscriptionRef::proratesAt()} answers, asked of
     * a raw row — a phase is written before a ref exists.
     */
    private function proratesAt(object $row, Carbon $moment): bool
    {
        return $this->toRef($row)->proratesAt($moment);
    }

    private function revokePendingSchedules(string $subscriptionId, string $cause = 'cancellation'): void
    {
        $pending = $this->table('subscription_schedules')
            ->where('subscription_id', $subscriptionId)
            ->whereNull('applied_at')
            ->whereNull('revoked_at')
            ->pluck('id');

        if ($pending->isEmpty()) {
            return;
        }

        // The predicates stay on the UPDATE. Reading the ids first and then
        // writing by id alone would set revoked_at on a schedule applied in
        // between — and the check constraint that forbids a row being both
        // applied and revoked would fail the cancellation with a 500, exactly
        // at the boundary where both fall due.
        $this->table('subscription_schedules')
            ->whereIn('id', $pending->all())
            ->whereNull('applied_at')
            ->whereNull('revoked_at')
            ->update(['revoked_at' => Date::now(), 'updated_at' => Date::now()]);

        // Which ones, not how many: "which upgrade was withdrawn" is the
        // question this row exists to answer, and a count does not.
        $revoked = $this->table('subscription_schedules')
            ->whereIn('id', $pending->all())
            ->whereNotNull('revoked_at')
            ->pluck('id')
            ->all();

        if ($revoked === []) {
            return;
        }

        // "Who withdrew the customer's upgrade" is a question somebody will
        // ask, and a cancellation doing it silently is no better than a person
        // doing it silently.
        $this->audit->record(
            action: 'subscription.change_revoked',
            resourceType: 'subscription',
            resourceId: $subscriptionId,
            actor: $this->actors->actor(),
            changes: ['schedule_ids' => $revoked, 'cause' => $cause],
        );
    }

    public function resume(string $subscriptionId, string $reason): SubscriptionRef
    {
        // From the resolved view: a trial that ended under a cancellation is
        // already over, whether or not the sweep has said so. Reading the
        // stored row let the same call succeed before the sweep and be refused
        // after it.
        $row = $this->row($subscriptionId);
        $state = $this->toRef($row)->state;

        if ($state->isTerminal()) {
            // Coming back after the period has ended is a new subscription
            // (spec 9.4): otherwise it would inherit the old discounts, the
            // old anchor and the old history.
            throw ForbiddenTransition::between($state, SubscriptionState::Active);
        }

        if (! $row->cancel_at_period_end) {
            throw new InvalidArgumentException('That subscription is not scheduled to be cancelled.');
        }

        $this->database->connection()->transaction(function () use ($subscriptionId, $reason, $state): void {
            // Re-read with the row held, and decide here. Computed from the
            // unlocked read above, the answer was a snapshot: a billing run
            // holding this row could commit `billed_through` in between, and
            // the resume would then decline to roll a period that had just
            // been settled — leaving the subscription entitled, served, and
            // never billable again. The same silent, permanent freeze the
            // unlocked version was written to fix, one race away.
            $held = $this->table('subscriptions')->where('id', $subscriptionId)->lockForUpdate()->first();

            // If the period it was ending in has already been invoiced, it has
            // to move on: the billing run deliberately does not roll a
            // subscription that is ending, so a cancellation withdrawn after
            // the final invoice would otherwise sit at a boundary it never
            // crosses. Rolling it is what the run would have done had the
            // customer not been leaving.
            $rollForward = $held !== null
                && $held->billed_through !== null
                && ! Carbon::parse((string) $held->billed_through)->lessThan(
                    Carbon::parse((string) $held->current_period_end)
                );
            // Conditional as well: resuming a subscription that was cancelled
            // outright in between would clear its cancellation date and leave
            // a terminal row with an ended_at and no reason for it.
            $resumed = $this->table('subscriptions')
                ->where('id', $subscriptionId)
                ->where('state', $state->value)
                ->where('cancel_at_period_end', true)
                ->update([
                    'cancel_at_period_end' => false,
                    'canceled_at' => null,
                    'updated_at' => Date::now(),
                ]);

            if ($resumed === 0) {
                throw new ConcurrentStateChange($subscriptionId, $state);
            }

            if ($rollForward) {
                // The same roll the run performs for a subscription that is
                // continuing, done here because the run could not: it does not
                // move a period out from under a cancellation, or the
                // cancellation sweep would never find the boundary.
                $this->advancePeriod($subscriptionId);
            }

            $this->recordEvent(
                $subscriptionId,
                $state,
                $state,
                'cancellation revoked',
                null,
                ChangeReason::CustomerRequest,
                $reason,
            );

            $customerId = (string) $held->customer_id;

            $this->outbox->record(new OutboxEvent('subscription.changed', [
                'subscription_id' => $subscriptionId,
                'customer_id' => $customerId,
                'change' => 'cancellation_revoked',
                'reason' => ChangeReason::CustomerRequest->value,
                'customer_ref' => $this->customerRefFor($customerId),
            ]));
        });

        return $this->find($subscriptionId);
    }

    public function endExpiredTrials(): int
    {
        $due = $this->table('subscriptions')
            ->where('state', SubscriptionState::Trialing->value)
            ->whereNotNull('trial_end')
            ->where('trial_end', '<=', Date::now())
            ->pluck('id');

        return $this->sweep($due, fn (string $id): bool => $this->endOneTrial($id));
    }

    /**
     * What happens to one subscription when its trial runs out.
     *
     * A customer who asked not to be renewed gets no paid period at all: the
     * trial ending is exactly the moment billing would start, so that is when
     * the subscription ends. Activating them instead left an active
     * subscription on a period covering the free trial days — which the
     * billing run would have invoiced in full, and which proration then
     * priced as if those days had been charged for.
     */
    private function endOneTrial(string $subscriptionId): bool
    {
        $row = $this->row($subscriptionId);

        if ((bool) $row->cancel_at_period_end) {
            return $this->tryTransition(
                $subscriptionId,
                SubscriptionState::Canceled,
                'cancelled during the trial, so no paid period begins',
                SubscriptionState::Trialing,
                null,
                AuditActor::system(),
            );
        }

        return $this->tryTransition(
            $subscriptionId,
            SubscriptionState::Active,
            'trial ended',
            SubscriptionState::Trialing,
            // The first paid period starts when the trial ends, not when the
            // subscription was created — otherwise the first invoice covers a
            // period fourteen days shorter than it says, and
            // (subscription_id, period_start) is the billing run's
            // idempotency key, so the mismatch would be permanent.
            //
            // In the same write as the state, because a re-anchor that fails
            // after the transition committed leaves an active subscription on
            // the trial's period for ever: the next sweep looks for trialing
            // rows and this one is no longer trialing.
            $this->reanchorColumns(...),
            // The clock ended the trial, not whoever was holding the request
            // when it was noticed.
            AuditActor::system(),
        );
    }

    /**
     * How long the subscription was away: whole days, and the seconds over.
     *
     * Whole days of time actually elapsed, floored — not calendar days
     * crossed. Counting calendar days made a pause from 23:59 to 00:01 worth a
     * full day, and nothing limits how often a subscription may pause: one
     * minute every night pushed the boundary a day every night, and the
     * renewal never arrived. Seventy-five nights of service, no document, no
     * money.
     *
     * The seconds that do not make a day are carried on the row and added to
     * the next pause, so the rounding is exact over the subscription's life
     * rather than only over one pause. Flooring alone would have taken a day
     * from the customer on every pause, and pausing often is not abuse.
     *
     * Measured on the tenant's wall clock, not on absolute time: a customer
     * who pauses at midnight and returns at midnight thirty days later was
     * away thirty days, and a spring clock change must not make it twenty-nine
     * — the same reason the boundary itself moves with `addDays` in the zone.
     *
     * `max(0, …)` because two workers' clocks disagree and a tenant's zone can
     * change mid-pause. A negative shift would *shorten* the period, in the
     * worst case below its own start, where the ordering constraint answers
     * with a raw 500.
     *
     * @return array{days: int, remainder: int}
     */
    private function pauseShift(object $row, Carbon $resumedAt): array
    {
        $zone = $this->timezone();
        $wallClock = fn (Carbon $moment): Carbon => Carbon::parse(
            $moment->copy()->setTimezone($zone)->format('Y-m-d H:i:s'),
            'UTC',
        );

        $elapsed = max(0, (int) $wallClock(Carbon::parse((string) $row->paused_at))
            ->diffInSeconds($wallClock($resumedAt), absolute: false));

        $total = $elapsed + (int) ($row->pause_remainder_seconds ?? 0);

        return ['days' => intdiv($total, 86_400), 'remainder' => $total % 86_400];
    }

    /**
     * The period columns a subscription gets when it comes back from a pause.
     *
     * The end moves by the time away and the start does not — those days were
     * served and paid for. The anchor moves with the end, because the *next*
     * period is measured from the anchor, not from the boundary that just
     * passed: moving only the end gave the customer their ten days back and
     * then took them again as a full-price twenty-day month. Two periods, two
     * full fees, fifty-one days of service — exactly what the superseded rule
     * charged.
     *
     * The trial's end moves too when the trial had not run out yet, so a pause
     * never burns free days either. `paused_at` and `paused_from` are cleared
     * in the same write, because the check constraint holds the state and
     * those columns to each other.
     *
     * @param  array{days: int, remainder: int}  $shift
     * @return array<string, mixed>
     */
    private function periodAfterPause(object $row, array $shift): array
    {
        $zone = $this->timezone();
        $away = $shift['days'];
        $pausedAt = Carbon::parse((string) $row->paused_at)->setTimezone($zone);

        $columns = [];

        // The trial's clock stops too. Otherwise a pause burns free days the
        // customer never got to use, which is the same unfairness the decision
        // removed from the paid period — and the trial is the half where the
        // customer has not yet decided to stay.
        if ($row->trial_end !== null) {
            $trialEnd = Carbon::parse((string) $row->trial_end)->setTimezone($zone);

            if ($trialEnd->greaterThan($pausedAt)) {
                $columns['trial_end'] = $trialEnd->copy()->addDays($away)->utc();
            }
        }

        if ($away === 0) {
            // A pause shorter than a day — which the remainder carry makes
            // common — moves nothing. Re-anchoring anyway pinned a
            // subscription's renewal to whatever day its current boundary
            // happened to land on: a month-end anchor that had clamped to the
            // 28th stayed on the 28th for ever, three paid-for days a month,
            // and only ever in the customer's disfavour.
            return $columns + [
                'paused_at' => null,
                'paused_from' => null,
                'pause_remainder_seconds' => $shift['remainder'],
            ];
        }

        // `addDays` in the tenant's zone, so the boundary keeps its hour
        // across a clock change: adding elapsed seconds would leave a customer
        // who paused in March with a renewal an hour earlier for ever.
        $end = Carbon::parse((string) $row->current_period_end)->setTimezone($zone)->addDays($away);

        return $columns + [
            'current_period_end' => $end->copy()->utc(),
            // The anchor becomes the new boundary, the way a trial ending sets
            // it. Shifting the anchor by the same number of days instead left
            // it in a different month from the boundary — and the next period
            // is measured from the anchor's *day of the month*, so a thirty-day
            // pause bought a sixty-day period for one month's fee, and a
            // subscription anchored on the 31st got a one-day period at full
            // price. Keeping "the 31st" was lost anyway the moment the pause
            // moved the boundary off it.
            'anchor_at' => $end->copy()->utc(),
            // Cleared in the same write: the check constraint holds the state
            // and the moment to each other, and a running subscription must
            // not still say when it paused.
            'paused_at' => null,
            'paused_from' => null,
            'pause_remainder_seconds' => $shift['remainder'],
        ];
    }

    /**
     * The period columns a subscription gets when it becomes active, or none.
     *
     * Leaving a trial: the first paid period starts when the trial ends, and
     * from that moment rather than from the clock, so the value is the same
     * however often it is derived.
     *
     * Anything else whose period still covers trial days: anchored to the
     * trial's end, because the billable-period constraint refuses an active
     * row whose period starts inside its trial — and the trial sweep only
     * looks at `trialing` rows, so nothing else would ever repair it.
     *
     * Anything else: nothing moves. Re-anchoring a past_due subscription
     * recovering mid-cycle would throw its boundary forward over a period it
     * has not paid for yet.
     *
     * @return array<string, mixed>
     */
    private function periodOnActivation(object $row, bool $leavingTrial, bool $coversTrial): array
    {
        // A paused subscription never arrives here: transition() sends every
        // row with a `paused_at` to periodAfterPause(), and the check
        // constraint keeps the state and that column together.
        if ($leavingTrial) {
            return $this->reanchorColumns($row);
        }

        if (! $coversTrial) {
            return [];
        }

        // Activated while the period still covers trial days — a route into
        // `active` that did not come from `trialing`, so the re-anchor above
        // never ran. The billable-period constraint refuses this row, and the
        // trial sweep only looks at `trialing`, so nothing else would fix it.
        $trialEnd = $row->trial_end === null ? null : Carbon::parse((string) $row->trial_end);
        $from = Date::now();

        if ($trialEnd !== null && $trialEnd->greaterThan($from)) {
            $from = $trialEnd;
        }

        return $this->reanchorColumns($row, $from);
    }

    /**
     * The period columns a trial's end moves, or nothing.
     *
     * @return array<string, mixed>
     */
    private function reanchorColumns(object $row, ?Carbon $from = null): array
    {
        if ($row->trial_end === null && $from === null) {
            // Nothing to anchor to. A caller that names the moment itself —
            // a subscription coming back from a pause — does not need a trial
            // to have existed.
            return [];
        }

        if ((bool) $row->cancel_at_period_end) {
            // A cancelled trial never reaches here: the sweep ends it and
            // transition() refuses it. Kept because moving a boundary out from
            // under a cancellation would buy the customer a period nobody
            // agreed to, and this method is what any future caller would
            // reach for.
            return [];
        }

        $period = $this->periods->next(
            $from ?? Carbon::parse((string) $row->trial_end),
            (string) $row->billing_interval,
            (int) $row->interval_count,
            $this->timezone(),
        );

        return [
            'anchor_at' => $period->start,
            // The trial's own window is what closes here. Recording it keeps
            // the answer to "which period just ended" the same whether the
            // subscription left a trial or rolled a paid month — and the
            // derived version invented a window from before the subscription
            // existed, which `existedAt()` then had to catch after the fact.
            'previous_period_start' => $row->current_period_start,
            'current_period_start' => $period->start,
            'current_period_end' => $period->end,
        ];
    }

    public function endDueCancellations(): int
    {
        // The other half of "cancel at period end". Without it the flag is
        // read by nobody: the subscription stays active, keeps its
        // entitlement, and is billed again at the next boundary.
        $due = $this->table('subscriptions')
            ->where('cancel_at_period_end', true)
            ->whereNull('ended_at')
            ->where('current_period_end', '<=', Date::now())
            // The clock stopped, the boundary with it — but only for a pause
            // taken *inside* the period. Ending a subscription on a boundary
            // that has not arrived takes away days the customer has paid for;
            // skipping one whose boundary passed before the pause began left a
            // customer who had given notice unable to leave at all: no
            // `ended_at`, no `subscription.canceled` event, no deletion path.
            //
            // The same predicate the billing run selects by, so the two
            // sweeps cannot say opposite things about one row.
            ->where(function (Builder $query): void {
                $query->where('state', '!=', SubscriptionState::Paused->value)
                    ->orWhereColumn('paused_at', '>=', 'current_period_end');
            })
            ->pluck('id');

        return $this->sweep($due, fn (string $id): bool => $this->tryTransition(
            $id,
            SubscriptionState::Canceled,
            'cancellation at period end',
        ));
    }

    public function expireIncomplete(): int
    {
        $cutoff = Date::now()->subHours((int) Config::get('ventpay.subscriptions.incomplete_hours'));

        $due = $this->table('subscriptions')
            ->where('state', SubscriptionState::Incomplete->value)
            ->where('created_at', '<=', $cutoff)
            ->pluck('id');

        return $this->sweep($due, fn (string $id): bool => $this->tryTransition(
            $id,
            SubscriptionState::IncompleteExpired,
            'first payment never arrived',
            SubscriptionState::Incomplete,
        ));
    }

    /**
     * Brings a row whose trial is already over into the state the sweep would
     * have left it in, before this writer decides anything from it.
     *
     * Readers get the same answer derived, in {@see withTrialResolved()}. A
     * writer cannot settle for the derived view: it goes on to write period
     * columns, and writing them from values nobody can read leaves a period
     * that exists only in the table. So the two share one decision —
     * {@see endOneTrial()} — and this is where a writer commits it.
     *
     * Idempotent, and a no-op for every subscription that is not a trial past
     * its end.
     */
    private function endTrialIfOver(string $subscriptionId): void
    {
        $row = $this->row($subscriptionId);

        if ((string) $row->state !== SubscriptionState::Trialing->value) {
            return;
        }

        if ($row->trial_end === null || Carbon::parse((string) $row->trial_end)->greaterThan(Date::now())) {
            return;
        }

        $this->endOneTrial($subscriptionId);
    }

    public function changeNow(
        string $subscriptionId,
        string $planVersionId,
        ChangeReason $reason,
        ?int $quantity = null,
        ?string $note = null,
    ): SubscriptionRef {
        // Decided from the resolved view, written from the stored row. A
        // trial that ended before the sweep noticed still carries the trial's
        // period, and refusing on it answered 409 to a change /preview had
        // just priced — or, on a trial longer than one period, the reverse:
        // /preview said the change was free and this refused it.
        $subscription = $this->find($subscriptionId);
        $row = $this->row($subscriptionId);
        $state = $subscription->state;

        if ($state->isTerminal()) {
            throw ForbiddenTransition::between($state, $state);
        }

        if ($state === SubscriptionState::Paused) {
            // The clock is stopped, so there is no running period for the
            // change to belong to — and a paused phase does not prorate, so
            // recording one meant the difference was never charged at all.
            // Refused before any write: HUMAN-QUEUE #19 decides whether it
            // becomes possible, and refusing can be taken back.
            throw SubscriptionPaused::cannotChangePlan($subscriptionId);
        }

        // The same plan version is a seat-only change when the seats differ
        // (v1.33.0); with nothing different to say there is nothing to change.
        $seatOnly = (string) $row->plan_version_id === $planVersionId;
        $previousQuantity = $this->currentQuantity($subscriptionId);

        if ($seatOnly && ($quantity === null || $quantity === $previousQuantity)) {
            throw new InvalidArgumentException('That subscription is already on this plan version.');
        }

        if (! $this->catalogue->version($planVersionId)->isPublished()) {
            throw new InvalidArgumentException(
                "Plan version {$planVersionId} is not published, so nothing can move onto it."
            );
        }

        $this->assertSameProduct($subscriptionId, (string) $row->plan_version_id, $planVersionId);

        if ($state->hasDocumentForPeriod()
            && $subscription->currentPeriodEnd->lessThanOrEqualTo(Date::now())) {
            // Only where the period is invoiced. A trial longer than one
            // interval is legal, and its period ends while the trial runs on —
            // refusing there stopped a customer changing plan during a trial,
            // and answered 409 to a change /preview had just shown as free.
            //
            // The renewal sweep has not rolled this subscription forward yet,
            // so the change would be recorded outside every period the
            // subscription has. Proration's overlap filter then drops the
            // phase and the response says the change cost nothing, while
            // /preview refuses the same request with a 409. Two answers to one
            // question, and the free one is the one a customer acts on.
            throw new PeriodNotCurrent($subscription->currentPeriodStart, $subscription->currentPeriodEnd);
        }

        // A seat change keeps the derived price its phase was sold at; a move
        // onto another version asks the resolver afresh (HUMAN-QUEUE #178 (e)).
        $openPin = $this->openPhaseFxPin($subscriptionId);
        [$price, $fxPin] = $this->priceForPhase(
            $planVersionId,
            (string) $row->currency,
            (string) $row->billing_interval,
            (int) $row->interval_count,
            $seatOnly ? $openPin : null,
        );

        $quantity ??= $previousQuantity;
        $this->assertQuantity($quantity);

        // The seats are asked of the target price for every change, not only
        // a seat-only one (HUMAN-QUEUE #172, owner 2026-12-24, v1.34.1). A
        // plan change onto a flat price used to take any quantity as given,
        // and a flat phase with N seats is billed N times the flat fee — by
        // the billing run's subscription line and by the proration alike.
        // The quantity is the resolved one: an omitted quantity inherits the
        // seats the subscription has, and a flat price cannot carry them.
        SeatQuantity::assertAllowed($price->definition, $quantity);

        // Both sides of the change, because proration needs a periodic fee at
        // each end: the credit comes from the plan being left. Checking only
        // the target let a subscription move off a metered plan, write its
        // phase, tell the family on the outbox — and then be refused with a
        // 422 by the proration the controller reads back. A refused request
        // that happened anyway, and a period that could never be priced
        // afterwards.
        $this->assertProratable($price);
        $this->assertProratable($this->priceForPhase(
            (string) $row->plan_version_id,
            (string) $row->currency,
            (string) $row->billing_interval,
            (int) $row->interval_count,
            $openPin,
        )[0]);

        // After every refusal, so a request that ends in a refusal does not
        // also end a trial, re-anchor a period and put a subscription.changed
        // event on the outbox as a side effect of failing. Re-read
        // afterwards, because it is exactly the period columns below that it
        // moves.
        $this->endTrialIfOver($subscriptionId);
        $row = $this->row($subscriptionId);

        $now = Date::now();

        // The phase this opens is pinned to a country by the one rule the
        // preview asks as well (ADR 0008 6.): the same version keeps the pin,
        // another version resolves the confirmed country now.
        $priceCountry = $this->countryForNewPhase($row, $planVersionId);

        $this->database->connection()->transaction(function () use (
            $subscriptionId, $planVersionId, $price, $quantity, $reason, $note, $now, $row, $seatOnly, $previousQuantity, $priceCountry, $fxPin
        ): void {
            // The subscription row is held, and the seats re-read under it —
            // for every immediate change, not only a seat-only one. Two writers
            // racing leave the plan, the state and the version as they were, so
            // the conditional update below cannot tell them apart: a seat change
            // and a plan change that inherits "the seats it has" would both
            // close the same phase, and the plan change would open its new one
            // on the OLD seat count — undoing the seat change it never saw.
            $this->table('subscriptions')->where('id', $subscriptionId)->lockForUpdate()->first();

            if ($this->currentQuantity($subscriptionId) !== $previousQuantity) {
                throw new ConcurrentStateChange($subscriptionId, SubscriptionState::from((string) $row->state));
            }

            // Conditional on the version we decided from: two changes racing
            // would otherwise both close the same phase and leave two open.
            // And on the state, because the terminal check above ran on a row
            // read outside this transaction: a cancellation committed since
            // then moves neither the id nor the version, so without this the
            // update goes through and opens a phase on a dead subscription.
            $moved = $this->table('subscriptions')
                ->where('id', $subscriptionId)
                ->where('plan_version_id', (string) $row->plan_version_id)
                ->where('state', (string) $row->state)
                ->update(['plan_version_id' => $planVersionId, 'updated_at' => $now]);

            if ($moved === 0) {
                throw new ConcurrentStateChange($subscriptionId, SubscriptionState::from((string) $row->state));
            }

            // The customer just said what they want now, which supersedes what
            // they asked for at the boundary. Left standing, the pending
            // schedule would move them back at the next sweep — and it carries
            // an earlier effective_at than this phase, so it would also try to
            // close this phase before it began. cancel() revokes for the same
            // reason.
            $this->revokePendingSchedules($subscriptionId, 'superseded by an immediate change');

            $this->table('subscription_items')->where('subscription_id', $subscriptionId)->delete();

            $this->table('subscription_items')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'subscription_id' => $subscriptionId,
                'price_id' => $price->id,
                'quantity' => $quantity,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // The phase boundary is what proration is computed from, on both
            // the preview path and the billing run's.
            $hadOpenPhase = $this->table('subscription_phases')
                ->where('subscription_id', $subscriptionId)
                ->whereNull('ended_at')
                ->exists();

            // Closed only if it still carries the seats this change decided
            // from — the lock above already says so, and this says it again
            // where the phase is written.
            $closed = $this->table('subscription_phases')
                ->where('subscription_id', $subscriptionId)
                ->whereNull('ended_at')
                ->where('quantity', $previousQuantity)
                ->update(['ended_at' => $now, 'updated_at' => $now]);

            if ($hadOpenPhase && $closed === 0) {
                throw new ConcurrentStateChange($subscriptionId, SubscriptionState::from((string) $row->state));
            }

            $this->table('subscription_phases')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'subscription_id' => $subscriptionId,
                'plan_version_id' => $planVersionId,
                'quantity' => $quantity,
                'started_at' => $now,
                'prorates' => $this->proratesAt($row, $now),
                'price_country' => $priceCountry,
                ...$this->fxPinColumns($fxPin),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // The change is a plan change, not a state change, so it gets its
            // own event row rather than one from applyTransition().
            $this->recordEvent(
                $subscriptionId,
                SubscriptionState::from((string) $row->state),
                SubscriptionState::from((string) $row->state),
                ($seatOnly ? 'seats changed: ' : 'plan changed: ').$reason->value,
                null,
                $reason,
                $note,
            );

            $customerId = (string) $row->customer_id;

            $this->outbox->record(new OutboxEvent('subscription.changed', [
                'subscription_id' => $subscriptionId,
                'customer_id' => $customerId,
                'change' => $seatOnly ? 'quantity' : 'plan_version',
                'plan_version_id' => $planVersionId,
                'effective' => 'immediately',
                'customer_ref' => $this->customerRefFor($customerId),
                // Additive (v1.33.0): the seats the subscription now has.
                'quantity' => $quantity,
            ]));

            $this->audit->record(
                action: $seatOnly ? 'subscription.quantity_changed' : 'subscription.changed_now',
                resourceType: 'subscription',
                resourceId: $subscriptionId,
                actor: $this->actors->actor(),
                changes: [
                    ...$this->fxPinAudit($fxPin),
                    'from_plan_version_id' => (string) $row->plan_version_id,
                    'to_plan_version_id' => $planVersionId,
                    // The code, never the note: the audit log has no deletion
                    // path, and the note does.
                    'reason' => $reason->value,
                    'quantity' => $quantity,
                    ...($seatOnly ? ['from_quantity' => $previousQuantity] : []),
                ],
            );
        });

        return $this->find($subscriptionId);
    }

    /**
     * The seats a change should carry when the caller did not say.
     *
     * "However many it has now" is the only thing an omitted quantity can
     * mean. Read from the open phase rather than from the item, because the
     * phase is what proration measures across and the two must not be able to
     * disagree.
     */
    /**
     * A quantity a change may carry.
     *
     * The rule lived only in the HTTP validator, so anything that was not a
     * request — a console script, a job, another module — could write a phase
     * with no seats on it: nothing to bill, nothing to credit, and a customer
     * silently holding zero licences. That is the shape the omitted-quantity
     * bug had, and it should not be reachable a second way.
     */
    /**
     * Refuses a change onto a price that cannot be split by day.
     *
     * Asked here, before anything is written, rather than where the splitting
     * happens. The controller reads the proration back after the change has
     * committed, so a refusal raised there reached the caller as a 400 while
     * the plan had already moved, the item had been replaced, a phase had
     * opened and the family had been told on the outbox. A request that ends
     * in a refusal must not also have happened.
     */
    private function assertProratable(PriceRef $price): void
    {
        if (! $price->definition->model->isProratableByDay()) {
            throw new NotProratableByDay($price->planVersionId, $price->definition->model);
        }
    }

    private function assertQuantity(int $quantity): void
    {
        if ($quantity < 1) {
            throw new InvalidArgumentException('A subscription change needs a quantity of at least one.');
        }
    }

    private function assertSameProduct(string $subscriptionId, string $from, string $to): void
    {
        $products = $this->catalogue->productKeysOf([$from, $to]);

        if (($products[$from] ?? null) !== ($products[$to] ?? null)) {
            throw PlanOfAnotherProduct::make($subscriptionId, $to);
        }
    }

    private function currentQuantity(string $subscriptionId): int
    {
        $quantity = $this->table('subscription_phases')
            ->where('subscription_id', $subscriptionId)
            ->whereNull('ended_at')
            ->value('quantity');

        return $quantity === null ? 1 : (int) $quantity;
    }

    public function scheduleChange(string $subscriptionId, string $planVersionId, ?int $quantity = null): string
    {
        $row = $this->row($subscriptionId);

        if (! $this->catalogue->version($planVersionId)->isPublished()) {
            // A draft's price can still change. Scheduling a move onto one
            // would mean agreeing to something that is not settled yet.
            throw new InvalidArgumentException(
                "Plan version {$planVersionId} is not published, so nothing can be scheduled onto it."
            );
        }

        $this->assertSameProduct($subscriptionId, (string) $row->plan_version_id, $planVersionId);

        // The boundary as every reader sees it. Nothing is written to the
        // subscription here — a request to schedule something for later has no
        // business ending a trial — but the moment it schedules for has to be
        // the one the customer was quoted.
        $subscription = $this->find($subscriptionId);

        if ($subscription->state->isTerminal()) {
            // preview() and changeNow() both refuse this; scheduling was the
            // one writer that did not. It wrote an audit row and took the
            // subscription's single pending slot on a subscription that has
            // ended — and the sweep then applied it, moving the plan version
            // and the item on something nobody can use.
            throw ForbiddenTransition::between($subscription->state, $subscription->state);
        }

        if ($subscription->cancelAtPeriodEnd) {
            // There is no next period to change at: the boundary this would be
            // scheduled for is when the subscription ends.
            throw new InvalidArgumentException(
                'That subscription ends at the period boundary, so nothing can be scheduled for it.'
            );
        }

        $boundary = $subscription->currentPeriodEnd;

        $quantity ??= $this->currentQuantity($subscriptionId);
        $this->assertQuantity($quantity);

        // Nor a refusal for scheduling the same plan version with a
        // different quantity, which changeNow() and preview() both give: a
        // seat change at the boundary costs a full period at the new count
        // and needs no proration either. That is the rule, stated rather than
        // fallen into — mid-period seat changes wait for their own packet
        // because they need proration; boundary ones do not.
        //
        // No proration check here, unlike changeNow(). A change that takes
        // effect exactly at a boundary is never prorated — the phase opens
        // where the period does, so there is no pair to split — which makes
        // this the way a move onto or off a usage-priced plan can still be
        // made. Refusing it would remove the capability and buy nothing.
        // The price is still looked up, because a version with no price in
        // this currency and interval cannot be scheduled at all.
        //
        // And its seats are asked of it (HUMAN-QUEUE #172, v1.34.1): the
        // phase this opens at the boundary is the "previous" phase of the next
        // mid-period change, so a flat or metered price carrying several
        // seats here would reach the proration the same way /change did.
        SeatQuantity::assertAllowed($this->priceForPhase(
            $planVersionId,
            $subscription->currency,
            $subscription->billingInterval,
            $subscription->intervalCount,
            // The same version keeps the pin it has: the seat change at the
            // boundary needs neither a rate nor the tenant's switch.
            $subscription->planVersionId === $planVersionId ? $this->openPhaseFxPin($subscriptionId) : null,
        )[0]->definition, $quantity);

        $id = (string) Str::uuid();
        $now = Date::now();

        $this->table('subscription_schedules')->insert([
            'id' => $id,
            'tenant_id' => $this->tenants->id(),
            'subscription_id' => $subscriptionId,
            'plan_version_id' => $planVersionId,
            'quantity' => $quantity,
            // At the period boundary, not now: a change mid-period is a
            // proration question, and that is M1.3.
            //
            // From the resolved view, not the stored row. A trial that ended
            // before the sweep noticed still carries the trial's boundary, and
            // scheduling against it put the change a fortnight inside the new
            // period — the customer was told the switch happens at renewal and
            // costs nothing, and instead got moved early and prorated for it.
            'effective_at' => $boundary,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: 'subscription.change_scheduled',
            resourceType: 'subscription',
            resourceId: $subscriptionId,
            actor: $this->actors->actor(),
            changes: [
                'schedule_id' => $id,
                'plan_version_id' => $planVersionId,
                'quantity' => $quantity,
                'effective_at' => $boundary->toIso8601String(),
            ],
        );

        return $id;
    }

    public function revokeSchedule(string $scheduleId): void
    {
        $schedule = $this->table('subscription_schedules')->where('id', $scheduleId)->first();

        if ($schedule === null) {
            throw new InvalidArgumentException("No schedule {$scheduleId} in this tenant.");
        }

        if ($schedule->applied_at !== null) {
            throw new InvalidArgumentException('That change has already been applied.');
        }

        // The predicate stays on the UPDATE. Checked only in PHP, a schedule
        // applied between the read and the write would be marked revoked as
        // well, and the constraint forbidding both raises a 500 — exactly at
        // the boundary where the two fall due together.
        $revoked = $this->table('subscription_schedules')
            ->where('id', $scheduleId)
            ->whereNull('applied_at')
            ->whereNull('revoked_at')
            ->update(['revoked_at' => Date::now(), 'updated_at' => Date::now()]);

        if ($revoked === 0) {
            throw new InvalidArgumentException('That change has already been applied.');
        }

        $this->audit->record(
            action: 'subscription.change_revoked',
            resourceType: 'subscription',
            resourceId: (string) $schedule->subscription_id,
            actor: $this->actors->actor(),
            changes: ['schedule_id' => $scheduleId],
        );
    }

    public function applyDueSchedules(): int
    {
        $due = $this->table('subscription_schedules')
            ->whereNull('applied_at')
            ->whereNull('revoked_at')
            ->where('attempts', '<', (int) Config::get('ventpay.subscriptions.max_schedule_attempts'))
            ->where('effective_at', '<=', Date::now())
            // Not while the subscription is paused: the change was scheduled
            // for a boundary, and the boundary stopped with the clock.
            // Applying it anyway put the customer on a plan they were not
            // using, and — because a paused subscription's phase does not
            // prorate — nobody ever priced the difference. One document for a
            // seventy-day month, at the old plan's price.
            ->whereNotIn('subscription_id', function (Builder $paused): void {
                $paused->from('subscriptions')
                    ->select('id')
                    ->where('state', SubscriptionState::Paused->value);
            })
            // In the order the changes were meant to happen. Unordered, a
            // backlog of two due schedules could apply the older one last:
            // it closes the newer phase at a moment before that phase began,
            // and the older plan silently overwrites the newer one.
            ->orderBy('effective_at')
            ->orderBy('id')
            ->get();

        return $this->sweep(
            $due,
            fn (object $schedule): bool => $this->applySchedule($schedule),
            function (object $schedule, Throwable $e): void {
                $this->recordScheduleFailure($schedule, $e);
            },
        );
    }

    /**
     * Counts one failed attempt, and gives up out loud once there have been
     * enough of them.
     *
     * Written on its own connection-level statement after the rollback, not
     * inside the failed transaction — that transaction took the count with it
     * when it went back, which is exactly how the sweep came to retry the same
     * row for ever.
     */
    private function recordScheduleFailure(object $schedule, Throwable $e): void
    {
        $limit = (int) Config::get('ventpay.subscriptions.max_schedule_attempts');

        $attempts = (int) $this->table('subscription_schedules')
            ->where('id', (string) $schedule->id)
            ->value('attempts') + 1;

        $this->table('subscription_schedules')->where('id', (string) $schedule->id)->update([
            'attempts' => $attempts,
            'last_attempt_at' => Date::now(),
            // The class, never the message: a QueryException's carries the
            // statement with its bindings interpolated, and this column is
            // read by people.
            'last_error' => $e::class,
            'updated_at' => Date::now(),
        ]);

        if ($attempts < $limit) {
            return;
        }

        // Revoked, not merely stopped. Left pending, the row keeps the one
        // slot the partial unique index allows, and every later
        // scheduleChange() on this subscription fails on it — a raw unique
        // violation, which reaches the customer as a 500.
        $this->table('subscription_schedules')->where('id', (string) $schedule->id)->update([
            'revoked_at' => Date::now(),
            'updated_at' => Date::now(),
        ]);

        $this->audit->record(
            action: 'subscription.change_abandoned',
            resourceType: 'subscription',
            resourceId: (string) $schedule->subscription_id,
            actor: $this->actors->actor(),
            changes: [
                'schedule_id' => (string) $schedule->id,
                'attempts' => $attempts,
                'last_error' => $e::class,
            ],
        );
    }

    /**
     * Runs one sweep item at a time, and keeps going.
     *
     * A single subscription that was activated by a request between the query
     * and the write raises a ForbiddenTransition — and unhandled, that
     * exception ends the whole sweep, taking every tenant after it with it,
     * silently. The count is of what actually moved, not of what was found.
     *
     * @param  iterable<mixed>  $items
     * @param  callable(mixed): bool  $handle
     * @param  (callable(mixed, Throwable): void)|null  $onFailure
     */
    private function sweep(iterable $items, callable $handle, ?callable $onFailure = null): int
    {
        $moved = 0;

        foreach ($items as $item) {
            try {
                if ($handle(is_object($item) ? $item : (string) $item)) {
                    $moved++;
                }
            } catch (Throwable $e) {
                if ($onFailure !== null) {
                    try {
                        // After the rollback, so the count survives the
                        // failure that caused it. Inside, it would roll back
                        // too — and an attempt that is not counted is an
                        // hourly retry for ever.
                        $onFailure($item, $e);
                    } catch (Throwable $handlerFailure) {
                        // The handler writes to the same database that just
                        // rejected the item, so it can fail the same way. The
                        // promise this method makes is that one bad item does
                        // not take the rest of the sweep — every tenant after
                        // it — with it, and that promise cannot depend on the
                        // bookkeeping succeeding.
                        Log::warning('ventPay subscription sweep could not record a failure.', [
                            'exception' => $handlerFailure::class,
                            'trace_id' => $this->trace->id(),
                        ]);
                    }
                }

                // The class and nothing else. A QueryException's message
                // carries the statement with its bindings interpolated, and a
                // sweep's log is not a place for customer data — today the
                // bindings happen to be ids, which is luck, not a rule.
                Log::warning('ventPay subscription sweep skipped one item.', [
                    'exception' => $e::class,
                    'trace_id' => $this->trace->id(),
                    // The id, because without it a partial failure is
                    // invisible; a tenant-scoped uuid carries nothing about a
                    // person. The message stays out: a QueryException's
                    // carries the statement with its bindings.
                    'item' => is_object($item) ? ($item->id ?? null) : $item,
                ]);
            }
        }

        return $moved;
    }

    /**
     * A transition that tolerates the row having moved on already.
     */
    /**
     * @param  (callable(object): array<string, mixed>)|null  $extraColumns  computed from the row it read
     */
    private function tryTransition(
        string $subscriptionId,
        SubscriptionState $to,
        string $reason,
        ?SubscriptionState $expected = null,
        ?callable $extraColumns = null,
        ?AuditActor $actor = null,
    ): bool {
        $row = $this->row($subscriptionId);
        $state = SubscriptionState::from((string) $row->state);

        if ($expected !== null && $state !== $expected) {
            // Something else got there first — a payment, a cancellation. Not
            // an error; the sweep's job is already done.
            return false;
        }

        $this->applyTransition(
            $subscriptionId,
            $to,
            $reason,
            $extraColumns === null ? [] : $extraColumns($row),
            $actor,
        );

        return true;
    }

    private function applySchedule(object $schedule): bool
    {
        $now = Date::now();
        // The moment the change was scheduled for, not the moment the sweep
        // happened to run. An hourly sweep opening the phase at 00:15 puts the
        // boundary a quarter of an hour inside the new period, and proration
        // then bills a whole period's credit and charge for a change that was
        // supposed to cost nothing.
        $effectiveAt = Carbon::parse((string) $schedule->effective_at);

        return (bool) $this->database->connection()->transaction(function () use ($schedule, $now, $effectiveAt): bool {
            // The subscription row first, then the schedule — the same order
            // changeNow() takes them in. Reversed, the two paths hold one
            // lock each and wait for the other's: a deadlock, and with no
            // retry the customer gets a 500 at the moment they change plan.
            $this->table('subscriptions')
                ->where('id', (string) $schedule->subscription_id)
                ->lockForUpdate()
                ->first();

            // Re-read inside the transaction and take the row: two sweeps
            // running at once would otherwise both apply it, closing each
            // other's phase and sending the event twice.
            $claimed = $this->table('subscription_schedules')
                ->where('id', (string) $schedule->id)
                ->whereNull('applied_at')
                ->whereNull('revoked_at')
                ->update(['applied_at' => $now, 'updated_at' => $now]);

            if ($claimed === 0) {
                return false;
            }

            $subscriptionId = (string) $schedule->subscription_id;
            $subscription = $this->row($subscriptionId);

            if ((string) $subscription->state === SubscriptionState::Paused->value) {
                // Paused between the sweep's select and this transaction. The
                // select excluded paused rows, so this condition was part of
                // choosing the work and has to be restated where the work is
                // done — the same rule every other write in this class follows.
                //
                // The claim is released rather than revoked, and no exception
                // is raised: recordScheduleFailure() gives up on a schedule
                // after enough attempts and revokes it, so throwing here would
                // quietly delete the customer's change after a few sweeps. It
                // comes back on its own once the subscription resumes, moved
                // to the boundary the pause put it on.
                $this->table('subscription_schedules')->where('id', (string) $schedule->id)->update([
                    'applied_at' => null,
                    'updated_at' => $now,
                ]);

                return false;
            }

            if ($this->toRef($subscription)->state->isTerminal()) {
                // The subscription ended before its change came due — the
                // sweep cancels both in the same hour. Applying it would open
                // a phase on a dead subscription, and a phase is what the
                // billing run reads. Revoked, not applied: it never happened.
                $this->table('subscription_schedules')->where('id', (string) $schedule->id)->update([
                    'applied_at' => null,
                    'revoked_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->audit->record(
                    action: 'subscription.change_revoked',
                    resourceType: 'subscription',
                    resourceId: $subscriptionId,
                    actor: $this->actors->actor(),
                    changes: ['schedule_ids' => [(string) $schedule->id], 'cause' => 'subscription ended'],
                );

                return false;
            }

            // Before anything is written. A schedule can fall behind a phase
            // opened after it was made — the customer changed plan themselves
            // in the meantime. Closing that phase at the schedule's moment leaves an
            // interval that runs backwards, which the overlap filter then
            // drops entirely — the change disappears instead of being wrong
            // loudly.
            $openPhase = $this->table('subscription_phases')
                ->where('subscription_id', $subscriptionId)
                ->whereNull('ended_at')
                ->first();

            if ($openPhase !== null
                && Carbon::parse((string) $openPhase->started_at)->greaterThan($effectiveAt)) {
                $this->table('subscription_schedules')->where('id', (string) $schedule->id)->update([
                    'applied_at' => null,
                    'revoked_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->audit->record(
                    action: 'subscription.change_revoked',
                    resourceType: 'subscription',
                    resourceId: $subscriptionId,
                    actor: $this->actors->actor(),
                    changes: [
                        'schedule_ids' => [(string) $schedule->id],
                        'cause' => 'a later phase already began',
                    ],
                );

                return false;
            }

            $priceCountry = $this->countryForNewPhase($subscription, (string) $schedule->plan_version_id);

            // The price the new version carries for what this subscription
            // already agreed to: same currency, same interval. Without moving
            // the item too, the subscription would say one version and its
            // item would point at the old version's price — and the billing
            // run would charge whichever of the two it happened to read.
            //
            // A derived price is derived NOW, at the boundary, and pinned on the
            // phase this opens (HUMAN-QUEUE #178 (e)); the same version keeps
            // the pin it has.
            [$price, $fxPin] = $this->priceForPhase(
                (string) $schedule->plan_version_id,
                (string) $subscription->currency,
                (string) $subscription->billing_interval,
                (int) $subscription->interval_count,
                (string) $subscription->plan_version_id === (string) $schedule->plan_version_id && $openPhase !== null
                    ? $this->fxPinOf($openPhase)
                    : null,
                // The rate of the day the change takes effect, not of the day a
                // late sweep happens to run: the customer is sold the boundary's price.
                $effectiveAt->copy()->setTimezone('Europe/Budapest')->toDateString(),
            );

            // Every condition the re-read checked, restated here. READ
            // COMMITTED means a cancellation committed after that read is
            // invisible to it, and an unconditional update would then open a
            // phase on a dead subscription — which is what the billing run
            // reads.
            $moved = $this->table('subscriptions')
                ->where('id', $subscriptionId)
                ->where('state', (string) $subscription->state)
                ->update([
                    'plan_version_id' => (string) $schedule->plan_version_id,
                    'updated_at' => $now,
                ]);

            if ($moved === 0) {
                throw new ConcurrentScheduleApply($subscriptionId);
            }

            $this->table('subscription_items')->where('subscription_id', $subscriptionId)->delete();

            $this->table('subscription_items')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'subscription_id' => $subscriptionId,
                'price_id' => $price->id,
                'quantity' => (int) $schedule->quantity,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->table('subscription_phases')
                ->where('subscription_id', $subscriptionId)
                ->whereNull('ended_at')
                ->update(['ended_at' => $effectiveAt, 'updated_at' => $now]);

            $this->table('subscription_phases')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'subscription_id' => $subscriptionId,
                'plan_version_id' => (string) $schedule->plan_version_id,
                'quantity' => (int) $schedule->quantity,
                'started_at' => $effectiveAt,
                'prorates' => $this->proratesAt($subscription, $effectiveAt),
                // Resolved at the boundary the change takes effect (ADR 0008
                // 6.): the confirmed country NOW, from the row as it was
                // before this moved it onto the scheduled version.
                'price_country' => $priceCountry,
                ...$this->fxPinColumns($fxPin),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $customerId = (string) $subscription->customer_id;

            $this->outbox->record(new OutboxEvent('subscription.changed', [
                'subscription_id' => $subscriptionId,
                'customer_id' => $customerId,
                'change' => 'plan_version',
                'plan_version_id' => (string) $schedule->plan_version_id,
                'customer_ref' => $this->customerRefFor($customerId),
            ]));

            $this->audit->record(
                action: 'subscription.schedule_applied',
                resourceType: 'subscription',
                resourceId: $subscriptionId,
                actor: $this->actors->actor(),
                changes: [
                    ...$this->fxPinAudit($fxPin),
                    'schedule_id' => (string) $schedule->id,
                    'plan_version_id' => (string) $schedule->plan_version_id,
                    'price_id' => $price->id,
                ],
            );

            return true;
        });
    }

    /**
     * Writes one line of the subscription's history.
     *
     * The coded reason has no default. Defaulted to `system`, every
     * cancellation a customer asked for was recorded as something the system
     * did — false, in a table with no UPDATE privilege, so false for ever.
     * It is the same shape as the quantity that defaulted to one and
     * cancelled nine seats: a default deciding a meaning nobody stated.
     */
    private function recordEvent(
        string $subscriptionId,
        ?SubscriptionState $from,
        SubscriptionState $to,
        string $reason,
        ?AuditActor $actor,
        ChangeReason $code,
        ?string $note = null,
    ): void {
        $actor ??= $this->actors->actor();

        $this->table('subscription_events')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenants->id(),
            'subscription_id' => $subscriptionId,
            'from_state' => $from?->value,
            'to_state' => $to->value,
            'reason' => $reason,
            'reason_code' => $code->value,
            // Whatever a person wanted to add, kept apart from the trail so
            // that deleting it on request leaves the history standing.
            'note' => $note,
            'actor_type' => $actor->type,
            'actor_id' => $actor->id,
            'occurred_at' => Date::now(),
            'created_at' => Date::now(),
        ]);
    }

    private function iso(mixed $moment): ?string
    {
        return $moment instanceof Carbon ? $moment->toIso8601String() : null;
    }

    private function eventNameFor(SubscriptionState $to): string
    {
        return $to === SubscriptionState::Canceled ? 'subscription.canceled' : 'subscription.changed';
    }

    private function timezone(): string
    {
        // Through Platform's contract: the tenants table is Platform's, and
        // reading it here is the same boundary crossing as reading the
        // catalogue's prices was — invisible to an import check, and just as
        // real.
        return $this->tenantDirectory->timezone();
    }

    /**
     * The family app's OWN reference for a customer — `customer_id` names our
     * record, not theirs (M6 family-integration).
     *
     * Takes the id, not the subscription: every call site already holds the
     * row a state change reads and writes against (`row()`'s result, or the
     * lock a resume takes), and `customer_id` never changes on it. Reading it
     * a second time — once for `customer_id` and again inside this method for
     * `customer_ref` — was two SELECTs a `subscription.changed` payload has
     * no reason to cost, and `applyDueSchedules()` pays it once per due
     * schedule in the sweep, not once in the whole request.
     *
     * Through the Customers contract, not the table: the module boundary is
     * crossed by a Domain query, never by reading another module's columns
     * directly. Null when the customer carries no reference, published as-is
     * rather than guessed at.
     */
    private function customerRefFor(string $customerId): ?string
    {
        return $this->customers->externalRefOf($customerId);
    }

    private function row(string $subscriptionId): object
    {
        $row = $this->table('subscriptions')->where('id', $subscriptionId)->first();

        if ($row === null) {
            throw new InvalidArgumentException("No subscription {$subscriptionId} in this tenant.");
        }

        return $row;
    }

    /**
     * A row whose trial is already over, read as though the sweep had run.
     *
     * The sweep runs hourly, so between a trial ending and it being noticed
     * the stored row says `trialing` and still carries the period the trial
     * was in. Reading money out of that row gives a different answer from
     * reading it a minute later: `/preview` said the change was free while
     * `/change` recorded a whole period's difference, in the same second.
     *
     * Derived, not written. A read that writes is a read that cannot be
     * trusted to be one — and one writer bringing the row up to date only
     * works while every writer does, which `transition()` on the public
     * contract did not. The values here are the ones `endExpiredTrials()`
     * would commit, from the same calculator, so nothing diverges when it
     * finally does.
     */
    private function withTrialResolved(object $row): object
    {
        if ((string) $row->state !== SubscriptionState::Trialing->value) {
            return $row;
        }

        if ($row->trial_end === null || Carbon::parse((string) $row->trial_end)->greaterThan(Date::now())) {
            return $row;
        }

        $resolved = clone $row;

        if ((bool) $row->cancel_at_period_end) {
            // The customer asked not to be billed, and a trial ending is
            // exactly when billing would start. Nothing is re-anchored,
            // because there is no paid period coming.
            $resolved->state = SubscriptionState::Canceled->value;

            return $resolved;
        }

        $resolved->state = SubscriptionState::Active->value;

        foreach ($this->reanchorColumns($row) as $column => $value) {
            $resolved->{$column} = $value;
        }

        return $resolved;
    }

    private function toRef(object $row): SubscriptionRef
    {
        $row = $this->withTrialResolved($row);

        return new SubscriptionRef(
            id: (string) $row->id,
            customerId: (string) $row->customer_id,
            planVersionId: (string) $row->plan_version_id,
            state: SubscriptionState::from((string) $row->state),
            currency: (string) $row->currency,
            billingInterval: (string) $row->billing_interval,
            intervalCount: (int) $row->interval_count,
            anchorAt: Carbon::parse((string) $row->anchor_at),
            previousPeriodStart: $row->previous_period_start === null
                ? null
                : Carbon::parse((string) $row->previous_period_start),
            currentPeriodStart: Carbon::parse((string) $row->current_period_start),
            currentPeriodEnd: Carbon::parse((string) $row->current_period_end),
            trialEnd: $row->trial_end === null ? null : Carbon::parse((string) $row->trial_end),
            cancelAtPeriodEnd: (bool) $row->cancel_at_period_end,
            endedAt: $row->ended_at === null ? null : Carbon::parse((string) $row->ended_at),
            billedThrough: $row->billed_through === null ? null : Carbon::parse((string) $row->billed_through),
            advanceBilledPeriodStart: $row->advance_billed_period_start === null
                ? null
                : Carbon::parse((string) $row->advance_billed_period_start),
            canceledAt: ($row->canceled_at ?? null) === null ? null : Carbon::parse((string) $row->canceled_at),
        );
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Infrastructure\Query;

use App\Modules\Catalog\Domain\FxPricePin;
use App\Modules\Subscriptions\Domain\Contracts\SubscriptionReportQuery;
use App\Modules\Subscriptions\Domain\Query\RecurringCharge;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * The reporting read side of subscriptions.
 *
 * Which states carry revenue is NOT decided here: it is
 * `SubscriptionState::hasDocumentForPeriod()`, the same answer the billing run
 * uses to decide whether a period gets a document. Writing `where state in
 * ('active','past_due')` would be that decision made a second time, in a file
 * nobody looks at when the first one changes — and the two would drift the day
 * somebody decides `unpaid` still owes for the period it has.
 *
 * A trial is therefore not revenue. It is the most common way a run rate
 * lies, and the rule that excludes it is the same rule that stops a trial
 * being invoiced.
 *
 * Movement and history come from `subscription_events`, which is complete from
 * birth — creation writes an event with a null `from_state` — so the state at
 * any past moment is the `to_state` of the last event at or before it. That is
 * a fact in the table rather than a figure derived from today's counts.
 */
final readonly class DatabaseSubscriptionReportQuery implements SubscriptionReportQuery
{
    /**
     * What `latestPhase()` selects, as the select list of the item queries.
     *
     * THE PIN IS PER SUBSCRIPTION, NOT PER ITEM: `subscription_phases` carries
     * one pinned price (country, source, amount) for the subscription, and every
     * item of it is joined to the same phase. That is exact while a subscription
     * has ONE item — which is what the catalogue sells today. A multi-item
     * subscription needs the pin per item first; until then the reports would
     * value the second item at the first's pin.
     */
    private const PHASE_COLUMNS = [
        'phase.phase_plan_version_id', 'phase.phase_price_country', 'phase.phase_price_source',
        'phase.phase_price_amount_minor', 'phase.phase_price_currency', 'phase.phase_price_base_currency',
        'phase.phase_price_fx_rate_ids', 'phase.phase_price_fx_quote_date',
    ];

    public function __construct(private DatabaseManager $database) {}

    public function recurringCharges(): iterable
    {
        $chunk = 500;
        $after = null;

        while (true) {
            $rows = $this->database->connection()
                ->table('subscription_items')
                ->join('subscriptions', 'subscriptions.id', '=', 'subscription_items.subscription_id')
                ->leftJoinLateral($this->latestPhase(), 'phase')
                ->whereIn('subscriptions.state', self::payingStates())
                // Keyset, not offset: rows are inserted while a long report
                // reads, and an offset page would shift under it — silently
                // dropping charges out of a total that nothing would flag.
                ->when($after !== null, fn ($q) => $q->where('subscription_items.id', '>', $after))
                ->select([
                    'subscription_items.id',
                    'subscription_items.subscription_id',
                    'subscription_items.price_id',
                    'subscription_items.quantity',
                    'subscriptions.state',
                    'subscriptions.currency',
                    'subscriptions.billing_interval',
                    'subscriptions.interval_count',
                    'subscriptions.cancel_at_period_end',
                    ...self::PHASE_COLUMNS,
                ])
                ->orderBy('subscription_items.id')
                ->limit($chunk)
                ->get();

            if ($rows->isEmpty()) {
                return;
            }

            foreach ($rows as $row) {
                yield $this->charge($row);
            }

            $after = (string) $rows->last()->id;

            if ($rows->count() < $chunk) {
                return;
            }
        }
    }

    public function countsByState(): array
    {
        // Every state present, including the empty ones. A dashboard that
        // hides a zero cannot be read as "none in that state" — the reader
        // cannot tell it from a state nobody implemented.
        $counts = [];

        foreach (SubscriptionState::cases() as $state) {
            $counts[$state->value] = 0;
        }

        $rows = $this->database->connection()
            ->table('subscriptions')
            ->selectRaw('state, count(*) as total')
            ->groupBy('state')
            ->get();

        foreach ($rows as $row) {
            $counts[(string) $row->state] = (int) $row->total;
        }

        return $counts;
    }

    public function payingAt(Carbon $moment): int
    {
        // The last event at or before the moment, per subscription, and
        // whether the state it left behind carries revenue. `distinct on` does
        // this in one pass; the alternative — a correlated max() — reads the
        // table twice and answers the same question.
        $latest = $this->database->connection()
            ->table('subscription_events')
            ->selectRaw('distinct on (subscription_id) subscription_id, to_state')
            // Strictly before. The window is [from, to), so an activation
            // landing exactly on `from` belongs to the arrivals — counted in
            // the base as well it would be counted twice, and period
            // boundaries are anchored to midnight, which is also where a
            // window is usually asked to start.
            ->where('occurred_at', '<', $moment)
            ->orderBy('subscription_id')
            ->orderByDesc('occurred_at')
            // Same second, different events: the sequence decides. The
            // timestamp cannot — its precision is zero, and a creation and its
            // activation in one request share it.
            ->orderByDesc('sequence');

        return $this->database->connection()
            ->query()
            ->fromSub($latest, 'latest')
            ->whereIn('latest.to_state', self::payingStates())
            ->count();
    }

    public function startedBetween(Carbon $from, Carbon $to): int
    {
        return $this->crossings($from, $to, into: true);
    }

    public function endedBetween(Carbon $from, Carbon $to): int
    {
        return $this->crossings($from, $to, into: false);
    }

    /**
     * Subscriptions that crossed the revenue line in the window.
     *
     * Counted as distinct subscriptions rather than as events: a subscription
     * that failed, recovered and failed again inside one month churned once
     * as far as a churn figure is concerned, and three times as far as the
     * event log is concerned. The first is the question anybody is asking.
     */
    public function chargesCrossing(Carbon $from, Carbon $to, bool $into): iterable
    {
        $paying = self::payingStates();

        $crossed = $this->database->connection()
            ->table('subscription_events')
            ->select('subscription_id')
            ->where('occurred_at', '>=', $from)
            ->where('occurred_at', '<', $to);

        if ($into) {
            $crossed->whereIn('to_state', $paying)
                ->where(fn ($q) => $q->whereNull('from_state')->orWhereNotIn('from_state', $paying));
        } else {
            $crossed->whereIn('from_state', $paying)->whereNotIn('to_state', $paying);
        }

        // One query for every item of every crossed subscription — bounded by
        // the window, not chunked: a month's churn is rows, not a table.
        $rows = $this->database->connection()
            ->table('subscription_items')
            ->join('subscriptions', 'subscriptions.id', '=', 'subscription_items.subscription_id')
            ->leftJoinLateral($this->latestPhase(), 'phase')
            ->whereIn('subscription_items.subscription_id', $crossed->distinct())
            ->select([
                'subscription_items.subscription_id',
                'subscription_items.price_id',
                'subscription_items.quantity',
                'subscriptions.state',
                'subscriptions.currency',
                'subscriptions.billing_interval',
                'subscriptions.interval_count',
                'subscriptions.cancel_at_period_end',
                ...self::PHASE_COLUMNS,
            ])
            ->orderBy('subscription_items.id')
            ->get();

        foreach ($rows as $row) {
            yield $this->charge($row);
        }
    }

    /**
     * The latest phase of the subscription an item belongs to — the one a
     * subscription still running sells at, and the last one a churned
     * subscription sold at. One lateral per statement, never one query per
     * item.
     */
    private function latestPhase(): Builder
    {
        return $this->database->connection()
            ->table('subscription_phases')
            ->select([
                'subscription_phases.plan_version_id as phase_plan_version_id',
                'subscription_phases.price_country as phase_price_country',
                'subscription_phases.price_source as phase_price_source',
                'subscription_phases.price_amount_minor as phase_price_amount_minor',
                'subscription_phases.price_currency as phase_price_currency',
                'subscription_phases.price_base_currency as phase_price_base_currency',
                'subscription_phases.price_fx_rate_ids as phase_price_fx_rate_ids',
                'subscription_phases.price_fx_quote_date as phase_price_fx_quote_date',
            ])
            ->whereColumn('subscription_phases.subscription_id', 'subscriptions.id')
            ->orderByDesc('subscription_phases.started_at')
            ->orderByDesc('subscription_phases.ordinal')
            ->limit(1);
    }

    private function charge(object $row): RecurringCharge
    {
        $pin = null;

        if ($row->phase_price_source !== null) {
            /** @var list<string> $rateIds */
            $rateIds = json_decode((string) $row->phase_price_fx_rate_ids, true, 8, JSON_THROW_ON_ERROR);

            $pin = new FxPricePin(
                (int) $row->phase_price_amount_minor,
                $rateIds,
                substr((string) $row->phase_price_fx_quote_date, 0, 10),
                (string) $row->phase_price_currency,
                (string) $row->phase_price_base_currency,
            );
        }

        return new RecurringCharge(
            subscriptionId: (string) $row->subscription_id,
            priceId: (string) $row->price_id,
            quantity: (int) $row->quantity,
            state: (string) $row->state,
            currency: (string) $row->currency,
            interval: (string) $row->billing_interval,
            intervalCount: (int) $row->interval_count,
            cancelAtPeriodEnd: (bool) $row->cancel_at_period_end,
            planVersionId: $row->phase_plan_version_id === null ? null : (string) $row->phase_plan_version_id,
            priceCountry: $row->phase_price_country === null ? null : trim((string) $row->phase_price_country),
            fxPin: $pin,
        );
    }

    private function crossings(Carbon $from, Carbon $to, bool $into): int
    {
        $paying = self::payingStates();

        $query = $this->database->connection()
            ->table('subscription_events')
            ->where('occurred_at', '>=', $from)
            ->where('occurred_at', '<', $to);

        if ($into) {
            // A null `from_state` is the creation event: a subscription born
            // straight into a paying state has entered it.
            $query->whereIn('to_state', $paying)
                ->where(fn ($q) => $q->whereNull('from_state')->orWhereNotIn('from_state', $paying));
        } else {
            $query->whereIn('from_state', $paying)->whereNotIn('to_state', $paying);
        }

        return $query->distinct()->count('subscription_id');
    }

    /**
     * @return list<string>
     */
    private static function payingStates(): array
    {
        return array_values(array_map(
            fn (SubscriptionState $state): string => $state->value,
            array_filter(
                SubscriptionState::cases(),
                fn (SubscriptionState $state): bool => $state->hasDocumentForPeriod(),
            ),
        ));
    }
}

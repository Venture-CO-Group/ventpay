<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Contracts;

use App\Modules\Catalog\Domain\FxPricePin;
use App\Modules\Subscriptions\Domain\ChangeReason;
use App\Modules\Subscriptions\Domain\SubscriptionPhaseRef;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;

/**
 * The subscription lifecycle (specifikáció 9).
 *
 * Every state change goes through here, because every state change owes an
 * event with a reason, and a state written any other way leaves the history
 * with a gap exactly where someone will later ask what happened.
 *
 * This module moves no money and sends no mail. It decides what someone is
 * entitled to and when they are billed; the billing run and the gateway are
 * somebody else's job.
 */
interface Subscriptions
{
    /**
     * The interval is part of what was agreed, not something to infer: one
     * plan version may carry a monthly and a yearly price in the same
     * currency, and guessing between them decides what the customer pays.
     */
    public function create(
        string $customerId,
        string $planVersionId,
        string $currency,
        string $interval = 'month',
        int $intervalCount = 1,
        ?int $trialDays = null,
        int $quantity = 1,
    ): SubscriptionRef;

    public function find(string $subscriptionId): SubscriptionRef;

    /**
     * The seats the subscription has now — the open phase's quantity, the same
     * number proration measures across. One, when nothing says otherwise.
     */
    public function quantityOf(string $subscriptionId): int;

    /**
     * `quantityOf()` for several subscriptions at once, without asking whether
     * they exist: one with no open phase answers one.
     *
     * @param  list<string>  $subscriptionIds
     * @return array<string, int> subscription id => seats
     */
    public function quantitiesOf(array $subscriptionIds): array;

    /**
     * The country a phase opened NOW onto this plan version would be pinned to
     * (ADR 0008 6.) — the one rule the change, the scheduled change and the
     * change's preview all ask, so they cannot price differently.
     *
     * A seat-only change (the same version) inherits the open phase's pin: it
     * is not a renewal. A move onto another version resolves the customer's
     * CONFIRMED country at that moment, or null.
     */
    public function priceCountryForChange(string $subscriptionId, string $planVersionId): ?string;

    /**
     * The MNB-derived price a phase opened now onto `$planVersionId` would
     * inherit (HUMAN-QUEUE #178 (e)): the open phase's pin when it is the same
     * version (a seat change), null otherwise — another version is derived
     * afresh when it is priced. The sibling of `priceCountryForChange()`: the
     * preview prices the phase the change would write.
     */
    public function fxPinForChange(string $subscriptionId, string $planVersionId): ?FxPricePin;

    /**
     * Every subscription this customer holds, in any state.
     *
     * Every state on purpose: entitlements resolve from the one that grants
     * MOST, and a filter here would decide that question in the wrong module —
     * a cancelled subscription alongside an active one is ordinary, and which
     * of them counts is not this module's call.
     *
     * @return list<SubscriptionRef>
     */
    public function forCustomer(string $customerId): array;

    /**
     * The same read, with the row held until the caller's transaction ends.
     *
     * The billing run needs this: two runs reading the same closing period
     * would both roll it forward, and the period they skipped would never be
     * invoiced. The lock lives here rather than in the caller because the
     * table does — a module reaching across to lock another's rows is a
     * boundary crossing that no import check would see.
     *
     * Only meaningful inside a transaction; outside one the lock is released
     * immediately and this is just find().
     */
    public function lockAndFind(string $subscriptionId): SubscriptionRef;

    /**
     * The phases that overlap a stretch of time, oldest first.
     *
     * Overlap, not "started within": a subscription that has been renewing for
     * a year has one phase that started last January and is still open, and a
     * query for phases that began inside this period would find none of it.
     *
     * @return list<SubscriptionPhaseRef>
     */
    public function phasesIn(string $subscriptionId, Carbon $from, Carbon $to): array;

    /**
     * The subscriptions with a served period that has closed and has not been
     * invoiced yet.
     *
     * "Closed" is the earlier of the period's end and the moment the
     * subscription ended: a cancellation mid-period closes the served window
     * there, and that window is real revenue. Reading `current_period_end`
     * alone answered a different question — when entitlement runs out — and
     * every cancelled customer's last month fell through the difference.
     *
     * Terminal subscriptions are included for the same reason. What keeps
     * them from being selected for ever afterwards is `billed_through`, not
     * their state.
     *
     * Selection only — whether a document is actually raised is decided per
     * subscription, from the resolved view, because the stored row can be an
     * hour behind on a trial. A broad select and a precise decision beat a
     * clever query: the query runs once for a tenant, the decision runs once
     * per customer's money.
     *
     * @return list<string>
     */
    public function dueForBilling(Carbon $moment): array;

    /**
     * Records that everything up to this moment has been invoiced.
     *
     * Separate from advancing the period, and deliberately allowed on a
     * subscription that has ended: it does not grant anybody another period,
     * it says the last one is settled. Only ever moves forward, which the
     * database enforces — moving it back would re-open a period for a second
     * invoice.
     */
    public function billedThrough(string $subscriptionId, Carbon $moment): void;

    /**
     * The active subscriptions whose running period has started and whose fee
     * has not been billed in advance yet (`ventpay.billing.timing = advance`,
     * HUMAN-QUEUE #119 (a)).
     *
     * A period whose end has already passed is not listed: it is the period
     * end's turn — the run closes and rolls it first, and the new period is
     * listed on the same pass. Selection only, like `dueForBilling()`: the
     * decision is made per subscription with the row held.
     *
     * @return list<string>
     */
    public function dueForAdvanceBilling(Carbon $moment): array;

    /**
     * Records that the fee of the period starting at this moment has been
     * billed in advance. Independent of `billedThrough()`, which the period's
     * END still measures against.
     */
    public function billedInAdvance(string $subscriptionId, Carbon $periodStart): void;

    /**
     * Whether a change scheduled for this moment or earlier is still waiting
     * for the sweep that applies it — the same selection `applyDueSchedules()`
     * makes. A period billed in advance before its boundary change is applied
     * would be priced at the plan it is leaving.
     */
    public function hasScheduleDueBy(string $subscriptionId, Carbon $moment): bool;

    /**
     * The state a subscription was in when it ended, or null if it has not.
     *
     * Read from the ending transition itself, which records what it came
     * from — not reconstructed from timestamps, because several transitions
     * in one request share a clock reading and "the state just before the
     * end" is then ambiguous exactly when it matters: pausing and then
     * cancelling in the same breath.
     *
     * The current state cannot answer it. A trial cancelled at its boundary
     * and an active subscription cancelled at its boundary look identical
     * afterwards, and one of them owes a month while the other owes nothing —
     * and billing a free trial is money leaving the customer's pocket, which
     * is the direction that gets noticed.
     */
    public function stateWhenEnded(string $subscriptionId): ?SubscriptionState;

    /**
     * When the subscription last stopped being billable, or null if it never
     * has been.
     *
     * The billing run asks it to tell two situations apart that look
     * identical from the current state: a subscription paused halfway through
     * a month, and one paused a minute after that month closed. The second
     * served the whole period under `active` and owes for it in full — and
     * without this, pausing just after every renewal gave the customer month
     * after month for nothing.
     */
    public function leftBillableStateAt(string $subscriptionId): ?Carbon;

    public function transition(string $subscriptionId, SubscriptionState $to, string $reason): SubscriptionRef;

    /**
     * Moves the subscription into its next billing period.
     */
    public function advancePeriod(string $subscriptionId): SubscriptionRef;

    /**
     * @param  bool  $immediately  false ends it at the period boundary, which is the default (spec 9.4)
     */
    public function cancel(string $subscriptionId, bool $immediately, string $reason): SubscriptionRef;

    /**
     * Takes back a cancellation that has not happened yet.
     */
    public function resume(string $subscriptionId, string $reason): SubscriptionRef;

    /**
     * Turns expired trials into active subscriptions. Returns how many were
     * actually moved — not how many were found, which would report success
     * for work that did not happen.
     */
    public function endExpiredTrials(): int;

    /**
     * Ends the subscriptions whose cancellation date has arrived.
     *
     * Without this, "cancel at period end" is a flag nobody reads: the
     * subscription stays active, keeps its entitlement, and is billed again at
     * the next boundary.
     */
    public function endDueCancellations(): int;

    /**
     * Expires subscriptions whose first payment never arrived.
     */
    public function expireIncomplete(): int;

    /**
     * Moves the subscription onto another plan version now, mid-period.
     *
     * The period boundary does not move: what the change costs is settled by
     * proration (spec 9.2), and the billing run reads it off the phases this
     * leaves behind.
     */
    /**
     * The reason is a closed list, and the note is where anything in a
     * person's own words goes. Both end up in the subscription's event
     * history, which is append-only and kept for years: free text there is an
     * open channel for personal data into a table with no deletion path, and
     * the coded reason is what anybody actually asks the trail for later.
     *
     * A null quantity means "however many seats it has now", which is the
     * only thing an omitted quantity can honestly mean. Defaulting to one
     * silently cancelled nine of a ten-seat subscription's licences and moved
     * the proration by the difference — a plan change is a question about the
     * plan, and nobody asking it has said anything about seats.
     *
     * Refuses a paused subscription (`SubscriptionPaused`): the clock is
     * stopped, so there is no running period for the change to belong to.
     *
     * The plan version may be the one the subscription is already on, when
     * the quantity is given and differs: a seat-only change (v1.33.0). It is
     * priced by the same proration, recorded as a `quantity` change, and only
     * for a price that carries seats (`SeatQuantity`). The same version and
     * the same seats is still refused — there is nothing to change.
     *
     * Every change asks its resolved quantity of the target price
     * (`SeatQuantity`, HUMAN-QUEUE #172, v1.34.1): a flat or metered price
     * carries one, so more — given, or inherited — is `QuantityRefused`.
     */
    public function changeNow(
        string $subscriptionId,
        string $planVersionId,
        ChangeReason $reason,
        ?int $quantity = null,
        ?string $note = null,
    ): SubscriptionRef;

    /**
     * Schedules a plan change for the next period boundary (spec 9.3).
     *
     * A null quantity keeps the seats the subscription has, as above, and is
     * asked of the target price the same way (`SeatQuantity`, v1.34.1).
     */
    public function scheduleChange(string $subscriptionId, string $planVersionId, ?int $quantity = null): string;

    public function revokeSchedule(string $scheduleId): void;

    /**
     * Applies any schedule whose moment has come. Returns how many.
     */
    public function applyDueSchedules(): int;
}

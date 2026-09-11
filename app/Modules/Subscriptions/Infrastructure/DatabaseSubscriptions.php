<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Infrastructure;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\ForbiddenTransition;
use App\Modules\Subscriptions\Domain\Period;
use App\Modules\Subscriptions\Domain\PeriodCalculator;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use App\Modules\Subscriptions\Domain\SubscriptionStateMachine;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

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
    ) {}

    public function create(
        string $customerId,
        string $planVersionId,
        string $currency,
        ?int $trialDays = null,
        int $quantity = 1,
    ): SubscriptionRef {
        if ($trialDays !== null && $trialDays < 1) {
            throw new InvalidArgumentException('A trial lasts at least a day, or there is no trial.');
        }

        $price = $this->priceFor($planVersionId, $currency);
        $now = Date::now();
        $timezone = $this->timezone();

        $period = $this->periods->next($now, (string) $price->billing_interval, (int) $price->interval_count, $timezone);

        // A trial is a state, not a discount: the customer has full
        // entitlement and owes nothing until it ends.
        $state = $trialDays === null ? SubscriptionState::Incomplete : SubscriptionState::Trialing;
        $id = (string) Str::uuid();

        $this->database->connection()->transaction(function () use (
            $id, $customerId, $planVersionId, $currency, $price, $period, $state, $trialDays, $quantity, $now
        ): void {
            $this->table('subscriptions')->insert([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'customer_id' => $customerId,
                'plan_version_id' => $planVersionId,
                'state' => $state->value,
                'currency' => $currency,
                'billing_interval' => (string) $price->billing_interval,
                'interval_count' => (int) $price->interval_count,
                'anchor_at' => $period->start,
                'current_period_start' => $period->start,
                'current_period_end' => $period->end,
                'trial_end' => $trialDays === null ? null : $now->copy()->addDays($trialDays),
                'cancel_at_period_end' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->table('subscription_items')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'subscription_id' => $id,
                'price_id' => (string) $price->id,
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
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->recordEvent($id, null, $state, 'subscription created');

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
                changes: ['plan_version_id' => $planVersionId, 'currency' => $currency, 'trial_days' => $trialDays],
            );
        });

        return $this->find($id);
    }

    public function find(string $subscriptionId): SubscriptionRef
    {
        return $this->toRef($this->row($subscriptionId));
    }

    public function transition(string $subscriptionId, SubscriptionState $to, string $reason): SubscriptionRef
    {
        $row = $this->row($subscriptionId);
        $from = SubscriptionState::from((string) $row->state);

        $this->machine->assert($from, $to, $reason);

        $this->database->connection()->transaction(function () use ($subscriptionId, $from, $to, $reason): void {
            $changes = ['state' => $to->value, 'updated_at' => Date::now()];

            if ($to->isTerminal()) {
                $changes['ended_at'] = Date::now();
            }

            $this->table('subscriptions')->where('id', $subscriptionId)->update($changes);

            $this->recordEvent($subscriptionId, $from, $to, $reason);

            $this->outbox->record(new OutboxEvent($this->eventNameFor($to), [
                'subscription_id' => $subscriptionId,
                'from' => $from->value,
                'to' => $to->value,
                'reason' => $reason,
            ]));
        });

        return $this->find($subscriptionId);
    }

    public function advancePeriod(string $subscriptionId): SubscriptionRef
    {
        $row = $this->row($subscriptionId);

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

        $this->table('subscriptions')->where('id', $subscriptionId)->update([
            'current_period_start' => $next->start,
            'current_period_end' => $next->end,
            'updated_at' => Date::now(),
        ]);

        return $this->find($subscriptionId);
    }

    public function cancel(string $subscriptionId, bool $immediately, string $reason): SubscriptionRef
    {
        $row = $this->row($subscriptionId);
        $from = SubscriptionState::from((string) $row->state);

        if (! $immediately) {
            // The state does not move: entitlement runs to the end of the
            // period the customer already paid for, and it is the renewal
            // that stops, not the service (spec 9.4).
            $this->machine->assert($from, SubscriptionState::Canceled, $reason);

            $this->database->connection()->transaction(function () use ($subscriptionId, $reason, $from): void {
                $this->table('subscriptions')->where('id', $subscriptionId)->update([
                    'cancel_at_period_end' => true,
                    'canceled_at' => Date::now(),
                    'updated_at' => Date::now(),
                ]);

                // An event even though the state is unchanged: the customer's
                // intent is part of the history, and the billing run reads it.
                $this->recordEvent($subscriptionId, $from, $from, 'cancel at period end: '.$reason);

                $this->outbox->record(new OutboxEvent('subscription.changed', [
                    'subscription_id' => $subscriptionId,
                    'change' => 'cancel_at_period_end',
                    'reason' => $reason,
                ]));
            });

            return $this->find($subscriptionId);
        }

        $this->database->connection()->transaction(function () use ($subscriptionId): void {
            $this->table('subscriptions')->where('id', $subscriptionId)->update([
                'canceled_at' => Date::now(),
                'updated_at' => Date::now(),
            ]);
        });

        // No proration credit: `prorate_on_cancel` defaults to false, and a
        // credit is money — which this module does not move.
        return $this->transition($subscriptionId, SubscriptionState::Canceled, $reason);
    }

    public function resume(string $subscriptionId, string $reason): SubscriptionRef
    {
        $row = $this->row($subscriptionId);
        $state = SubscriptionState::from((string) $row->state);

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
            $this->table('subscriptions')->where('id', $subscriptionId)->update([
                'cancel_at_period_end' => false,
                'canceled_at' => null,
                'updated_at' => Date::now(),
            ]);

            $this->recordEvent($subscriptionId, $state, $state, 'cancellation revoked: '.$reason);

            $this->outbox->record(new OutboxEvent('subscription.changed', [
                'subscription_id' => $subscriptionId,
                'change' => 'cancellation_revoked',
                'reason' => $reason,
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

        foreach ($due as $id) {
            $this->transition((string) $id, SubscriptionState::Active, 'trial ended');
        }

        return $due->count();
    }

    public function expireIncomplete(): int
    {
        $cutoff = Date::now()->subHours((int) Config::get('ventpay.subscriptions.incomplete_hours'));

        $due = $this->table('subscriptions')
            ->where('state', SubscriptionState::Incomplete->value)
            ->where('created_at', '<=', $cutoff)
            ->pluck('id');

        foreach ($due as $id) {
            $this->transition((string) $id, SubscriptionState::IncompleteExpired, 'first payment never arrived');
        }

        return $due->count();
    }

    public function scheduleChange(string $subscriptionId, string $planVersionId, int $quantity = 1): string
    {
        $row = $this->row($subscriptionId);

        $published = $this->table('plan_versions')
            ->where('id', $planVersionId)
            ->whereNotNull('published_at')
            ->exists();

        if (! $published) {
            // A draft's price can still change. Scheduling a move onto one
            // would mean agreeing to something that is not settled yet.
            throw new InvalidArgumentException(
                "Plan version {$planVersionId} is not published, so nothing can be scheduled onto it."
            );
        }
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
            'effective_at' => Carbon::parse((string) $row->current_period_end),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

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

        $this->table('subscription_schedules')->where('id', $scheduleId)->update([
            'revoked_at' => Date::now(),
            'updated_at' => Date::now(),
        ]);
    }

    public function applyDueSchedules(): int
    {
        $due = $this->table('subscription_schedules')
            ->whereNull('applied_at')
            ->whereNull('revoked_at')
            ->where('effective_at', '<=', Date::now())
            ->get();

        foreach ($due as $schedule) {
            $this->applySchedule($schedule);
        }

        return $due->count();
    }

    private function applySchedule(object $schedule): void
    {
        $now = Date::now();

        $this->database->connection()->transaction(function () use ($schedule, $now): void {
            $this->table('subscriptions')->where('id', (string) $schedule->subscription_id)->update([
                'plan_version_id' => (string) $schedule->plan_version_id,
                'updated_at' => $now,
            ]);

            $this->table('subscription_phases')
                ->where('subscription_id', (string) $schedule->subscription_id)
                ->whereNull('ended_at')
                ->update(['ended_at' => $now, 'updated_at' => $now]);

            $this->table('subscription_phases')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'subscription_id' => (string) $schedule->subscription_id,
                'plan_version_id' => (string) $schedule->plan_version_id,
                'quantity' => (int) $schedule->quantity,
                'started_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->table('subscription_schedules')->where('id', (string) $schedule->id)->update([
                'applied_at' => $now,
                'updated_at' => $now,
            ]);

            $this->outbox->record(new OutboxEvent('subscription.changed', [
                'subscription_id' => (string) $schedule->subscription_id,
                'change' => 'plan_version',
                'plan_version_id' => (string) $schedule->plan_version_id,
            ]));
        });
    }

    private function recordEvent(string $subscriptionId, ?SubscriptionState $from, SubscriptionState $to, string $reason): void
    {
        $actor = $this->actors->actor();

        $this->table('subscription_events')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenants->id(),
            'subscription_id' => $subscriptionId,
            'from_state' => $from?->value,
            'to_state' => $to->value,
            'reason' => $reason,
            'actor_type' => $actor->type,
            'actor_id' => $actor->id,
            'occurred_at' => Date::now(),
            'created_at' => Date::now(),
        ]);
    }

    private function eventNameFor(SubscriptionState $to): string
    {
        return $to === SubscriptionState::Canceled ? 'subscription.canceled' : 'subscription.changed';
    }

    private function priceFor(string $planVersionId, string $currency): object
    {
        $price = $this->table('prices')
            ->where('plan_version_id', $planVersionId)
            ->where('currency', $currency)
            ->first();

        if ($price === null) {
            throw new InvalidArgumentException(
                "Plan version {$planVersionId} has no {$currency} price in this tenant."
            );
        }

        return $price;
    }

    private function timezone(): string
    {
        $timezone = $this->database->connection()
            ->table('tenants')
            ->where('id', $this->tenants->id())
            ->value('timezone');

        return $timezone === null ? 'UTC' : (string) $timezone;
    }

    private function row(string $subscriptionId): object
    {
        $row = $this->table('subscriptions')->where('id', $subscriptionId)->first();

        if ($row === null) {
            throw new InvalidArgumentException("No subscription {$subscriptionId} in this tenant.");
        }

        return $row;
    }

    private function toRef(object $row): SubscriptionRef
    {
        return new SubscriptionRef(
            id: (string) $row->id,
            customerId: (string) $row->customer_id,
            planVersionId: (string) $row->plan_version_id,
            state: SubscriptionState::from((string) $row->state),
            currency: (string) $row->currency,
            anchorAt: Carbon::parse((string) $row->anchor_at),
            currentPeriodStart: Carbon::parse((string) $row->current_period_start),
            currentPeriodEnd: Carbon::parse((string) $row->current_period_end),
            trialEnd: $row->trial_end === null ? null : Carbon::parse((string) $row->trial_end),
            cancelAtPeriodEnd: (bool) $row->cancel_at_period_end,
            endedAt: $row->ended_at === null ? null : Carbon::parse((string) $row->ended_at),
        );
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}

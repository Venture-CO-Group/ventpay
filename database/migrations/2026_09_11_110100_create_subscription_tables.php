<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Subscriptions, their items, their scheduled changes and their history.
 *
 * Two things live in the schema rather than in application code:
 *
 * `subscription_events` is append-only by grant. The lifecycle is the story of
 * what the customer was entitled to and when, and a story that can be edited
 * afterwards answers nothing in a dispute.
 *
 * The state column is constrained to the eight states of specifikáció 9.1. The
 * state machine decides which moves are legal; the check constraint makes sure
 * nothing outside the vocabulary is stored at all.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const STATES = [
        'incomplete', 'incomplete_expired', 'trialing', 'active',
        'past_due', 'unpaid', 'paused', 'canceled',
    ];

    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('customer_id')->constrained('customers')->cascadeOnDelete();
            // The version, not the plan: the price the customer agreed to is
            // the one on this version, and it cannot change (spec 8.2).
            $table->foreignUuid('plan_version_id')->constrained('plan_versions')->restrictOnDelete();
            $table->string('state', 20);
            $table->char('currency', 3);
            $table->string('billing_interval', 8);
            $table->unsignedSmallInteger('interval_count')->default(1);
            // The day the periods are measured from, kept for the whole life
            // of the subscription: a subscription that starts on the 31st
            // comes back to the 31st after February, and it can only do that
            // if the original day is still here to come back to.
            $table->timestampTz('anchor_at');
            $table->timestampTz('current_period_start');
            $table->timestampTz('current_period_end');
            $table->timestampTz('trial_end')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestampTz('canceled_at')->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'state']);
            $table->index(['tenant_id', 'current_period_end']);
        });

        DB::statement(
            'alter table subscriptions add constraint subscriptions_state_known
             check (state in ('.$this->stateList().'))'
        );

        DB::statement(
            'alter table subscriptions add constraint subscriptions_period_ordered
             check (current_period_end > current_period_start)'
        );

        DB::statement(
            'alter table subscriptions add constraint subscriptions_customer_same_tenant
             foreign key (tenant_id, customer_id) references customers (tenant_id, id) on delete cascade'
        );

        DB::statement(
            'alter table subscriptions add constraint subscriptions_version_same_tenant
             foreign key (tenant_id, plan_version_id) references plan_versions (tenant_id, id)'
        );

        DB::statement(
            'alter table subscriptions add constraint subscriptions_tenant_id_unique unique (tenant_id, id)'
        );

        Schema::create('subscription_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('subscription_id')->constrained('subscriptions')->cascadeOnDelete();
            $table->foreignUuid('price_id')->constrained('prices')->restrictOnDelete();
            $table->unsignedBigInteger('quantity')->default(1);
            $table->timestampsTz();

            $table->unique(['subscription_id', 'price_id']);
        });

        DB::statement(
            'alter table subscription_items add constraint subscription_items_subscription_same_tenant
             foreign key (tenant_id, subscription_id) references subscriptions (tenant_id, id) on delete cascade'
        );

        DB::statement(
            'alter table subscription_items add constraint subscription_items_price_same_tenant
             foreign key (tenant_id, price_id) references prices (tenant_id, id)'
        );

        Schema::create('subscription_schedules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('subscription_id')->constrained('subscriptions')->cascadeOnDelete();
            $table->foreignUuid('plan_version_id')->constrained('plan_versions')->restrictOnDelete();
            $table->unsignedBigInteger('quantity')->default(1);
            // When it takes effect. The billing run applies it at the period
            // boundary; until then it can be revoked (spec 9.3).
            $table->timestampTz('effective_at');
            $table->timestampTz('applied_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'subscription_id']);
        });

        DB::statement(
            'alter table subscription_schedules add constraint schedules_not_both_applied_and_revoked
             check (applied_at is null or revoked_at is null)'
        );

        DB::statement(
            'alter table subscription_schedules add constraint schedules_subscription_same_tenant
             foreign key (tenant_id, subscription_id) references subscriptions (tenant_id, id) on delete cascade'
        );

        // The version too: this layer is the net, and a net with a hole in it
        // is the shape of every cross-tenant reference found so far.
        DB::statement(
            'alter table subscription_schedules add constraint schedules_version_same_tenant
             foreign key (tenant_id, plan_version_id) references plan_versions (tenant_id, id)'
        );

        // One pending change per subscription: two would race at the period
        // boundary, and whichever applied second would decide the price.
        DB::statement(
            'create unique index subscription_schedules_one_pending
             on subscription_schedules (subscription_id)
             where applied_at is null and revoked_at is null'
        );

        Schema::create('subscription_phases', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('subscription_id')->constrained('subscriptions')->cascadeOnDelete();
            $table->foreignUuid('plan_version_id')->constrained('plan_versions')->restrictOnDelete();
            $table->unsignedBigInteger('quantity')->default(1);
            $table->timestampTz('started_at');
            $table->timestampTz('ended_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'subscription_id']);
        });

        DB::statement(
            'alter table subscription_phases add constraint phases_subscription_same_tenant
             foreign key (tenant_id, subscription_id) references subscriptions (tenant_id, id) on delete cascade'
        );

        DB::statement(
            'alter table subscription_phases add constraint phases_version_same_tenant
             foreign key (tenant_id, plan_version_id) references plan_versions (tenant_id, id)'
        );

        Schema::create('subscription_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('subscription_id')->constrained('subscriptions')->cascadeOnDelete();
            $table->string('from_state', 20)->nullable();
            $table->string('to_state', 20);
            $table->string('reason');
            $table->string('actor_type', 20);
            $table->string('actor_id')->nullable();
            $table->timestampTz('occurred_at');
            $table->timestampTz('created_at');

            $table->index(['tenant_id', 'subscription_id', 'occurred_at']);
        });

        DB::statement(
            'alter table subscription_events add constraint subscription_events_states_known
             check (to_state in ('.$this->stateList().')
                    and (from_state is null or from_state in ('.$this->stateList().')))'
        );

        DB::statement(
            'alter table subscription_events add constraint events_subscription_same_tenant
             foreign key (tenant_id, subscription_id) references subscriptions (tenant_id, id) on delete cascade'
        );

        $this->createStateChangeGuard();

        foreach (['subscriptions', 'subscription_items', 'subscription_schedules', 'subscription_phases'] as $table) {
            TenantPolicy::apply($table);
        }

        // Append-only, like the audit log and the journal: what the customer
        // was entitled to and when is not a thing to edit afterwards.
        TenantPolicy::apply('subscription_events', ['select', 'insert']);
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists subscriptions_state_change_recorded on subscriptions');
        DB::statement('drop function if exists ventpay_assert_subscription_event()');

        Schema::dropIfExists('subscription_events');
        Schema::dropIfExists('subscription_phases');
        Schema::dropIfExists('subscription_schedules');
        Schema::dropIfExists('subscription_items');
        Schema::dropIfExists('subscriptions');
    }

    /**
     * A state change has to leave a record of itself.
     *
     * The check constraint keeps the vocabulary; this keeps the history. A
     * raw `update subscriptions set state = 'canceled'` is a perfectly valid
     * state and a perfectly silent one: no event, no reason, nothing to answer
     * with when the customer asks why their access ended.
     *
     * Deferred, so the service can write the row and the event in either
     * order within its transaction.
     */
    private function createStateChangeGuard(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function ventpay_assert_subscription_event() returns trigger as $ventpay$
            begin
              if new.state = old.state then
                return new;
              end if;

              if not exists (
                select 1 from subscription_events e
                 where e.subscription_id = new.id
                   and e.to_state = new.state
                   and e.occurred_at >= old.updated_at
              ) then
                raise exception
                  'Subscription % changed state to % with no subscription_events row to explain it',
                  new.id, new.state
                  using errcode = 'check_violation';
              end if;

              return new;
            end;
            $ventpay$ language plpgsql;
        SQL);

        DB::statement(
            'create constraint trigger subscriptions_state_change_recorded
             after update on subscriptions
             deferrable initially deferred
             for each row execute function ventpay_assert_subscription_event()'
        );
    }

    private function stateList(): string
    {
        return "'".implode("', '", self::STATES)."'";
    }
};

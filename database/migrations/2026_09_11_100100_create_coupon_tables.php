<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Coupons, and the discounts granted from them.
 *
 * Two tables rather than one, for the reason specifikáció 8.4 gives: a coupon
 * can be edited or withdrawn later, and an applied discount cannot. The
 * discount row therefore carries its own copy of the terms — percentage or
 * amount, currency, how many periods are left — and never reads them back
 * from the coupon.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('code');
            // Basis points, integer: 20 percent is 2000. A float percentage
            // multiplies money, which makes it money.
            $table->unsignedInteger('percent_bp')->nullable();
            $table->bigInteger('amount_minor')->nullable();
            $table->char('currency', 3)->nullable();
            $table->string('duration', 12);
            $table->unsignedSmallInteger('duration_in_periods')->nullable();
            $table->timestampTz('redeem_by')->nullable();
            $table->unsignedInteger('max_redemptions')->nullable();
            $table->unsignedInteger('times_redeemed')->default(0);
            $table->boolean('stackable')->default(false);
            $table->boolean('active')->default(true);
            // Null means every plan.
            $table->foreignUuid('plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'code']);
        });

        // Referential checks bypass row level security, so a plain foreign key
        // would let a coupon point at another tenant's plan — and the response
        // code alone (201 or a constraint violation) would answer whether that
        // plan exists.
        DB::statement('alter table plans add constraint plans_tenant_id_unique unique (tenant_id, id)');

        DB::statement(
            'alter table coupons add constraint coupons_plan_same_tenant
             foreign key (tenant_id, plan_id) references plans (tenant_id, id) on delete set null'
        );

        DB::statement(
            'alter table coupons add constraint coupons_percent_or_amount check (
                (percent_bp is not null and percent_bp between 1 and 10000
                    and amount_minor is null and currency is null)
                or (amount_minor is not null and amount_minor > 0 and currency is not null
                    and percent_bp is null)
            )'
        );

        DB::statement(
            "alter table coupons add constraint coupons_repeating_has_periods check (
                (duration = 'repeating' and duration_in_periods is not null and duration_in_periods > 0)
                or (duration in ('once', 'forever') and duration_in_periods is null)
            )"
        );

        // The redemption limit is a count, so it is only a limit if the count
        // cannot pass it.
        DB::statement(
            'alter table coupons add constraint coupons_within_limit check (
                max_redemptions is null or times_redeemed <= max_redemptions
            )'
        );

        Schema::create('discounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('coupon_id')->constrained('coupons')->restrictOnDelete();
            // The subscription this was granted to. No foreign key yet: the
            // subscriptions table arrives in M1.2, and the constraint with it.
            $table->uuid('subscription_id');
            $table->string('code');
            $table->unsignedInteger('percent_bp')->nullable();
            $table->bigInteger('amount_minor')->nullable();
            $table->char('currency', 3)->nullable();
            $table->string('duration', 12);
            // Null is forever. Zero means this was the last period it applied.
            $table->integer('periods_remaining')->nullable();
            $table->boolean('stackable')->default(false);
            $table->timestampTz('applied_at');
            // Set when the last period it applied to has closed. The row
            // stays: a past invoice was calculated from it.
            $table->timestampTz('ended_at')->nullable();
            // The billing period this grant has already been counted for. A
            // billing run that is interrupted and restarted must not spend a
            // second period of a customer's discount.
            $table->timestampTz('consumed_through')->nullable();
            $table->timestampsTz();

            // One coupon is granted to one subscription once. A second grant
            // is a double discount nobody decided on.
            $table->unique(['tenant_id', 'subscription_id', 'coupon_id']);
            $table->index(['tenant_id', 'subscription_id']);
        });

        // Only the three columns that are supposed to move may move. The
        // frozen terms are the point of this table, and a plain UPDATE grant
        // would let the percentage itself be rewritten.
        DB::unprepared(<<<'SQL'
            -- An allow-list, not a deny-list: only the four columns that are
            -- supposed to move may move, so a column added later is frozen by
            -- default rather than by someone remembering to name it here.
            create or replace function ventpay_refuse_discount_terms_change() returns trigger as $ventpay$
            declare
              frozen_old jsonb;
              frozen_new jsonb;
            begin
              frozen_old := to_jsonb(old) - 'periods_remaining' - 'ended_at' - 'consumed_through' - 'updated_at';
              frozen_new := to_jsonb(new) - 'periods_remaining' - 'ended_at' - 'consumed_through' - 'updated_at';

              if frozen_old is distinct from frozen_new then
                raise exception 'A granted discount keeps the terms it was granted on'
                  using errcode = 'check_violation';
              end if;

              return new;
            end;
            $ventpay$ language plpgsql;
        SQL);

        DB::statement(
            'create trigger discounts_terms_frozen before update on discounts
             for each row execute function ventpay_refuse_discount_terms_change()'
        );

        TenantPolicy::apply('coupons');
        TenantPolicy::apply('discounts', ['select', 'insert', 'update']);
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists discounts_terms_frozen on discounts');
        DB::statement('drop function if exists ventpay_refuse_discount_terms_change()');

        Schema::dropIfExists('discounts');
        Schema::dropIfExists('coupons');
    }
};

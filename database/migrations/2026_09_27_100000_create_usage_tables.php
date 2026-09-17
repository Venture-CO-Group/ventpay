<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the customer actually used (specifikáció 3.4, 17).
 *
 * `POST /v1/usage` is one of the four things the specification says a consumer
 * app sees, and until now it did not exist. The catalogue accepted a metered
 * price, a subscription could be taken out on it, and the billing run then
 * multiplied the unit price by the SEAT COUNT — so a customer making ten
 * thousand API calls was invoiced for one unit, silently. That is not a
 * missing feature, it is a wrong invoice nobody could see.
 *
 * `usage_records` is append-only by grant. A usage row is the evidence behind
 * a line on an invoice, and evidence that can be tidied up afterwards answers
 * nothing — the same rule the fiscal and dunning attempts already carry.
 *
 * The reference is unique per meter because the reporter is somebody else's
 * service and everything out there retries: the same batch arriving twice
 * would bill twice, and the customer would see a number they cannot
 * reconcile. The same shape as the token consumption key, for the same reason.
 *
 * `occurred_at` is when it HAPPENED, `recorded_at` is when we heard. They are
 * different columns because a report can arrive after the period it belongs
 * to has been invoiced, and the two questions — which period does this belong
 * to, and could we have known — have different answers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meters', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            // What a price refers to: `PriceDefinition::metered(..., 'api_calls')`.
            $table->string('key', 64);
            // What one unit is, for a human reading an invoice line. Not used
            // in arithmetic — the amount is unit price times integer quantity.
            $table->string('unit', 32);
            // How a period's records become one number.
            $table->string('aggregation', 16)->default('sum');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'key']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        DB::statement(
            "alter table meters add constraint meters_known_aggregation
             check (aggregation in ('sum', 'max', 'last'))"
        );

        TenantPolicy::apply('meters', ['select', 'insert', 'update']);

        Schema::create('usage_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('subscription_id');
            $table->string('meter_key', 64);
            // Integer. A usage quantity is a count of things that happened,
            // and a fractional one would be a measurement — which this is not,
            // and which would put a float next to money.
            $table->bigInteger('quantity');
            $table->timestampTz('occurred_at');
            $table->timestampTz('recorded_at');
            // The reporter's own name for this report. Unique per meter, so a
            // retried batch is one record rather than a second charge.
            $table->string('reference', 190);
            // Which document billed it, once one has. Null while unbilled, and
            // that is what the billing run selects on — not a date range, which
            // would double-charge anything that arrived late.
            $table->uuid('billed_on_document_id')->nullable();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'meter_key', 'reference'], 'usage_records_one_per_reference');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'subscription_id'])
                ->references(['tenant_id', 'id'])
                ->on('subscriptions')
                ->cascadeOnDelete();
            $table->index(['tenant_id', 'subscription_id', 'meter_key', 'billed_on_document_id'], 'usage_records_unbilled');
        });

        DB::statement(
            'alter table usage_records add constraint usage_records_quantity_is_positive
             check (quantity > 0)'
        );

        // Append-only for the application: no UPDATE of the facts, and no
        // DELETE at all. The one column that moves — which document billed it
        // — is moved by the owner connection during the run.
        TenantPolicy::apply('usage_records', ['select', 'insert', 'update']);

        DB::statement(
            "create or replace function ventpay_usage_is_append_only() returns trigger as $$
             begin
                if new.subscription_id is distinct from old.subscription_id
                    or new.meter_key is distinct from old.meter_key
                    or new.quantity is distinct from old.quantity
                    or new.occurred_at is distinct from old.occurred_at
                    or new.reference is distinct from old.reference
                then
                    raise exception 'A usage record is evidence; only its billing reference may change.';
                end if;

                return new;
             end;
             $$ language plpgsql"
        );

        DB::statement(
            'create trigger ventpay_usage_records_append_only
             before update on usage_records
             for each row execute function ventpay_usage_is_append_only()'
        );
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists ventpay_usage_records_append_only on usage_records');
        DB::statement('drop function if exists ventpay_usage_is_append_only()');
        Schema::dropIfExists('usage_records');
        Schema::dropIfExists('meters');
    }
};

<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The catalogue: products, plans, versions, prices, tiers and features.
 *
 * Specifikáció 8.2 states the rule this schema exists to keep: a price or
 * feature change never modifies an existing row, it creates a new
 * plan_version. Running subscriptions stay on their own version — that is
 * grandfathering, and it cannot be added later, because the rows it needs are
 * the ones that would have been overwritten.
 *
 * So immutability lives in the database. A published version and everything
 * hanging off it is frozen by trigger, so a data migration, a console script
 * and a stray UPDATE all fail the same way the application does. The owner of
 * the tables can still disable its own triggers — that is what being the owner
 * means — and the application role, which cannot, is the one that matters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('key');
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('active')->default(true);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'key']);
        });

        Schema::create('plans', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('key');
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'product_id', 'key']);
        });

        Schema::create('plan_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->timestampTz('effective_from')->nullable();
            // Null while it is a draft. Once set, the version and everything
            // under it is frozen.
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();

            $table->unique(['plan_id', 'version']);
            $table->index(['tenant_id', 'plan_id']);
        });

        // The pair a child row has to reference. A plain foreign key on
        // plan_version_id alone lets one tenant hang a price off another
        // tenant's version: referential checks run with row level security
        // bypassed, so the reference succeeds, and the freeze trigger — which
        // does run under RLS — cannot see the version to refuse it.
        DB::statement('alter table plan_versions add constraint plan_versions_tenant_id_unique unique (tenant_id, id)');

        Schema::create('prices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('plan_version_id')->constrained('plan_versions')->cascadeOnDelete();
            $table->char('currency', 3);
            $table->string('billing_interval', 8);
            $table->unsignedSmallInteger('interval_count')->default(1);
            $table->string('model', 20);
            // Integer minor units, never DECIMAL. Null for tiered prices,
            // where the amounts live on the tiers.
            $table->bigInteger('amount_minor')->nullable();
            $table->unsignedBigInteger('package_size')->nullable();
            $table->string('meter_key')->nullable();
            $table->timestampsTz();

            // Specifikáció 8.1: one price per version, currency and interval.
            // A second one would make "the price" ambiguous at billing time.
            $table->unique(['plan_version_id', 'currency', 'billing_interval', 'interval_count']);
        });

        // Tenant and version together: a price can only belong to a version of
        // its own tenant.
        DB::statement(
            'alter table prices add constraint prices_version_same_tenant
             foreign key (tenant_id, plan_version_id) references plan_versions (tenant_id, id) on delete cascade'
        );

        DB::statement(
            "alter table prices add constraint prices_amount_matches_model check (
                (model in ('flat', 'per_unit', 'package', 'metered') and amount_minor is not null and amount_minor >= 0)
                or (model in ('tiered_graduated', 'tiered_volume') and amount_minor is null)
            )"
        );

        DB::statement(
            "alter table prices add constraint prices_package_has_size check (
                (model = 'package' and package_size is not null and package_size > 0)
                or (model <> 'package' and package_size is null)
            )"
        );

        DB::statement(
            "alter table prices add constraint prices_metered_has_meter check (
                (model = 'metered' and meter_key is not null) or (model <> 'metered' and meter_key is null)
            )"
        );

        Schema::create('price_tiers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('price_id')->constrained('prices')->cascadeOnDelete();
            $table->unsignedSmallInteger('tier_order');
            // Null means "everything above", and only the last tier may say so.
            $table->unsignedBigInteger('up_to')->nullable();
            $table->bigInteger('unit_amount_minor')->default(0);
            $table->bigInteger('flat_amount_minor')->default(0);
            $table->timestampsTz();

            $table->unique(['price_id', 'tier_order']);
        });

        DB::statement('alter table prices add constraint prices_tenant_id_unique unique (tenant_id, id)');

        DB::statement(
            'alter table price_tiers add constraint price_tiers_price_same_tenant
             foreign key (tenant_id, price_id) references prices (tenant_id, id) on delete cascade'
        );

        DB::statement(
            'alter table price_tiers add constraint price_tiers_amounts_non_negative
             check (unit_amount_minor >= 0 and flat_amount_minor >= 0)'
        );

        Schema::create('features', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('key');
            $table->string('name');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'key']);
        });

        Schema::create('plan_features', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('plan_version_id')->constrained('plan_versions')->cascadeOnDelete();
            $table->foreignUuid('feature_id')->constrained('features')->cascadeOnDelete();
            // Null is unlimited, not zero: with a quota of zero the feature
            // cannot be used at all, which is the opposite statement.
            $table->bigInteger('limit_value')->nullable();
            $table->timestampsTz();

            $table->unique(['plan_version_id', 'feature_id']);
        });

        DB::statement(
            'alter table plan_features add constraint plan_features_version_same_tenant
             foreign key (tenant_id, plan_version_id) references plan_versions (tenant_id, id) on delete cascade'
        );

        $this->createImmutabilityTriggers();

        foreach (['products', 'plans', 'plan_versions', 'prices', 'price_tiers', 'features', 'plan_features'] as $table) {
            TenantPolicy::apply($table);
        }
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists plan_versions_frozen on plan_versions');

        foreach (['prices', 'price_tiers', 'plan_features'] as $table) {
            DB::statement("drop trigger if exists {$table}_frozen on {$table}");
        }

        DB::statement('drop function if exists ventpay_refuse_published_version_change()');
        DB::statement('drop function if exists ventpay_refuse_published_child_change()');
        DB::statement('drop function if exists ventpay_assert_version_open(uuid)');

        Schema::dropIfExists('plan_features');
        Schema::dropIfExists('features');
        Schema::dropIfExists('price_tiers');
        Schema::dropIfExists('prices');
        Schema::dropIfExists('plan_versions');
        Schema::dropIfExists('plans');
        Schema::dropIfExists('products');
    }

    /**
     * Grandfathering, enforced rather than promised.
     *
     * A published version may not change at all, and its prices, tiers and
     * features may not be inserted, updated or deleted. The one transition
     * that is allowed on the version itself is draft → published, because
     * that is what publishing is.
     */
    private function createImmutabilityTriggers(): void
    {
        DB::unprepared(<<<'SQL'
            -- SECURITY DEFINER: this lookup must not run under row level
            -- security. As the caller, a tenant that cannot see another
            -- tenant's version gets no row, reads published_at as null, and
            -- the freeze silently lets the write through.
            create or replace function ventpay_assert_version_open(version_id uuid) returns void as $ventpay$
            declare
              published timestamptz;
            begin
              if version_id is null then
                return;
              end if;

              select pv.published_at into published from plan_versions pv where pv.id = version_id;

              if published is not null then
                raise exception 'Plan version % is published and its rows cannot be changed', version_id
                  using errcode = 'check_violation';
              end if;
            end;
            $ventpay$ language plpgsql security definer set search_path = public, pg_temp;

            create or replace function ventpay_refuse_published_version_change() returns trigger as $ventpay$
            begin
              if tg_op = 'DELETE' then
                if old.published_at is not null then
                  raise exception 'Plan version % is published and cannot be deleted', old.id
                    using errcode = 'check_violation';
                end if;

                return old;
              end if;

              if old.published_at is not null then
                raise exception 'Plan version % is published and cannot be changed', old.id
                  using errcode = 'check_violation';
              end if;

              -- Publishing is the one allowed change; the check above has
              -- already refused every update to an already published row, so
              -- draft → published is all that can reach here.
              return new;
            end;
            $ventpay$ language plpgsql;

            create or replace function ventpay_refuse_published_child_change() returns trigger as $ventpay$
            declare
              old_version uuid;
              new_version uuid;
            begin
              -- Separate branches, not a CASE expression: plpgsql resolves every
              -- record field in an assignment, so `new.price_id` would be looked
              -- up on tables that have no such column and fail there.
              if tg_op <> 'INSERT' then
                if tg_table_name = 'price_tiers' then
                  select p.plan_version_id into old_version from prices p where p.id = old.price_id;
                else
                  old_version := old.plan_version_id;
                end if;
              end if;

              if tg_op <> 'DELETE' then
                if tg_table_name = 'price_tiers' then
                  select p.plan_version_id into new_version from prices p where p.id = new.price_id;
                else
                  new_version := new.plan_version_id;
                end if;
              end if;

              -- Both sides of an UPDATE. Checking only the new one would let a
              -- row be moved *out* from under a published version — the price
              -- would simply vanish from a version a running subscription is
              -- priced on, with no error at all.
              perform ventpay_assert_version_open(old_version);
              perform ventpay_assert_version_open(new_version);

              if tg_op = 'DELETE' then
                return old;
              end if;

              return new;
            end;
            $ventpay$ language plpgsql;
        SQL);

        DB::statement(
            'create trigger plan_versions_frozen
             before update or delete on plan_versions
             for each row execute function ventpay_refuse_published_version_change()'
        );

        foreach (['prices', 'price_tiers', 'plan_features'] as $table) {
            DB::statement(
                "create trigger {$table}_frozen
                 before insert or update or delete on {$table}
                 for each row execute function ventpay_refuse_published_child_change()"
            );
        }
    }
};

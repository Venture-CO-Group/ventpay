<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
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
 * One consequence worth stating: the owner can read plan_versions and prices
 * across every tenant, because the freeze lookup has to. Owner-connection code
 * — a reporting snapshot, the M4 ledger mapping — therefore sees everyone
 * unless it scopes itself, exactly as the ledger balances snapshot does.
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
        // Same guard as the ledger balances migration: this migration creates
        // a `using (true)` policy, and run as the application role it would
        // hand *that* role unfiltered access, ORed with tenant_isolation.
        $this->refuseApplicationRole();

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

        // The feature too. Without it one tenant could attach another's
        // feature to its own published version — and then that feature could
        // not be deleted by its owner, because the freeze would refuse on
        // behalf of a version they cannot even see.
        DB::statement('alter table features add constraint features_tenant_id_unique unique (tenant_id, id)');

        DB::statement(
            'alter table plan_features add constraint plan_features_feature_same_tenant
             foreign key (tenant_id, feature_id) references features (tenant_id, id) on delete cascade'
        );

        $this->createImmutabilityTriggers();
        $this->createTruncateGuards();

        foreach (['products', 'plans', 'plan_versions', 'prices', 'price_tiers', 'features', 'plan_features'] as $table) {
            TenantPolicy::apply($table);
        }

        // The freeze lookup has to see every tenant's versions, and the owner
        // is not exempt from FORCE ROW LEVEL SECURITY. SECURITY DEFINER alone
        // only works while the owner happens to be a superuser — true in the
        // development stack, usually false on a managed database, where the
        // freeze would then quietly stop checking. Same pattern as
        // ledger_snapshot_refresh.
        // Both tables the freeze reads: the price_tiers branch resolves its
        // version through prices, and an owner that cannot see the price is
        // the same silent failure as one that cannot see the version.
        //
        // The role comes from the table's owner rather than from current_user:
        // a migration run under some third deploy role would otherwise attach
        // the policy to that role, and the lookup would go quiet under the
        // owner it is meant for.
        foreach (['plan_versions', 'prices'] as $table) {
            DB::statement(
                "create policy catalog_freeze_lookup on {$table}
                 for select to ".$this->tableOwner($table).' using (true)'
            );
        }

    }

    private function refuseApplicationRole(): void
    {
        /** @var object{me: string} $role */
        $role = DB::selectOne('select current_user as me');
        $appRole = (string) Config::get('ventpay.tenancy.app_role');

        if ($role->me === $appRole) {
            throw new RuntimeException(
                'Refusing to migrate as the application role: this migration grants a policy to '
                .'the table owner. Use --database=pgsql_owner.'
            );
        }
    }

    private function tableOwner(string $table): string
    {
        /** @var object{owner: string}|null $row */
        $row = DB::selectOne(
            'select pg_get_userbyid(relowner) as owner from pg_class where relname = ? and relkind = ?',
            [$table, 'r']
        );

        if ($row === null || preg_match('/^[a-z_][a-z0-9_]*$/', $row->owner) !== 1) {
            throw new RuntimeException("Cannot determine a usable owner for {$table}.");
        }

        return $row->owner;
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists plan_versions_frozen on plan_versions');

        foreach (['prices', 'price_tiers', 'plan_features'] as $table) {
            DB::statement("drop trigger if exists {$table}_frozen on {$table}");
        }

        DB::statement('drop function if exists ventpay_refuse_published_version_change()');
        DB::statement('drop function if exists ventpay_refuse_published_child_change()');

        foreach (['plan_versions', 'prices', 'price_tiers', 'plan_features'] as $table) {
            DB::statement("drop trigger if exists {$table}_no_truncate on {$table}");
        }

        DB::statement('drop function if exists ventpay_refuse_catalog_truncate()');

        Schema::dropIfExists('plan_features');
        Schema::dropIfExists('features');
        Schema::dropIfExists('price_tiers');
        Schema::dropIfExists('prices');
        Schema::dropIfExists('plan_versions');
        Schema::dropIfExists('plans');
        Schema::dropIfExists('products');
    }

    /**
     * A row trigger never sees a TRUNCATE, and a data migration runs as the
     * owner — which can truncate. Every published price would vanish from
     * under its running subscriptions, and the freeze would not have fired
     * once. The journal tables already carry this guard; the catalogue's
     * docblock claimed it without having it.
     */
    private function createTruncateGuards(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function ventpay_refuse_catalog_truncate() returns trigger as $ventpay$
            begin
              raise exception 'The catalogue is versioned: % cannot be truncated', tg_table_name
                using errcode = 'insufficient_privilege';
            end;
            $ventpay$ language plpgsql;
        SQL);

        foreach (['plan_versions', 'prices', 'price_tiers', 'plan_features'] as $table) {
            DB::statement(
                "create trigger {$table}_no_truncate before truncate on {$table}
                 for each statement execute function ventpay_refuse_catalog_truncate()"
            );
        }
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
            create or replace function ventpay_refuse_published_version_change() returns trigger as $ventpay$
            begin
              if tg_op = 'DELETE' then
                -- session_user, not current_user: inside a cascade from
                -- tenants the referential action already runs as the owner,
                -- so current_user would let everyone through.
                --
                -- The owner may delete a published version, because ending a
                -- tenant has to be possible — an offboarding or an erasure
                -- request cannot be blocked by the catalogue's own history.
                -- The application role may not, which is the boundary that
                -- matters: no request path can erase a version a running
                -- subscription is priced on.
                if old.published_at is not null
                   and session_user <> (select pg_get_userbyid(relowner) from pg_class where oid = tg_relid) then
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

            -- SECURITY DEFINER, and no separate helper: the lookups must not
            -- run under row level security (a tenant that cannot see a version
            -- would read published_at as null and the freeze would let the
            -- write through), and a trigger function cannot be called directly
            -- with an id, so it cannot become a "is this version published"
            -- oracle the way a plain function would.
            create or replace function ventpay_refuse_published_child_change() returns trigger as $ventpay$
            declare
              old_version uuid;
              new_version uuid;
              published timestamptz;
            begin
              -- Separate branches, not a CASE expression: plpgsql resolves every
              -- record field in an assignment, so `new.price_id` would be looked
              -- up on tables that have no such column and fail there.
              if tg_op <> 'INSERT' then
                if tg_table_name = 'price_tiers' then
                  select p.plan_version_id into old_version from prices p where p.id = old.price_id;

                  -- Fail closed on INSERT and UPDATE, where the parent has to
                  -- exist. On DELETE it usually does not: a cascade removes
                  -- the price first and then tells us to remove its tiers, so
                  -- raising here made every tiered draft undeletable — and
                  -- made a tenant that had ever had one impossible to close.
                  if old_version is null and tg_op <> 'DELETE' then
                    raise exception 'The price % of this tier is not visible', old.price_id
                      using errcode = 'check_violation';
                  end if;
                else
                  old_version := old.plan_version_id;
                end if;
              end if;

              if tg_op <> 'DELETE' then
                if tg_table_name = 'price_tiers' then
                  select p.plan_version_id into new_version from prices p where p.id = new.price_id;

                  if new_version is null then
                    raise exception 'The price % of this tier is not visible', new.price_id
                      using errcode = 'check_violation';
                  end if;
                else
                  new_version := new.plan_version_id;
                end if;
              end if;

              -- Ending a tenant has to stay possible, and a correction on an
              -- erasure request with it. The owner may delete these rows; the
              -- application role may not, which is the boundary that matters.
              -- Without this the cascade only worked by accident — whichever
              -- referential trigger fired first decided whether the lookup
              -- still found the version.
              if tg_op = 'DELETE'
                 and session_user = (select pg_get_userbyid(relowner) from pg_class where oid = tg_relid) then
                return old;
              end if;

              -- Both sides of an UPDATE. Checking only the new one would let a
              -- row be moved *out* from under a published version — the price
              -- would simply vanish from a version a running subscription is
              -- priced on, with no error at all.
              if old_version is not null then
                select pv.published_at into published from plan_versions pv where pv.id = old_version;

                if published is not null then
                  raise exception 'Plan version % is published and its rows cannot be changed', old_version
                    using errcode = 'check_violation';
                end if;
              end if;

              if new_version is not null then
                select pv.published_at into published from plan_versions pv where pv.id = new_version;

                if published is not null then
                  raise exception 'Plan version % is published and its rows cannot be changed', new_version
                    using errcode = 'check_violation';
                end if;
              end if;

              if tg_op = 'DELETE' then
                return old;
              end if;

              return new;
            end;
            $ventpay$ language plpgsql security definer set search_path = public, pg_temp;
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

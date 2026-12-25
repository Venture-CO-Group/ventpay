<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M7.3 (ADR 0008 3.): a country's own amount for a price.
 *
 * Expand-only: one new table, one new trigger function. Nothing existing is
 * altered, so it can run under load and a rollback of the code leaves it
 * unread.
 *
 * Mode-independent — the catalogue is shared by the test and the live world
 * (ADR 0004, owner decision 2026-10-14) — so the table carries no `livemode`
 * and is listed with `prices` among the mode-independent tables. A live-only
 * override would make a test-mode checkout quote a price the live one does not.
 *
 * Frozen with its version, like every row hanging off a price: the trigger
 * below refuses any change once the version is published. That is what keeps a
 * running subscription's resolved amount from moving (specifikáció 7.4, 8.2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_country_overrides', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('price_id');
            $table->char('country', 2);
            // Integer minor units of the PRICE's currency — there is no currency
            // column to disagree with it.
            $table->bigInteger('amount_minor');
            // The SSO subject, as the audit log keeps it: pseudonymous.
            $table->string('created_by_sub', 191)->nullable();
            $table->timestampsTz();

            $table->unique(['price_id', 'country']);
        });

        DB::statement(
            'alter table price_country_overrides add constraint price_country_overrides_price_same_tenant
             foreign key (tenant_id, price_id) references prices (tenant_id, id) on delete cascade'
        );

        DB::statement(
            "alter table price_country_overrides add constraint price_country_overrides_country_iso
             check (country ~ '^[A-Z]{2}\$')"
        );

        // The same ceiling the price API holds a price to: an amount that
        // overflows the money arithmetic would make a frozen plan unbillable.
        DB::statement(
            'alter table price_country_overrides add constraint price_country_overrides_amount_range
             check (amount_minor >= 0 and amount_minor <= 1000000000000000)'
        );

        $this->createFreezeTrigger();

        DB::statement(
            'create trigger price_country_overrides_no_truncate before truncate on price_country_overrides
             for each statement execute function ventpay_refuse_catalog_truncate()'
        );

        TenantPolicy::apply('price_country_overrides');
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists price_country_overrides_frozen on price_country_overrides');
        DB::statement('drop trigger if exists price_country_overrides_no_truncate on price_country_overrides');
        DB::statement('drop function if exists ventpay_refuse_published_override_change()');

        Schema::dropIfExists('price_country_overrides');
    }

    /**
     * Its own function rather than another branch of
     * `ventpay_refuse_published_child_change()`: that one has been rewritten
     * twice for tenant-spoofing oracles, and an additive table is no reason to
     * rewrite it a third time. This one starts from its final shape —
     * SECURITY DEFINER, every lookup filtered by the row's own tenant, and a
     * tenant mismatch handed to row level security before any lookup runs.
     *
     * It also refuses an override on a price that has no single amount (a
     * tiered or a metered one): the service says so first, and the database
     * says it for everything that does not come through the service.
     */
    private function createFreezeTrigger(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function ventpay_refuse_published_override_change() returns trigger as $ventpay$
            declare
              old_version uuid;
              new_version uuid;
              new_model text;
              published timestamptz;
              is_owner boolean;
              session_tenant uuid;
              row_tenant uuid;
            begin
              is_owner := session_user = (select pg_get_userbyid(relowner) from pg_class where oid = tg_relid);
              session_tenant := nullif(current_setting('ventpay.tenant_id', true), '')::uuid;
              row_tenant := coalesce(new.tenant_id, old.tenant_id);

              -- A row claiming another tenant is row level security's to
              -- refuse (its WITH CHECK answers 42501 uniformly); answering
              -- here first would turn this function into an oracle on
              -- whether a stranger's version is published.
              if not is_owner and row_tenant is distinct from session_tenant then
                if tg_op = 'DELETE' then
                  return old;
                end if;

                return new;
              end if;

              -- Ending a tenant, an erasure, a backfill: the owner may delete.
              if tg_op = 'DELETE' and is_owner then
                return old;
              end if;

              if tg_op <> 'INSERT' then
                select p.plan_version_id into old_version from prices p
                  where p.id = old.price_id and p.tenant_id = old.tenant_id;

                -- Fail closed where the parent has to exist. A DELETE does not
                -- need it: the cascade from a draft price removes the price
                -- first and then tells us to remove its overrides.
                if old_version is null and tg_op <> 'DELETE' then
                  raise exception 'The price % of this override is not visible', old.price_id
                    using errcode = 'check_violation';
                end if;
              end if;

              if tg_op <> 'DELETE' then
                select p.plan_version_id, p.model into new_version, new_model from prices p
                  where p.id = new.price_id and p.tenant_id = new.tenant_id;

                if new_version is null then
                  raise exception 'The price % of this override is not visible', new.price_id
                    using errcode = 'check_violation';
                end if;

                if new_model not in ('flat', 'per_unit', 'package') then
                  raise exception 'A % price cannot carry a country override', new_model
                    using errcode = 'check_violation';
                end if;
              end if;

              -- Both sides of an UPDATE: a row moved off a published version
              -- would vanish from under the subscriptions priced on it.
              if old_version is not null then
                select pv.published_at into published from plan_versions pv
                  where pv.id = old_version and pv.tenant_id = old.tenant_id;

                if published is not null then
                  raise exception 'Plan version % is published and its rows cannot be changed', old_version
                    using errcode = 'check_violation';
                end if;
              end if;

              if new_version is not null then
                select pv.published_at into published from plan_versions pv
                  where pv.id = new_version and pv.tenant_id = new.tenant_id;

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
            'create trigger price_country_overrides_frozen
             before insert or update or delete on price_country_overrides
             for each row execute function ventpay_refuse_published_override_change()'
        );
    }
};

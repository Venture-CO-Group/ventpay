<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * HUMAN-QUEUE #83: `ventpay_refuse_published_child_change()` closes a
 * cross-tenant oracle (PR #72 security review).
 *
 * The function is SECURITY DEFINER, on purpose — the freeze has to see a
 * plan_version and its prices even when the writing row's own row level
 * security would hide them. But every lookup it ran was by id alone, with
 * no tenant filter, so a raw application-role write naming another tenant's
 * UUID could tell three things apart purely from the error that came back:
 *
 * - a published version/price → the trigger's own check_violation
 * - a draft version/price → no exception from the trigger, so the write
 *   fell through to the real constraint (prices_version_same_tenant or
 *   price_tiers_price_same_tenant), a foreign_key_violation
 * - a nonexistent id → the same foreign_key_violation
 *
 * Published vs. draft was therefore readable from the SQLSTATE alone,
 * without ever reading a row the caller's own tenant could not see. The
 * token package trigger (PR #72) already filters its lookup on the row's
 * own tenant_id; this gives the plan-version trigger the same filter, so a
 * cross-tenant id behaves exactly like one that does not exist:
 *
 * - `prices`/`plan_features` (direct plan_version_id reference): the
 *   published_at lookup now also requires the plan_version to belong to
 *   the WRITING row's own tenant, so a foreign version reads as if it were
 *   absent, and the write falls through to the same foreign_key_violation
 *   a nonexistent id gets.
 * - `price_tiers` (indirect, through price_id): the intermediate lookup
 *   that resolves a price to its plan_version_id now also requires the
 *   price to belong to the tier's own tenant. A foreign price then resolves
 *   to no version at all, and the EXISTING "price is not visible" refusal —
 *   until now reserved for a price_id that does not exist — fires instead,
 *   which is exactly the outcome a nonexistent price_id already produced.
 *
 * `create or replace function`: the triggers already point at this name, so
 * nothing else in the migration needs to change.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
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
                  -- The row's own tenant as well: without it, a tier naming
                  -- another tenant's price_id would resolve to that price's
                  -- real plan_version_id here — and the trigger would go on
                  -- to answer "published or not" about a version this row's
                  -- tenant cannot see (HUMAN-QUEUE #83).
                  select p.plan_version_id into old_version from prices p
                    where p.id = old.price_id and p.tenant_id = old.tenant_id;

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
                  select p.plan_version_id into new_version from prices p
                    where p.id = new.price_id and p.tenant_id = new.tenant_id;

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
              --
              -- The row's own tenant, here too: for `prices` and
              -- `plan_features` old_version/new_version is the row's raw
              -- plan_version_id, never looked up — so without this filter a
              -- cross-tenant id would reach this select unfiltered and the
              -- published check would answer across the tenant boundary
              -- (HUMAN-QUEUE #83).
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
    }

    public function down(): void
    {
        // Restoring the pre-#83 body would reopen the oracle on a rollback;
        // the migration this replaces already carries the function's DROP in
        // its own down(), which still runs first in a full migrate:rollback.
        // Nothing to do here beyond that.
    }
};

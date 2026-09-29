<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * HUMAN-QUEUE #83 (b1), PR #91 review: `ventpay_refuse_published_child_change()`
 * still answers a cross-tenant oracle after the first fix — when the row's
 * own tenant_id is spoofed to the TARGET tenant.
 *
 * `2026_10_30_100000_the_catalog_freeze_trigger_stays_within_its_tenant.php`
 * filtered every lookup by the WRITING ROW's own `tenant_id`. That closes the
 * case where the row honestly belongs to the caller's tenant and only the
 * *referenced* id (`plan_version_id`, `price_id`) points elsewhere — but it
 * does nothing when the caller's `INSERT`/`UPDATE` statement itself sets
 * `tenant_id` to the TARGET tenant. In that shape the row's tenant_id
 * genuinely matches the row being asked about, so the tenant-scoped lookup
 * finds it and answers honestly — before Postgres ever gets to check whether
 * the row was allowed to claim that tenant_id in the first place.
 *
 * That check exists, and every scoped table already carries it: row level
 * security's own `WITH CHECK` (`TenantPolicy::apply()`), which refuses a row
 * whose `tenant_id` does not match the session's `ventpay.tenant_id` with a
 * uniform 42501. The catch is timing — Postgres evaluates a `BEFORE ROW`
 * trigger, including whatever it returns, BEFORE it evaluates `WITH CHECK`.
 * So a spoofed `tenant_id` reaches this trigger, and this trigger's own more
 * specific `check_violation` fires (and is reported back) before RLS ever
 * gets a say — a session bound to beta, inserting a row that claims
 * `tenant_id = alpha`, learns whether alpha's version is published from an
 * error RLS was supposed to have replaced with a uniform refusal.
 *
 * The fix has nothing to do with the lookups at all: it is a guard in front
 * of them. Before any lookup runs, the row's own tenant_id (`coalesce(new.
 * tenant_id, old.tenant_id)`) is compared against the SESSION's tenant. A
 * mismatch, for a non-owner caller, returns immediately — no lookup, no
 * exception — and the row falls through to RLS's `WITH CHECK` right after
 * this trigger returns, which refuses it with the same 42501 an ordinary
 * cross-tenant write already gets. The owner is exempt, mirroring the
 * DELETE-cascade exemption already in this function: a migration, a
 * backfill or a tenant-offboarding cascade runs with no session tenant
 * bound, and has to stay able to touch every tenant's rows.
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
              is_owner boolean;
              session_tenant uuid;
              row_tenant uuid;
            begin
              is_owner := session_user = (select pg_get_userbyid(relowner) from pg_class where oid = tg_relid);
              session_tenant := nullif(current_setting('ventpay.tenant_id', true), '')::uuid;
              row_tenant := coalesce(new.tenant_id, old.tenant_id);

              -- HUMAN-QUEUE #83 (b1): a spoofed tenant_id — the row claims a
              -- tenant that is not the session's — is refused here, before any
              -- lookup, so the only thing a caller ever learns is that RLS's
              -- own WITH CHECK said no. Skipped for the owner, who writes
              -- with no session tenant bound at all (a migration, a cascade,
              -- a backfill), exactly like the DELETE-cascade exemption below.
              if not is_owner and row_tenant is distinct from session_tenant then
                if tg_op = 'DELETE' then
                  return old;
                end if;

                return new;
              end if;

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
        // Restoring the pre-#91 body would reopen the tenant-spoofing oracle
        // on a rollback. The migration this replaces already carries the
        // function's DROP in its own down(), which still runs first in a
        // full migrate:rollback. Nothing to do here beyond that.
    }
};

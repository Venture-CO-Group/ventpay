<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * HUMAN-QUEUE #83 (b1), PR #91 review, mirrored onto the token package
 * trigger: same fix as
 * `2026_11_02_100000_the_catalog_freeze_trigger_stops_before_rls_can_be_asked.php`,
 * for `ventpay_refuse_published_token_package_price_change()`.
 *
 * The PR #72 review already filters the lookup by the writing row's own
 * tenant_id — which answers honestly when the caller's own statement sets
 * that tenant_id to the TARGET tenant, because the row then genuinely
 * belongs to the tenant being asked about. A BEFORE ROW trigger runs before
 * RLS's WITH CHECK, so that answer (published or not, via check_violation)
 * reaches the caller before RLS ever gets to refuse the spoofed tenant_id
 * with its own uniform 42501.
 *
 * Same fix: before the lookup, refuse — no lookup, no exception — when the
 * row's own tenant_id does not match the SESSION's tenant, for a non-owner
 * caller. The row then falls through to RLS's WITH CHECK.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function ventpay_refuse_published_token_package_price_change() returns trigger as $ventpay$
            declare
              published timestamptz;
              is_owner boolean;
              session_tenant uuid;
              row_tenant uuid;
            begin
              is_owner := session_user = (select pg_get_userbyid(relowner) from pg_class where oid = tg_relid);
              session_tenant := nullif(current_setting('ventpay.tenant_id', true), '')::uuid;
              row_tenant := coalesce(new.tenant_id, old.tenant_id);

              -- HUMAN-QUEUE #83 (b1): refused before any lookup when the row
              -- claims a tenant that is not the session's — see the sibling
              -- migration's docblock for the full mechanism. Skipped for the
              -- owner, exactly like the DELETE-cascade exemption below.
              if not is_owner and row_tenant is distinct from session_tenant then
                if tg_op = 'DELETE' then
                  return old;
                end if;

                return new;
              end if;

              if tg_op = 'DELETE'
                 and session_user = (select pg_get_userbyid(relowner) from pg_class where oid = tg_relid) then
                return old;
              end if;

              -- Both sides of an UPDATE: a price moved OUT from under a
              -- published package would vanish from it without an error.
              if tg_op <> 'INSERT' then
                -- The row's own tenant as well: without it, a write naming another
                -- tenant's package would answer "published or not" across the
                -- tenant boundary through which error comes back.
                select tp.published_at into published from token_packages tp
                  where tp.id = old.token_package_id and tp.tenant_id = old.tenant_id;

                if published is not null then
                  raise exception 'Token package % is published and its prices cannot be changed', old.token_package_id
                    using errcode = 'check_violation';
                end if;
              end if;

              if tg_op <> 'DELETE' then
                select tp.published_at into published from token_packages tp
                  where tp.id = new.token_package_id and tp.tenant_id = new.tenant_id;

                if published is not null then
                  raise exception 'Token package % is published and its prices cannot be changed', new.token_package_id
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
        // on a rollback; the migration that created this function carries
        // its own DROP, which still runs first in a full migrate:rollback.
    }
};

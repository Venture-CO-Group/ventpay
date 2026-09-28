<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Token packages in the catalogue (M6.4b PR 2 — specifikáció 17).
 *
 * A package is what a customer buys tokens in: a product's tokens, a count, an
 * optional lifetime, and a price. Three rules are the database's rather than
 * the application's:
 *
 * - ONE TAX RATE KIND PER PRODUCT. A package is a single-purpose voucher (owner
 *   decision, 2026-09-26), which holds only while everything its tokens can be
 *   spent on is taxed alike — and a wallet is one product's tokens. So the
 *   product carries the kind its packages are sold at, and a package's
 *   (product, kind) is a foreign key into it: a second kind for the same
 *   product cannot be inserted, and the first cannot be changed while a
 *   package uses it. Never a RATE — only the kind the Tax module is asked for.
 * - FORINT ONLY in v1 (M6.4b plan, 5.6): a foreign-currency fiscal document
 *   cannot be issued today (#3 (d)), and the release of a foreign-currency
 *   liability needs its own work. A check, so that lifting it is a migration
 *   somebody decides on.
 * - A PUBLISHED PACKAGE IS FROZEN, like a published plan version: an order
 *   points at it, and the document's line says what was bought. Only `active`
 *   may change — taking a package off sale.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->refuseApplicationRole();

        Schema::table('products', function (Blueprint $table): void {
            // Null until the product's first token package is created.
            $table->string('token_tax_rate_kind', 16)->nullable();
        });

        DB::statement(
            "alter table products add constraint products_token_tax_rate_kind_known
             check (token_tax_rate_kind is null or token_tax_rate_kind in ('standard', 'reduced', 'zero', 'exempt'))"
        );
        DB::statement(
            'alter table products add constraint products_tenant_token_kind_unique
             unique (tenant_id, id, token_tax_rate_kind)'
        );

        Schema::create('token_packages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('product_id');
            $table->string('key', 64);
            $table->string('name', 200);
            $table->bigInteger('token_count');
            // Null is "never expires", which is not the same as zero days.
            $table->integer('expires_after_days')->nullable();
            $table->string('tax_rate_kind', 16);
            $table->boolean('active')->default(true);
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'product_id', 'key']);
            $table->unique(['tenant_id', 'id']);
        });

        // The tenant, the product and the kind in one key: a package of
        // another tenant's product, or at another kind than its product's,
        // cannot exist.
        DB::statement(
            'alter table token_packages add constraint token_packages_product_kind
             foreign key (tenant_id, product_id, tax_rate_kind)
             references products (tenant_id, id, token_tax_rate_kind) on delete cascade'
        );
        DB::statement('alter table token_packages add constraint token_packages_count_positive check (token_count > 0)');
        DB::statement(
            'alter table token_packages add constraint token_packages_expiry_positive
             check (expires_after_days is null or expires_after_days > 0)'
        );

        Schema::create('token_package_prices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('token_package_id');
            $table->char('currency', 3);
            $table->bigInteger('amount_minor');
            $table->timestampsTz();

            $table->unique(['token_package_id', 'currency']);
        });

        DB::statement(
            'alter table token_package_prices add constraint token_package_prices_package_same_tenant
             foreign key (tenant_id, token_package_id) references token_packages (tenant_id, id) on delete cascade'
        );
        DB::statement('alter table token_package_prices add constraint token_package_prices_amount_positive check (amount_minor > 0)');
        DB::statement("alter table token_package_prices add constraint token_package_prices_forint_only check (currency = 'HUF')");

        TenantPolicy::apply('token_packages');
        TenantPolicy::apply('token_package_prices');

        // The freeze lookup reads the package from a price's trigger, and the
        // owner is not exempt from FORCE ROW LEVEL SECURITY — without this the
        // lookup finds nothing on a managed database and lets every write
        // through. Same pattern as the plan versions' catalog_freeze_lookup.
        DB::statement(
            'create policy token_package_freeze_lookup on token_packages
             for select to '.$this->tableOwner('token_packages').' using (true)'
        );

        $this->createFreezeTriggers();
        $this->createTruncateGuards();
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists token_packages_frozen on token_packages');
        DB::statement('drop trigger if exists token_package_prices_frozen on token_package_prices');
        DB::statement('drop function if exists ventpay_refuse_published_token_package_change()');
        DB::statement('drop function if exists ventpay_refuse_published_token_package_price_change()');

        foreach (['token_packages', 'token_package_prices'] as $table) {
            DB::statement("drop trigger if exists {$table}_no_truncate on {$table}");
        }

        Schema::dropIfExists('token_package_prices');
        Schema::dropIfExists('token_packages');

        DB::statement('alter table products drop constraint if exists products_tenant_token_kind_unique');
        DB::statement('alter table products drop constraint if exists products_token_tax_rate_kind_known');

        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('token_tax_rate_kind');
        });
    }

    private function createFreezeTriggers(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function ventpay_refuse_published_token_package_change() returns trigger as $ventpay$
            begin
              if tg_op = 'DELETE' then
                -- The owner may delete — an offboarding or an erasure cascade
                -- has to stay possible; the application role may not.
                if old.published_at is not null
                   and session_user <> (select pg_get_userbyid(relowner) from pg_class where oid = tg_relid) then
                  raise exception 'Token package % is published and cannot be deleted', old.id
                    using errcode = 'check_violation';
                end if;

                return old;
              end if;

              if old.published_at is not null then
                -- Taking it off sale is the one change a published package
                -- allows. Everything an order or a document line points at
                -- stays as it was sold.
                if new.id is distinct from old.id
                   or new.tenant_id is distinct from old.tenant_id
                   or new.product_id is distinct from old.product_id
                   or new.key is distinct from old.key
                   or new.name is distinct from old.name
                   or new.token_count is distinct from old.token_count
                   or new.expires_after_days is distinct from old.expires_after_days
                   or new.tax_rate_kind is distinct from old.tax_rate_kind
                   or new.published_at is distinct from old.published_at
                   or new.created_at is distinct from old.created_at then
                  raise exception 'Token package % is published and cannot be changed', old.id
                    using errcode = 'check_violation';
                end if;

                -- One way only: a package taken off sale is not offered
                -- again. Selling it again is a new package, with its own
                -- audit trail.
                if old.active = false and new.active = true then
                  raise exception 'Token package % was taken off sale and cannot be put back', old.id
                    using errcode = 'check_violation';
                end if;
              end if;

              return new;
            end;
            $ventpay$ language plpgsql;

            -- SECURITY DEFINER: the package lookup must not run under the
            -- caller's row level security, or a row it cannot see reads as a
            -- draft and the freeze lets the write through.
            create or replace function ventpay_refuse_published_token_package_price_change() returns trigger as $ventpay$
            declare
              published timestamptz;
            begin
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

            create trigger token_packages_frozen before update or delete on token_packages
              for each row execute function ventpay_refuse_published_token_package_change();

            create trigger token_package_prices_frozen before insert or update or delete on token_package_prices
              for each row execute function ventpay_refuse_published_token_package_price_change();
        SQL);
    }

    /**
     * A row trigger never sees a TRUNCATE, and the owner can truncate. Reuses
     * the catalogue's guard function.
     */
    private function createTruncateGuards(): void
    {
        foreach (['token_packages', 'token_package_prices'] as $table) {
            DB::statement(
                "create trigger {$table}_no_truncate before truncate on {$table}
                 for each statement execute function ventpay_refuse_catalog_truncate()"
            );
        }
    }

    private function refuseApplicationRole(): void
    {
        /** @var object{me: string} $role */
        $role = DB::selectOne('select current_user as me');

        if ($role->me === (string) Config::get('ventpay.tenancy.app_role')) {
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
};

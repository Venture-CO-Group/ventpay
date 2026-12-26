<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M7.8b (ADR 0014): connector secrets entered from the admin, sealed with the family KMS.
 *
 * Two new tables, one per owning module — a secret is a row of its own, not a column on the account, so the
 * accounts' column allow-lists stay as they were and the grant can be narrow. `sealed` is a SealedSecret v2
 * (the `kid` column repeats the key id for `ventpay:secrets:kek-status`; a test holds the two equal). No
 * fingerprint, prefix, last four characters or length is stored: nothing of the value outside the envelope.
 *
 * Like their accounts these tables are tenant-scoped and carry the world as an attribute, with no mode policy:
 * the connector screen lists both worlds. A live key in the test world is refused by the schema (`key_mode`
 * must equal the row's world), and the composite foreign key (tenant, world, account) keeps a secret on an
 * account of its own tenant and world.
 *
 * `gateway_accounts.credential_source` now allows 'kms' (the seam the first migration's comment promised);
 * `invoicer_accounts.credential_source` is new: NOT NULL with a constant default, so existing accounts are
 * 'env' without a backfill — the production owner is bound by FORCE ROW LEVEL SECURITY and would update
 * nothing (a constant default is a catalogue change, not a table rewrite). A CHECK needs no row read through
 * RLS, so it validates against the real rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'gateway_account_secrets' => ['gateway_accounts', "'api_key'"],
            'invoicer_account_secrets' => ['invoicer_accounts', "'agent_key'"],
        ] as $table => [$parent, $slots]) {
            Schema::create($table, function (Blueprint $t): void {
                $t->uuid('id')->primary();
                $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $t->boolean('livemode');
                $t->uuid('account_id');
                $t->string('slot', 32);
                $t->text('sealed');
                $t->string('kid', 16);
                $t->string('key_mode', 8);
                $t->string('set_by_sub', 128)->nullable();
                $t->timestampTz('set_at');
                $t->timestampsTz();

                $t->unique(['tenant_id', 'livemode', 'account_id', 'slot']);
            });

            DB::statement("alter table {$table} add constraint {$table}_account_same_tenant_and_world
                foreign key (tenant_id, livemode, account_id) references {$parent} (tenant_id, livemode, id) on delete cascade");
            DB::statement("alter table {$table} add constraint {$table}_slot_known check (slot in ({$slots}))");
            DB::statement("alter table {$table} add constraint {$table}_key_mode_is_the_world check (key_mode = case when livemode then 'live' else 'test' end)");
            DB::statement("alter table {$table} add constraint {$table}_kid_shape check (kid ~ '^[a-z0-9]{1,16}$')");

            TenantPolicy::apply($table, ['select', 'insert', 'update', 'delete']);
        }

        // Add the new rule beside the old one, then drop the old: no window without a constraint.
        DB::statement("alter table gateway_accounts add constraint gateway_accounts_credential_source_env_or_kms check (credential_source in ('env', 'kms')) not valid");
        DB::statement('alter table gateway_accounts validate constraint gateway_accounts_credential_source_env_or_kms');
        DB::statement('alter table gateway_accounts drop constraint if exists gateway_accounts_credential_source_known');

        DB::statement("alter table invoicer_accounts add column if not exists credential_source varchar(16) not null default 'env'");
        DB::statement("alter table invoicer_accounts add constraint invoicer_accounts_credential_source_env_or_kms check (credential_source in ('env', 'kms')) not valid");
        DB::statement('alter table invoicer_accounts validate constraint invoicer_accounts_credential_source_env_or_kms');
    }

    /**
     * A development and CI convenience only. Under FORCE ROW LEVEL SECURITY the production owner sees no tenant's
     * rows without that tenant bound, so the UPDATE below would touch none and leave `kms` rows under the old CHECK.
     * Production rolls back by redeploying the previous image: the migration is expand-only, the old code ignores it.
     */
    public function down(): void
    {
        DB::statement('alter table invoicer_accounts drop constraint if exists invoicer_accounts_credential_source_env_or_kms');
        DB::statement('alter table invoicer_accounts drop column if exists credential_source');

        // Only sound while no account has moved to kms (the sealed rows go with the tables).
        DB::statement("update gateway_accounts set credential_source = 'env' where credential_source = 'kms'");
        DB::statement("alter table gateway_accounts add constraint gateway_accounts_credential_source_known check (credential_source in ('env')) not valid");
        DB::statement('alter table gateway_accounts drop constraint if exists gateway_accounts_credential_source_env_or_kms');

        Schema::dropIfExists('invoicer_account_secrets');
        Schema::dropIfExists('gateway_account_secrets');
    }
};

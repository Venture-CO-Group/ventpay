<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Token movements can be compacted (M6.6d — HUMAN-QUEUE #54).
 *
 * The movements had no end: the balance is derived from them, so deleting old
 * ones changes what the customer has. Compaction removes only what nets to
 * zero — exhausted purchases and the draws that took exactly from them — and
 * leaves an `opening` row saying so; the balance is bit for bit the same.
 *
 * The consumption keys of removed draws go too, and a retried key must not
 * deduct again: `token_compacted_keys` keeps a KEYED digest of each (the same
 * HMAC the usage references use — a plain hash of a guessable key would let
 * anyone confirm a guess), and a consumption checks it under the wallet lock.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table token_transactions drop constraint token_transactions_kind_allowed');
        DB::statement(
            "alter table token_transactions add constraint token_transactions_kind_allowed
             check (kind in ('purchase', 'consumption', 'expiry', 'adjustment', 'refund', 'opening'))"
        );
        DB::statement('alter table token_transactions drop constraint token_transactions_sign_matches_kind');
        DB::statement(
            "alter table token_transactions add constraint token_transactions_sign_matches_kind
             check (
                (kind = 'purchase' and amount > 0)
                or (kind in ('consumption', 'expiry') and amount < 0)
                or (kind in ('adjustment', 'refund'))
                or (kind = 'opening' and amount = 0)
             )"
        );

        Schema::create('token_compacted_keys', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('wallet_id');
            $table->string('key_id', 16);
            $table->char('key_digest', 64);
            $table->timestampTz('created_at');

            $table->unique(['tenant_id', 'key_digest']);
        });

        DB::statement(
            'alter table token_compacted_keys add constraint token_compacted_keys_wallet_same_tenant
             foreign key (tenant_id, wallet_id) references token_wallets (tenant_id, id) on delete cascade'
        );

        TenantPolicy::apply('token_compacted_keys', ['select', 'insert']);
    }

    public function down(): void
    {
        Schema::dropIfExists('token_compacted_keys');

        DB::statement('alter table token_transactions drop constraint token_transactions_sign_matches_kind');
        DB::statement(
            "alter table token_transactions add constraint token_transactions_sign_matches_kind
             check (
                (kind = 'purchase' and amount > 0)
                or (kind in ('consumption', 'expiry') and amount < 0)
                or (kind in ('adjustment', 'refund'))
             )"
        );
        DB::statement('alter table token_transactions drop constraint token_transactions_kind_allowed');
        DB::statement(
            "alter table token_transactions add constraint token_transactions_kind_allowed
             check (kind in ('purchase', 'consumption', 'expiry', 'adjustment', 'refund'))"
        );
    }
};

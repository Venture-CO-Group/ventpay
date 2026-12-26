<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M7.8b (ADR 0014; owner decision 2026-12-26, HUMAN-QUEUE #155 (a) withdrawn): a merchant's agent key moves from the
 * framework Encrypter (`key_ciphertext`, `vpms1.`) to the family KMS (`key_sealed`, SealedSecret v2).
 *
 * Expand only, for one release of both readers: the new columns are nullable, the old ones stop being required,
 * and a row must hold at least one form of its key. Writes go to the KMS columns only; the reader takes the
 * KMS form when it is there and the old one otherwise. `ventpay:secrets:migrate-merchant-keys` moves the rest.
 * No backfill here: the production owner is bound by FORCE ROW LEVEL SECURITY and would update nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table merchant_invoicer_accounts add column if not exists key_sealed text');
        DB::statement('alter table merchant_invoicer_accounts add column if not exists key_kid varchar(16)');
        DB::statement('alter table merchant_invoicer_accounts alter column key_ciphertext drop not null');
        DB::statement('alter table merchant_invoicer_accounts alter column key_id drop not null');

        // The old shape checks already let a NULL through (a CHECK on NULL is not false). Added NOT VALID, then
        // validated: a CHECK is read without row level security.
        DB::statement('alter table merchant_invoicer_accounts add constraint merchant_invoicer_accounts_one_key_form_check
            check (key_ciphertext is not null or key_sealed is not null) not valid');
        DB::statement('alter table merchant_invoicer_accounts validate constraint merchant_invoicer_accounts_one_key_form_check');
        DB::statement("alter table merchant_invoicer_accounts add constraint merchant_invoicer_accounts_key_kid_check
            check (key_kid is null or key_kid ~ '^[a-z0-9]{1,16}\$') not valid");
        DB::statement('alter table merchant_invoicer_accounts validate constraint merchant_invoicer_accounts_key_kid_check');
        DB::statement('alter table merchant_invoicer_accounts add constraint merchant_invoicer_accounts_key_sealed_has_kid_check
            check ((key_sealed is null) = (key_kid is null)) not valid');
        DB::statement('alter table merchant_invoicer_accounts validate constraint merchant_invoicer_accounts_key_sealed_has_kid_check');
    }

    /**
     * A development and CI convenience only. The guard below reads `merchant_invoicer_accounts`, which under FORCE ROW
     * LEVEL SECURITY the production owner sees empty without a tenant bound — it would pass and then fail on a KMS-only
     * row. Production rolls back by redeploying the previous image (expand-only); see the rollback note in
     * docs/elesitesi-lepesek.md for keys written after the release.
     */
    public function down(): void
    {
        // Only sound while every key still has its old form: a KMS-only row cannot go back.
        if (DB::selectOne('select 1 as x from merchant_invoicer_accounts where key_ciphertext is null limit 1') !== null) {
            throw new RuntimeException('Refusing to drop the KMS key columns: a merchant key exists only in them.');
        }

        DB::statement('alter table merchant_invoicer_accounts drop constraint if exists merchant_invoicer_accounts_key_sealed_has_kid_check');
        DB::statement('alter table merchant_invoicer_accounts drop constraint if exists merchant_invoicer_accounts_key_kid_check');
        DB::statement('alter table merchant_invoicer_accounts drop constraint if exists merchant_invoicer_accounts_one_key_form_check');
        DB::statement('alter table merchant_invoicer_accounts alter column key_id set not null');
        DB::statement('alter table merchant_invoicer_accounts alter column key_ciphertext set not null');
        DB::statement('alter table merchant_invoicer_accounts drop column if exists key_kid');
        DB::statement('alter table merchant_invoicer_accounts drop column if exists key_sealed');
    }
};

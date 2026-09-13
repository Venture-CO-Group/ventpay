<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which provider account a tenant's payments go through.
 *
 * Deliberately holds **no secret**. Specifikáció 21.2 asks for the keys to be
 * stored here encrypted with a `@venture/kms` envelope under a per-tenant KEK
 * — and `@venture/kms` is not live. The platform rule for a host that does not
 * exist yet is a TODO, never a temporary implementation of our own, and
 * inventing envelope encryption for payment credentials is the worst possible
 * place to break that rule.
 *
 * So until the KMS is wired in: the secret comes from the environment, one set
 * per deployment, and this table records *which account that credential is
 * for*. That makes the common disaster detectable — a test key against a live
 * account, or the wrong tenant's account — instead of silent. It does not make
 * per-tenant keys possible; that is HUMAN-QUEUE #22, and it blocks onboarding
 * a tenant with their own Stripe account.
 *
 * `credential_source` is the seam: today only 'env' is allowed, and the CHECK
 * is what stops someone adding a `secret` column to this table without
 * noticing that the KMS is still missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_accounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('provider', 32);
            // The provider's own account identifier — `acct_...` for Stripe.
            // Not a secret: it appears in every dashboard URL.
            $table->string('external_account_id', 128);
            // Whether this account is the provider's live one. Kept here as
            // well as in the credential so a test key pointed at a live
            // account is a mismatch somebody can find.
            $table->boolean('livemode');
            $table->string('credential_source', 16);
            // Which webhook endpoint the provider is configured to call. Used
            // to tell "we were never told" from "we were told and dropped it".
            $table->string('webhook_endpoint_id', 128)->nullable();
            $table->string('display_name', 120);
            $table->timestampTz('verified_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'provider']);
            // Composite, so anything referencing an account cannot reach
            // across tenants — the same shape every other table here uses.
            $table->unique(['tenant_id', 'id']);
        });

        DB::statement(
            "alter table gateway_accounts add constraint gateway_accounts_provider_known
             check (provider in ('stripe'))"
        );

        // The seam, and the reason it is a constraint rather than a comment:
        // adding 'kms' here is a deliberate act that makes somebody look at
        // whether the KMS is actually live.
        DB::statement(
            "alter table gateway_accounts add constraint gateway_accounts_credential_source_known
             check (credential_source in ('env'))"
        );

        // The CHECK above constrains a *value*, not the shape of the table:
        // nothing here stops a later migration adding an `encrypted_credential`
        // column while `credential_source` stays 'env'. The guard that would
        // catch that is the column allow-list in
        // tests/Feature/Payments/GatewayAccountTest.php, which fails on any
        // column this table was not designed to have. Said plainly because the
        // opposite belief — "the constraint prevents it" — is how the column
        // gets added.
        TenantPolicy::apply('gateway_accounts');
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_accounts');
    }
};

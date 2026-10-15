<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ventPay's own short-lived redirect for a customer challenge (HUMAN-QUEUE
 * #25/#90 (a), owner decision 2026-10-15).
 *
 * The provider's challenge address carries its own capability — on Stripe the
 * intent's `client_secret` — and it used to travel in `payment.requires_action`
 * through the outbox (30 days) and the delivery queue (~36 hours). Now the
 * event carries `/r/{token}`, and this table turns the token into the address
 * for as long as the challenge is worth answering.
 *
 * NOT tenant-scoped, deliberately, and with no tenant column at all: the
 * customer's browser follows the link with nobody bound, and row level
 * security would answer it with nothing. What protects a row is the token — 256
 * bits, kept only as a SHA-256 hash — and the address is encrypted with the
 * application key. No amount, no customer, no tenant: a stolen row is an
 * expiring ciphertext.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_action_links', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('token_hash', 64)->unique();
            $table->uuid('payment_id');
            $table->text('url_encrypted');
            $table->timestampTz('expires_at');
            $table->timestampTz('created_at');

            $table->index('expires_at');
        });

        // Select to follow, insert to issue, delete to sweep the expired ones
        // as new ones are issued — the table holds nothing worth an audit.
        DB::statement('grant select, insert, delete on payment_action_links to '.$this->role());
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_action_links');
    }

    private function role(): string
    {
        $role = (string) Config::get('ventpay.tenancy.app_role');

        if (preg_match('/^[a-z_][a-z0-9_]*$/', $role) !== 1) {
            throw new RuntimeException("Refusing to use '{$role}' as a role name.");
        }

        return $role;
    }
};

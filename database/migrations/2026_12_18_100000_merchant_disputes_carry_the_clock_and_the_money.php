<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connect V4c, the dispute lifecycle (ADR 0012 13., spec 12.6): the mirror
 * keeps what the outbound events publish.
 *
 * - `evidence_due_by`: the provider's deadline for the merchant's evidence,
 *   from the read-back dispute (`merchant_payment.disputed`). Null for an
 *   inquiry or a dispute already closed.
 * - `funds_withdrawn`: the provider took the disputed money from the
 *   merchant's balance at some point — false for an inquiry that closed
 *   without a chargeback (`merchant_dispute.closed`, the meaning of the
 *   platform's `dispute.won.funds_withdrawn`, webhook-consumers 3.0.2).
 *
 * Additive and nullable or defaulted: nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('merchant_disputes', function (Blueprint $table): void {
            $table->timestampTz('evidence_due_by')->nullable();
            $table->boolean('funds_withdrawn')->default(false);
            // An inquiry (the card network's question, no chargeback yet) may
            // escalate to a chargeback under the same id (review B2).
            $table->boolean('is_inquiry')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('merchant_disputes', function (Blueprint $table): void {
            $table->dropColumn(['evidence_due_by', 'funds_withdrawn', 'is_inquiry']);
        });
    }
};

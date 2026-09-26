<?php

declare(strict_types=1);

use App\Modules\Billing\Infrastructure\DocumentTax;
use App\Modules\Tax\Domain\ReviewReason;
use App\Modules\Tax\Domain\UndeterminableTax;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Minden ok, amit a futás egy bizonylatra írhat, benne van a CHECK listájában.
 *
 * A lista a migrációban kézzel van felírva. Ha az enum új esetet kap, a
 * bizonylat beszúrása CHECK-hibával száll el, a futás tétele óránként újra
 * elbukik, és a bizonylat soha nem jön létre (venture-reviewer, PR #63).
 */
it('a ReviewReason minden esete és a futás saját okai beírhatók a billing_documents.tax_review_reason oszlopba', function () {
    $definition = (string) DB::selectOne(
        "select pg_get_constraintdef(oid) as def from pg_constraint where conname = 'billing_documents_tax_review_reason_known'"
    )->def;

    $reasons = [
        ...array_map(fn (ReviewReason $case): string => $case->value, ReviewReason::cases()),
        UndeterminableTax::NO_RATE,
        UndeterminableTax::NO_RULE,
        DocumentTax::RATE_CHANGED,
        DocumentTax::INVALID_TAX_IDENTITY,
    ];

    foreach ($reasons as $reason) {
        expect($definition)->toContain("'{$reason}'");
    }
});

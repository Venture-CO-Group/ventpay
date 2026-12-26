<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Query\DocumentPosting;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Reporting\Domain\Accounting\VatAnalytics;

/**
 * M7.10: an entry that names no billing document is booked in the
 * `unclassified` bucket, but it is NOT a document: the bucket's document count
 * counts documents.
 */
it('a bizonylat nélküli tétel nem számít bizonylatnak', function () {
    $huf = new Currency('HUF', 0);

    $vat = VatAnalytics::build(
        [new DocumentPosting(null, 500)],
        [new DocumentPosting(null, 1_000)],
        [],
        Money::of(500, $huf),
        Money::of(1_000, $huf),
        $huf,
    );

    expect($vat->buckets)->toHaveCount(1)
        ->and($vat->buckets[0]->documents)->toBe(0)
        ->and($vat->agreesWithLedger())->toBeTrue();
});

it('két tétel ugyanarról a bizonylatról egy bizonylat', function () {
    $huf = new Currency('HUF', 0);
    $id = '00000000-0000-4000-8000-0000000000c1';

    $vat = VatAnalytics::build(
        [new DocumentPosting($id, 270)],
        [new DocumentPosting($id, 1_000)],
        [],
        Money::of(270, $huf),
        Money::of(1_000, $huf),
        $huf,
    );

    expect($vat->buckets[0]->documents)->toBe(1);
});

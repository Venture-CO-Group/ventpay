<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Query\DocumentPosting;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Reporting\Domain\Accounting\VatAnalytics;
use App\Modules\Reporting\Domain\Accounting\VatBucket;
use App\Modules\Tax\Domain\RecordedDetermination;
use App\Modules\Tax\Domain\TaxTreatment;

/**
 * `.claude/rules/money.md`: pénzt számoló kódra property-based teszt.
 *
 * A tulajdonság, amit a riport ígér: a kulcs/ország/kezelés (OSS, fordított
 * adózás) szerinti bontás részei BITRE a főkönyvi összeg — bármilyen
 * bizonylat-halmazra, előjelekkel (helyesbítő), határozat nélküli és
 * bizonylat nélküli tételekkel együtt. Fix maggal, hogy egy bukás
 * reprodukálható legyen.
 */
function vat_random_world(int $seed): array
{
    mt_srand($seed);

    $treatments = [TaxTreatment::Domestic, TaxTreatment::Oss, TaxTreatment::ReverseCharge, TaxTreatment::OutsideScope, TaxTreatment::ManualReview];
    $countries = ['HU', 'DE', 'AT', 'FR', null];
    $rates = [0, 500, 1_800, 2_000, 2_700];

    $vat = [];
    $revenue = [];
    $determinations = [];
    $count = mt_rand(0, 40);

    for ($i = 0; $i < $count; $i++) {
        $id = sprintf('00000000-0000-4000-8000-%012d', $i);

        // Most documents are decided; some are not (older, or manual).
        if (mt_rand(0, 5) > 0) {
            $determinations[$id] = new RecordedDetermination(
                $treatments[mt_rand(0, 4)],
                $rates[mt_rand(0, 4)],
                '',
                $countries[mt_rand(0, 4)],
            );
        }

        // Signed, as the ledger books them: a credit note drives a document negative.
        $revenue[] = new DocumentPosting($id, mt_rand(-5_000_000, 90_000_000));

        // A reverse-charge document has no VAT posting at all.
        if (mt_rand(0, 3) > 0) {
            $vat[] = new DocumentPosting($id, mt_rand(-1_500_000, 25_000_000));
        }
    }

    // Entries that name no document.
    if (mt_rand(0, 1) === 1) {
        $vat[] = new DocumentPosting(null, mt_rand(-10_000, 90_000));
        $revenue[] = new DocumentPosting(null, mt_rand(-10_000, 90_000));
    }

    return [$vat, $revenue, $determinations];
}

it('a részek összege bitre a főkönyvi összeg, minden bontásban', function (int $seed) {
    $huf = new Currency('HUF', 0);
    [$vat, $revenue, $determinations] = vat_random_world($seed);

    $ledgerVat = array_sum(array_map(fn (DocumentPosting $p): int => $p->hufMinor, $vat));
    $ledgerNet = array_sum(array_map(fn (DocumentPosting $p): int => $p->hufMinor, $revenue));

    $analytics = VatAnalytics::build($vat, $revenue, $determinations, Money::of($ledgerVat, $huf), Money::of($ledgerNet, $huf), $huf);

    expect($analytics->totalVat())->toBe($ledgerVat)
        ->and($analytics->totalNet())->toBe($ledgerNet)
        ->and($analytics->agreesWithLedger())->toBeTrue()
        ->and(array_sum(array_column($analytics->byRate(), 'vat')))->toBe($ledgerVat)
        ->and(array_sum(array_column($analytics->byCountry(), 'vat')))->toBe($ledgerVat)
        ->and(array_sum(array_column($analytics->byTreatment(), 'vat')))->toBe($ledgerVat)
        ->and(array_sum(array_column($analytics->byRate(), 'net')))->toBe($ledgerNet)
        ->and(array_sum(array_column($analytics->byCountry(), 'net')))->toBe($ledgerNet)
        ->and(array_sum(array_column($analytics->byTreatment(), 'net')))->toBe($ledgerNet);
})->with(range(1, 300));

it('a határozat nélküli bizonylat külön, besorolatlan vödörbe kerül, nem vész el', function () {
    $huf = new Currency('HUF', 0);
    $id = '00000000-0000-4000-8000-000000000001';

    $analytics = VatAnalytics::build(
        [new DocumentPosting($id, 2_700), new DocumentPosting(null, 100)],
        [new DocumentPosting($id, 10_000)],
        [],
        Money::of(2_800, $huf),
        Money::of(10_000, $huf),
        $huf,
    );

    expect($analytics->buckets)->toHaveCount(1)
        ->and($analytics->buckets[0]->treatment)->toBe(VatBucket::UNCLASSIFIED)
        ->and($analytics->buckets[0]->vat->amountMinor)->toBe(2_800)
        // The entry with no document is booked here, but it is not a document (review round, item 4).
        ->and($analytics->buckets[0]->documents)->toBe(1);
});

it('a kulcs, az ország és a kezelés a határozatból jön, soha nem az összegekből', function () {
    $huf = new Currency('HUF', 0);
    $oss = '00000000-0000-4000-8000-0000000000a1';
    $rc = '00000000-0000-4000-8000-0000000000a2';

    $analytics = VatAnalytics::build(
        [new DocumentPosting($oss, 1_900)],
        [new DocumentPosting($oss, 10_000), new DocumentPosting($rc, 5_000)],
        [
            $oss => new RecordedDetermination(TaxTreatment::Oss, 1_900, 'oss', 'DE'),
            $rc => new RecordedDetermination(TaxTreatment::ReverseCharge, 0, 'reverse charge', 'DE'),
        ],
        Money::of(1_900, $huf),
        Money::of(15_000, $huf),
        $huf,
    );

    expect($analytics->byTreatment())->toBe(['oss' => ['net' => 10_000, 'vat' => 1_900], 'reverse_charge' => ['net' => 5_000, 'vat' => 0]])
        ->and($analytics->byCountry())->toBe(['DE' => ['net' => 15_000, 'vat' => 1_900]])
        ->and($analytics->byRate())->toBe(['0' => ['net' => 5_000, 'vat' => 0], '1900' => ['net' => 10_000, 'vat' => 1_900]]);
});

it('ha a főkönyvi összeg eltér a részek összegétől, a riport a különbséget mutatja, nem simítja el', function () {
    $huf = new Currency('HUF', 0);

    $analytics = VatAnalytics::build([new DocumentPosting(null, 100)], [], [], Money::of(150, $huf), Money::of(0, $huf), $huf);

    expect($analytics->vatDifference())->toBe(50)->and($analytics->agreesWithLedger())->toBeFalse();
});

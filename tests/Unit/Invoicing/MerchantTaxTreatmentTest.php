<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantFiscalKind;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantTaxTreatment;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;

/*
 * Connect V7b (ADR 0012 8.): the net / VAT split of a merchant's gross payment.
 * Pénzt számoló kód: property-based teszt kötelező (CLAUDE.md 8.).
 *
 * A bruttó az igazság (a vendég ennyit fizetett); a nettó és az áfa abból
 * számolódik, EGY kerekítéssel, így a két rész összege bitre a bruttó.
 */
function mt_huf(int $minor): Money
{
    return Money::of($minor, new Currency('HUF', 0));
}

it('tetszőleges bruttón és kulcson a nettó + áfa bitre a bruttó, az áfa nem negatív', function () {
    mt_srand(20261212);

    foreach (range(1, 500) as $case) {
        $gross = mt_huf(mt_rand(1, 50_000_000));
        $bps = [0, 500, 1800, 2700, 1350][mt_rand(0, 4)];

        $amounts = MerchantTaxTreatment::rated($bps % 100 === 0 ? $bps : 2700, 'rate-id')->amountsFor($gross);

        expect($amounts->net->plus($amounts->vat)->equals($gross))->toBeTrue()
            ->and($amounts->vat->amountMinor)->toBeGreaterThanOrEqual(0)
            ->and($amounts->vat->amountMinor)->toBeLessThanOrEqual($gross->amountMinor)
            ->and($amounts->gross->equals($gross))->toBeTrue();
    }
});

it('az alanyi adómentes bizonylaton nincs áfa: a nettó a bruttó, a kulcs a konfigurált szó', function () {
    config()->set('ventpay.invoicing.merchant.subject_exempt_vat_code', 'AAM');

    $amounts = MerchantTaxTreatment::subjectExempt()->amountsFor(mt_huf(12_345));

    expect($amounts->net->amountMinor)->toBe(12_345)
        ->and($amounts->vat->amountMinor)->toBe(0)
        ->and($amounts->rate)->toBe('AAM');
});

it('a 27%-os kulcs a rögzített példán: 12 700 bruttó = 10 000 nettó + 2 700 áfa', function () {
    $amounts = MerchantTaxTreatment::rated(2700, 'r')->amountsFor(mt_huf(12_700));

    expect([$amounts->net->amountMinor, $amounts->vat->amountMinor, $amounts->rate])->toBe([10_000, 2_700, '27']);
});

it('a törtszázalékos kulcsot nem állítja ki (a szolgáltató egész százalékot vár) — nem kerekít csendben', function () {
    MerchantTaxTreatment::rated(1350, 'r')->amountsFor(mt_huf(1_000));
})->throws(InvalidArgumentException::class);

it('a végszámla összege: az előleg + a mostani fizetés bruttója egyszer osztva — az előleg áfájának levonása után a maradék áfa nem negatív', function () {
    mt_srand(77);

    foreach (range(1, 300) as $case) {
        $advance = mt_huf(mt_rand(100, 5_000_000));
        $balance = mt_huf(mt_rand(100, 5_000_000));
        $treatment = MerchantTaxTreatment::rated(2700, 'r');

        $total = $treatment->amountsFor($advance->plus($balance));
        $advanceSplit = $treatment->amountsFor($advance);

        // What the provider deducts is the advance's OWN split; the rest must stay payable.
        expect($total->net->minus($advanceSplit->net)->amountMinor)->toBeGreaterThanOrEqual(0)
            ->and($total->vat->minus($advanceSplit->vat)->amountMinor)->toBeGreaterThanOrEqual(0)
            ->and($total->gross->minus($advanceSplit->gross)->equals($balance))->toBeTrue();
    }
});

it('a visszatérítés fajtája: teljes → sztornó, részleges → helyesbítő, korábbi helyesbítő után soha nem sztornó', function () {
    $invoiced = mt_huf(10_000);

    expect(MerchantFiscalKind::forRefund($invoiced, mt_huf(10_000), false))->toBe(MerchantFiscalKind::Storno)
        ->and(MerchantFiscalKind::forRefund($invoiced, mt_huf(4_000), false))->toBe(MerchantFiscalKind::Correction)
        // The rest of an invoice already corrected is a correction too: a storno would cancel the whole
        // document again and the first correction's amount would come off twice.
        ->and(MerchantFiscalKind::forRefund($invoiced, mt_huf(10_000), true))->toBe(MerchantFiscalKind::Correction);
});

it('a túl nagy és a nulla visszatérítés nem bizonylat', function (int $refunded) {
    MerchantFiscalKind::forRefund(mt_huf(10_000), mt_huf($refunded), false);
})->with([[10_001], [0]])->throws(InvalidArgumentException::class);

it('az előleg-, a vég- és az egyszerű számla fajtája a fizetés céljából jön', function () {
    expect(MerchantFiscalKind::forPurpose('deposit', hasOpenAdvance: false))->toBe(MerchantFiscalKind::AdvanceInvoice)
        ->and(MerchantFiscalKind::forPurpose('full', hasOpenAdvance: false))->toBe(MerchantFiscalKind::Invoice)
        ->and(MerchantFiscalKind::forPurpose('pass', hasOpenAdvance: true))->toBe(MerchantFiscalKind::Invoice)
        ->and(MerchantFiscalKind::forPurpose('balance', hasOpenAdvance: true))->toBe(MerchantFiscalKind::FinalInvoice)
        // A balance with no advance behind it has nothing to deduct: one ordinary invoice.
        ->and(MerchantFiscalKind::forPurpose('balance', hasOpenAdvance: false))->toBe(MerchantFiscalKind::Invoice);
});

it('v1.36.0: az 5% és a 18% kulcson EGY kerekítés — az áfa a bruttóból egyszer számolt rész, a nettó a maradék, a kulcs szava egész szám', function () {
    mt_srand(20261224);

    foreach (range(1, 1_000) as $case) {
        $bps = [500, 1_800][$case % 2];
        // HUF (exponent 0) and EUR (exponent 2): the split is the currency's minor unit either way.
        $currency = $case % 3 === 0 ? new Currency('EUR', 2) : new Currency('HUF', 0);
        $gross = Money::of(mt_rand(1, 90_000_000), $currency);

        $amounts = MerchantTaxTreatment::rated($bps, 'rate-row-id')->amountsFor($gross);

        // The one rounding: the VAT is the gross's tax part, taken once; the net is what is left.
        $vat = $gross->taxOf(Percentage::ofBasisPoints($bps));

        expect($amounts->vat->equals($vat))->toBeTrue()
            ->and($amounts->net->equals($gross->minus($vat)))->toBeTrue()
            ->and($amounts->net->plus($amounts->vat)->equals($gross))->toBeTrue()
            ->and(is_int($amounts->vat->amountMinor) && is_int($amounts->net->amountMinor))->toBeTrue()
            ->and($amounts->rate)->toBe((string) intdiv($bps, 100));

        // Never further than half a minor unit from the exact share (bps / (10000 + bps) of the gross),
        // checked in integers: |vat * (10000 + bps) - gross * bps| <= (10000 + bps) / 2.
        $exactTimesDenominator = $gross->amountMinor * $bps;
        $denominator = 10_000 + $bps;
        expect(abs($amounts->vat->amountMinor * $denominator - $exactTimesDenominator) * 2)->toBeLessThanOrEqual($denominator);
    }
});

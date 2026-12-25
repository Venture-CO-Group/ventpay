<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantFiscalKind;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantTaxTreatment;
use App\Modules\Invoicing\Domain\MerchantFiscal\SettledFinalInvoice;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;

/*
 * v1.38.1 (tulajdonosi döntés, 2026-12-25, HUMAN-QUEUE #155 (6)): egy lezáró
 * („időpont után") végszámla UTÁN a hátralék-fizetés és a visszatérítés a
 * végszámla helyesbítője. Pénzt számoló kód: property-based teszt kötelező.
 *
 * A végszámla érvényes összege = a kimondott bruttó + a növelő helyesbítők −
 * a csökkentők; egy visszatérítés teljes → sztornó, részleges → helyesbítő,
 * korábbi helyesbítő után soha nem sztornó (a V7b szabálya, `forRefund`).
 */
function sf_money(int $minor, string $currency = 'HUF'): Money
{
    return Money::of($minor, new Currency($currency, $currency === 'HUF' ? 0 : 2));
}

it('helyesbítő nélkül az érvényes összeg a kimondott bruttó; a teljes visszatérítés sztornó, a részleges helyesbítő', function () {
    $final = new SettledFinalInvoice(sf_money(12_700), sf_money(0), sf_money(0));

    expect($final->total()->equals(sf_money(12_700)))->toBeTrue()
        ->and($final->corrected())->toBeFalse()
        ->and($final->kindForRefund(sf_money(12_700)))->toBe(MerchantFiscalKind::Storno)
        ->and($final->kindForRefund(sf_money(12_699)))->toBe(MerchantFiscalKind::Correction);
});

it('egy hátralék-helyesbítő után a teljes összeg visszatérítése is helyesbítő — soha nem sztornó', function () {
    $final = new SettledFinalInvoice(sf_money(3_000), sf_money(2_000), sf_money(0));

    expect($final->total()->equals(sf_money(5_000)))->toBeTrue()
        ->and($final->corrected())->toBeTrue()
        ->and($final->kindForRefund(sf_money(5_000)))->toBe(MerchantFiscalKind::Correction)
        ->and($final->kindForRefund(sf_money(3_000)))->toBe(MerchantFiscalKind::Correction);
});

it('az érvényes összegen túli visszatérítés, a pénznem-eltérés és a negatív érvényes összeg hiba — nem kerekít, nem talál ki', function (Closure $build) {
    $build();
})->with([
    'túl sok' => [fn () => (new SettledFinalInvoice(sf_money(3_000), sf_money(0), sf_money(1_000)))->kindForRefund(sf_money(2_001))],
    'más pénznem' => [fn () => new SettledFinalInvoice(sf_money(3_000), sf_money(0, 'EUR'), sf_money(0))],
    'negatív' => [fn () => new SettledFinalInvoice(sf_money(3_000), sf_money(0), sf_money(3_001))],
    'negatív növelés' => [fn () => new SettledFinalInvoice(sf_money(3_000), sf_money(-1), sf_money(0))],
])->throws(InvalidArgumentException::class);

it('tulajdonság: tetszőleges hátralék- és visszatérítés-sorozatra az érvényes összeg bitre foglaló + hátralékok − visszatérítések; sztornó csak az első, teljes visszatérítésnél', function () {
    mt_srand(20261225);

    foreach (range(1, 400) as $case) {
        $currency = $case % 3 === 0 ? 'EUR' : 'HUF';
        $deposit = mt_rand(1, 5_000_000);
        $final = new SettledFinalInvoice(sf_money($deposit, $currency), sf_money(0, $currency), sf_money(0, $currency));
        $paid = $deposit;
        $refunded = 0;
        $increased = 0;
        $decreased = 0;

        foreach (range(1, mt_rand(1, 6)) as $step) {
            $left = $paid - $refunded;

            if ($left > 0 && mt_rand(0, 1) === 1) {
                $amount = mt_rand(0, 3) === 0 ? $left : mt_rand(1, $left);
                $kind = $final->kindForRefund(sf_money($amount, $currency));

                // The V7b rule: a storno only for the whole of an uncorrected document.
                expect($kind === MerchantFiscalKind::Storno)->toBe($increased === 0 && $decreased === 0 && $amount === $deposit);

                if ($kind === MerchantFiscalKind::Storno) {
                    break;
                }

                $decreased += $amount;
                $refunded += $amount;
            } else {
                $amount = mt_rand(1, 2_000_000);
                $increased += $amount;
                $paid += $amount;
            }

            $final = new SettledFinalInvoice(sf_money($deposit, $currency), sf_money($increased, $currency), sf_money($decreased, $currency));

            // Each correction is split ONCE (net + VAT = its gross, to the minor unit).
            $split = MerchantTaxTreatment::rated(2700, 'r')->amountsFor(sf_money($amount, $currency));
            expect($split->net->plus($split->vat)->equals(sf_money($amount, $currency)))->toBeTrue()
                ->and($final->total()->equals(sf_money($paid - $refunded, $currency)))->toBeTrue()
                ->and($final->total()->isNegative())->toBeFalse();
        }
    }
});

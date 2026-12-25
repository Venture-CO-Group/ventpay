<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Documents\LineTax;
use App\Modules\Tax\Domain\InclusiveTax;

/**
 * M7.4 (ADR 0008 2.): the tax inside a gross amount — ONE rounding, on integers,
 * and net = gross - tax by subtraction, never a second rounding.
 */
it('kivonja az adót a bruttóból: kerekít(bruttó × kulcs / (1 + kulcs)), egész aritmetikával', function (int $gross, int $bps, int $tax) {
    expect(InclusiveTax::within($gross, $bps))->toBe($tax);
})->with([
    'HUF 10 000 at 27%' => [10_000, 2_700, 2_126],
    'HUF 12 700 at 27% is exact' => [12_700, 2_700, 2_700],
    'EUR 119.00 at 19% is exact' => [11_900, 1_900, 1_900],
    'EUR 100.00 at 19%' => [10_000, 1_900, 1_597],
    'zero rate' => [10_000, 0, 0],
    'zero gross' => [0, 2_700, 0],
    'a credit is the mirror of a charge' => [-10_000, 2_700, -2_126],
    'half rounds away from zero' => [105, 500, 5],
]);

it('property: a nettó + adó bitre a bruttó, HUF (kitevő 0) és EUR (kitevő 2) összegtartományban is', function () {
    mt_srand(20261225);

    foreach ([[1, 5_000_000], [1, 900_000]] as [$low, $high]) {
        for ($i = 0; $i < 400; $i++) {
            $gross = mt_rand($low, $high);
            $bps = [0, 500, 1_800, 1_900, 2_000, 2_100, 2_500, 2_700][mt_rand(0, 7)];
            $tax = InclusiveTax::within($gross, $bps);
            $net = $gross - $tax;

            // Independent of the implementation: the exact rational, rounded half up.
            $exactTimes2 = 2 * $gross * $bps;
            $divisor = 10_000 + $bps;
            $expected = intdiv($exactTimes2 + $divisor, 2 * $divisor);

            expect($tax)->toBe($expected)
                ->and($net + $tax)->toBe($gross)
                ->and($tax)->toBeGreaterThanOrEqual(0)
                ->and($tax)->toBeLessThanOrEqual($gross);
        }
    }
});

it('property: a soronkénti adó a nagyobb maradék módszerrel osztja szét az EGY kerekített adót — az összeg bitre egyezik', function () {
    mt_srand(20261226);

    for ($i = 0; $i < 300; $i++) {
        $lines = array_map(fn (): int => mt_rand(1, 2_000_000), range(1, mt_rand(1, 6)));
        $bps = [1_900, 2_000, 2_700][mt_rand(0, 2)];
        $documentTax = InclusiveTax::within(array_sum($lines), $bps);
        $shares = LineTax::split($documentTax, $lines);

        expect(array_sum($shares))->toBe($documentTax)
            ->and(array_sum($lines) - array_sum($shares))->toBe(array_sum($lines) - $documentTax);

        foreach ($lines as $index => $gross) {
            // No share leaves a line with a negative net.
            expect($gross - $shares[$index])->toBeGreaterThanOrEqual(0);
        }
    }
});

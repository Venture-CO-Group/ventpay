<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Documents\LineTax;
use App\Modules\Platform\Domain\Money\Allocator;

/**
 * `.claude/rules/money.md`: pénzt számoló kódra property-based teszt kötelező.
 *
 * A bizonylat adója EGYSZER kerekedik, a nettóra (CLAUDE.md 5.: egy összeg
 * életében egy kerekítés). A sorok adója ennek a felosztása, nem egy második
 * kerekítés — és az arányosítás negatív jóváírási sort is hoz, amit a
 * `Allocator` nem fogad.
 *
 * Az állítások a definíciót mérik, nem egy második implementációt: minden sor
 * a pontos részének alsó egészrésze vagy annál egyel több, és az összeg bitre
 * az egész.
 */
it('a sorok adója bitre kiadja a bizonylat adóját, és mindegyik a pontos részének padlója vagy +1', function () {
    mt_srand(20260927);

    foreach (range(1, 500) as $case) {
        $count = mt_rand(1, 6);
        $amounts = [];

        foreach (range(1, $count) as $i) {
            $amount = mt_rand(1, 5_000_000) * (mt_rand(0, 3) === 0 ? -1 : 1);
            $amounts[] = $amount;
        }

        $subtotal = array_sum($amounts);

        if ($subtotal === 0) {
            continue;
        }

        $tax = mt_rand(-2_000_000, 2_000_000);
        $split = LineTax::split($tax, $amounts);

        expect(array_sum($split))->toBe($tax, "case {$case}");

        foreach ($amounts as $i => $amount) {
            // pontos rész = tax·amount/subtotal; padló, előjelhelyesen
            $numerator = bcmul((string) $tax, (string) $amount);
            $denominator = (string) $subtotal;

            if (bccomp($denominator, '0') < 0) {
                $numerator = bcmul($numerator, '-1');
                $denominator = bcmul($denominator, '-1');
            }

            $floor = bcdiv($numerator, $denominator, 0);

            if (bccomp(bcmod($numerator, $denominator), '0') < 0) {
                $floor = bcsub($floor, '1');
            }

            expect(in_array((string) $split[$i], [$floor, bcadd($floor, '1')], true))
                ->toBeTrue("case {$case}, line {$i}: {$split[$i]} vs floor {$floor}");
        }
    }
});

it('csupa pozitív soron ugyanazt adja, mint a largest remainder allokátor', function () {
    mt_srand(20260928);

    foreach (range(1, 200) as $case) {
        $amounts = array_map(fn (): int => mt_rand(1, 1_000_000), range(1, mt_rand(1, 5)));
        $tax = mt_rand(0, 500_000);

        expect(LineTax::split($tax, $amounts))
            ->toBe(Allocator::largestRemainder($tax, $amounts), "case {$case}");
    }
});

it('egy sor az egész adót kapja', function () {
    expect(LineTax::split(8_370, [31_000]))->toBe([8_370]);
});

it('nulla nettójú bizonylaton nulla adót oszt szét, mást nem', function () {
    expect(LineTax::split(0, [10_000, -10_000]))->toBe([0, 0]);
    expect(fn () => LineTax::split(1, [10_000, -10_000]))->toThrow(InvalidArgumentException::class);
});

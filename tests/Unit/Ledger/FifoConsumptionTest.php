<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\FifoConsumption;

/**
 * ADR 0011: a devizás pozíció csökkenése a legrégebbi lotokból fogy (FIFO), és
 * a lotok forintértékét viszi magával — egy kerekítéssel.
 */
it('egész lotot egészben, részt arányosan visz — a legrégebbitől', function () {
    $result = FifoConsumption::consume([
        ['id' => 'a', 'amount' => 5_000, 'huf' => 2_050_000],
        ['id' => 'b', 'amount' => 7_700, 'huf' => 3_234_000],
    ], 6_000);

    expect($result['takes'])->toBe([
        ['id' => 'a', 'amount' => 5_000, 'huf' => 2_050_000],
        ['id' => 'b', 'amount' => 1_000, 'huf' => 420_000],
    ])->and($result['carrying'])->toBe(2_470_000)
        ->and($result['unmatched'])->toBe(0);
});

it('a lotoknál nagyobb csökkenésnek nincs kitalált könyv szerinti értéke', function () {
    $result = FifoConsumption::consume([['id' => 'a', 'amount' => 100, 'huf' => 41_000]], 150);

    expect($result['carrying'])->toBe(41_000)->and($result['unmatched'])->toBe(50);
});

it('PROPERTY: a lot elvitt és maradó forintja bitre kiadja az egészet, és a teljes fogyás a teljes forintot viszi', function () {
    mt_srand(70201015);

    for ($i = 0; $i < 3_000; $i++) {
        $lots = [];
        $total = 0;
        $totalHuf = 0;

        for ($n = mt_rand(1, 5); $n > 0; $n--) {
            $amount = mt_rand(1, 1_000_000);
            $huf = mt_rand(0, 500_000_000);
            $lots[] = ['id' => (string) $n, 'amount' => $amount, 'huf' => $huf];
            $total += $amount;
            $totalHuf += $huf;
        }

        $take = mt_rand(0, $total + 1_000);
        $result = FifoConsumption::consume($lots, $take);

        $taken = array_sum(array_column($result['takes'], 'amount'));
        expect($taken + $result['unmatched'])->toBe($take)
            ->and($result['carrying'])->toBe(array_sum(array_column($result['takes'], 'huf')));

        if ($take >= $total) {
            expect($result['carrying'])->toBe($totalHuf);
        }

        foreach ($result['takes'] as $t) {
            $lot = $lots[array_search($t['id'], array_column($lots, 'id'), true)];
            expect($t['huf'])->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual($lot['huf']);
        }
    }
});

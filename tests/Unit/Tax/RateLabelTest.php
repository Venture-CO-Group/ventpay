<?php

declare(strict_types=1);

use App\Modules\Tax\Domain\RecordedDetermination;
use App\Modules\Tax\Domain\TaxTreatment;

/**
 * Az adókulcs, ahogy egy ember olvassa: `2700` bázispont → „27%".
 *
 * A BACKEND FORMÁZ, nem a frontend, és EGÉSZ számokkal: a frontend nem
 * számol (CLAUDE.md §11), és egy `2700 / 100` lebegőpontos osztás egy
 * `5.5`-ös kulcsnál `5.499999…`-et írhatna egy bizonylat mellé.
 */
function determination(int $bps): RecordedDetermination
{
    return new RecordedDetermination(TaxTreatment::Domestic, $bps, '');
}

it('a szokásos kulcsokat úgy írja, ahogy a bizonylat', function (int $bps, string $label) {
    expect(determination($bps)->rateLabel())->toBe($label);
})->with([
    [2700, '27%'], [1800, '18%'], [500, '5%'], [550, '5.5%'],
    [525, '5.25%'], [0, '0%'], [5, '0.05%'], [10000, '100%'],
]);

it('PROPERTY: minden bázispontot pontosan visszaad — nincs vesztő kerekítés', function () {
    // Nem mintavétel: mind a tízezeregy érték. A címke visszaolvasva
    // ugyanazt a bázispontot adja, tehát a formázás egyetlen kulcsot sem
    // mos össze egy szomszédjával.
    for ($bps = 0; $bps <= 10_000; $bps++) {
        $label = determination($bps)->rateLabel();

        expect($label)->toMatch('/^(0|[1-9][0-9]*)(\.[0-9]*[1-9])?%$/');

        [$whole, $fraction] = array_pad(explode('.', rtrim($label, '%')), 2, '');

        expect((int) $whole * 100 + (int) str_pad($fraction, 2, '0'))->toBe($bps);
    }
});

it('negatív kulcsot nem fogad el — sérült adat, hangosan', function () {
    // A `rate_bps` Postgresen sima integer, és a `rateLabel()` -550-re
    // `-5.-5%`-ot írna. A review mérte meg.
    expect(fn () => determination(-550))->toThrow(InvalidArgumentException::class);
});

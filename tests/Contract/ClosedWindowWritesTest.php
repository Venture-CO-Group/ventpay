<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * A lezárult ablak együtt mozdul a periódus kezdetével.
 *
 * A `previous_period_start` az az oszlop, amihez egy VEVŐNEK MUTATOTT összeg
 * méri magát. Ha valaki a jövőben a `current_period_start`-ot mozdítja anélkül,
 * hogy megmondaná, mi zárult le, a tárolt ablak elavul — és az elavult tárolt
 * érték rosszabb a levezetettnél, mert hihetőbb: semmi nem jelzi, hogy nem
 * abból a periódusból való.
 *
 * A szabály ma három helyen él, mindhárom helyes. Ez a teszt tartja hármon.
 */
it('minden periódus-kezdetet író update megmondja, mi zárult le', function () {
    $offenders = [];
    $finder = (new Finder)->files()->in(base_path('app'))->name('*.php');

    foreach ($finder as $file) {
        $source = $file->getContents();

        // Az `update([...])` tömbök, nem a where-feltételek: a kettőt a
        // hozzárendelés nyila választja el.
        preg_match_all(
            "/'current_period_start'\s*=>/",
            $source,
            $assignments,
            PREG_OFFSET_CAPTURE
        );

        foreach ($assignments[0] as [$match, $offset]) {
            // Ugyanannak a tömbnek a környéke: a kezdet és a lezárult ablak
            // egy íráson belül van, vagy sehol.
            $window = substr($source, max(0, $offset - 600), 1_200);

            if (! str_contains($window, "'previous_period_start' =>")) {
                $line = substr_count(substr($source, 0, $offset), "\n") + 1;
                $offenders[] = $file->getRelativePathname().':'.$line;
            }
        }
    }

    expect($offenders)->toBe([]);
});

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
 * A szabály ma öt íráson él, mind helyes. Ez a teszt tartja őket rajta.
 *
 * A tömbhatárig olvas, nem egy karakterablakban: a valószínű jövőbeli hiba az,
 * hogy valaki a meglévő író MELLÉ másol egy újat, és egy közelség-alapú
 * ellenőrzés pont ott ad zöldet, ahol a legkevésbé szabad.
 */
function period_start_writes(string $directory): array
{
    $offenders = [];
    $finder = (new Finder)->files()->in($directory)->name('*.php');

    foreach ($finder as $file) {
        // Named, not a directory: this controller's `current_period_start`
        // is a RESPONSE field (`GET /v1/subscriptions/{id}`, Vemoa M3.4) read
        // back from the subscription — it writes no table. Any other file,
        // HTTP layer included, stays under the rule.
        if (str_ends_with($file->getPathname(), 'Modules/Billing/Http/Controllers/SubscriptionController.php')) {
            continue;
        }

        $source = $file->getContents();
        $offset = 0;

        while (($found = strpos($source, "'current_period_start'", $offset)) !== false) {
            $offset = $found + 1;

            $arrow = substr($source, $found + strlen("'current_period_start'"));

            if (! str_starts_with(ltrim($arrow), '=>')) {
                // A where-feltételben szereplő oszlopnév nem írás.
                continue;
            }

            // Vissza a tömb nyitásáig, előre a zárásáig — így a szomszédos
            // írás kulcsai nem számítanak bele.
            $open = strrpos(substr($source, 0, $found), '[');
            $close = strpos($source, ']', $found);

            if ($open === false || $close === false) {
                continue;
            }

            $array = substr($source, $open, $close - $open);

            if (! str_contains($array, "'previous_period_start'")) {
                $line = substr_count(substr($source, 0, $found), "\n") + 1;
                $offenders[] = $file->getRelativePathname().':'.$line;
            }
        }
    }

    return $offenders;
}

it('minden periódus-kezdetet író tömb megmondja, mi zárult le', function (string $directory) {
    expect(period_start_writes(base_path($directory)))->toBe([]);
})->with([
    ['app'],
    // A migrációk is: egy backfill vagy adatjavítás pont az az írás, ami
    // csendben hazudik egy tárolt ablakot.
    ['database'],
]);

it('az őr a szomszédos írást is megfogja, nem csak a magányosat', function () {
    // A teszt saját harapásának mérése: két egymás melletti update, az egyik
    // helyes, a másik nem. Karakterablakkal ez zöld volna.
    $scratch = sys_get_temp_dir().'/ventpay-closed-window-'.bin2hex(random_bytes(4));
    mkdir($scratch);

    file_put_contents($scratch.'/Probe.php', <<<'PHP'
        <?php
        final class Probe
        {
            public function good(): void
            {
                $this->table('subscriptions')->update([
                    'previous_period_start' => $row->current_period_start,
                    'current_period_start' => $next->start,
                ]);
            }

            public function bad(): void
            {
                $this->table('subscriptions')->update([
                    'current_period_start' => $whatever,
                    'current_period_end' => $other,
                ]);
            }
        }
        PHP);

    $offenders = period_start_writes($scratch);

    unlink($scratch.'/Probe.php');
    rmdir($scratch);

    expect($offenders)->toHaveCount(1)
        ->and($offenders[0])->toContain('Probe.php');
});

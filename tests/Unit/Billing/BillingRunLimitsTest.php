<?php

declare(strict_types=1);

use App\Modules\Billing\Infrastructure\DatabaseBillingRun;

/**
 * A nightly mérés egy valódi hibát talált — de csak a nightly futásban.
 * Ez az az állítás, ami PR-on is harap.
 */
it('a köteg mérete a Postgres paraméterkorlátja alatt marad', function () {
    // A `billing_run_items` beszúrása hét oszlopot köt soronként. A Postgres
    // egy statementben legfeljebb 65 535 paramétert vesz: egyetlen, tízezer
    // soros beszúrás hetvenezret kötött volna, és a futás ~9 000 előfizetés
    // fölött el sem indult volna. A mérés ezt megtalálta, de éjszaka — ennek
    // a kapunak a pull requesten a helye.
    $reflection = new ReflectionClass(DatabaseBillingRun::class);
    $chunk = $reflection->getConstant('INSERT_CHUNK');

    expect($chunk)->toBeInt()->toBeGreaterThan(0);

    // A legbővebb beszúrás oszlopszáma, nagyvonalúan felfelé kerekítve: ha
    // valaki oszlopot ad hozzá, ez a szám előbb koppan, mint az éles futás.
    $columnsPerRow = 12;

    expect($chunk * $columnsPerRow)->toBeLessThan(65_535);
});

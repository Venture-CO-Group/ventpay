<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * A szolgáltató válasza soha nem kerül naplóba, nyomkövetésbe vagy exportba.
 *
 * A 2. és a 12. tiltás abszolút, és a válasz-törzs hordozza, amit tiltanak: a
 * kibontott terhelés `payment_method_details.card.exp_month`-ot, a
 * `billing_details` vevőnevet, e-mail-címet és számlázási címet. A webhookokra
 * ott a `PayloadRedaction`; a KIMENŐ hívások válaszára nincs, mert azokat soha
 * nem tároljuk.
 *
 * Ma nincs szivárgási pont. Ez az őr azt a következő embert állítja meg, aki
 * hibakeresés közben odaír egy `Log::debug($body)`-t — ami az `expand` óta a
 * SIKERES úton is kártyalejáratot naplózna, nem csak a hibaágon.
 */
it('a gateway-adapter nem naplózza a válasz törzsét', function () {
    $offenders = [];

    $forbidden = [
        // A nyers törzs bármelyik naplózó függvény bármelyik argumentumában.
        '/(Log::|logger\(\)->)\w+\([^)]*\$body/',
        '/(Log::|logger\(\)->)\w+\([^)]*\$response/',
        // Vagy sorosítva bárhová.
        '/json_encode\(\s*\$body/',
        '/json_encode\(\s*\$response/',
        // Vagy kivétel-üzenetbe ragasztva, ami logba és nyomkövetésbe is megy.
        '/Exception\([^)]*\$body/',
    ];

    foreach ((new Finder)->files()->in(base_path('app/Modules/Payments'))->name('*.php') as $file) {
        $contents = $file->getContents();

        foreach ($forbidden as $pattern) {
            if (preg_match($pattern, $contents) === 1) {
                $offenders[] = $file->getRelativePathname().' → '.$pattern;
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('van mit őriznie ennek a tesztnek', function () {
    // Elgépelt mintával az előbbi vákuumban igaz. Ez az alak, amit fognia kell.
    $patterns = [
        '/(Log::|logger\(\)->)\w+\([^)]*\$body/',
        '/json_encode\(\s*\$body/',
    ];

    $planted = [
        'Log::debug("stripe", ["body" => $body]);',
        '$payload = json_encode($body);',
    ];

    foreach ($planted as $index => $line) {
        expect(preg_match($patterns[$index], $line))->toBe(1, "átcsúszott: {$line}");
    }

    // És amit nem szabad összetévesztenie vele: a saját, szűrt mezőink.
    expect(preg_match($patterns[0], 'Log::warning("x", ["gateway_reference" => $reference]);'))->toBe(0);
});

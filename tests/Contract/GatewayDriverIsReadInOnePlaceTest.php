<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * Melyik gateway válaszol — ezt a kérdést EGY osztály dönti el
 * (`DatabaseGatewayProviders`, tulajdonosi döntés 2026-11-01): a bérlő aktív
 * fiókja, vagy a telepítés drivere. Amíg mindenki maga olvasta a
 * `ventpay.payments.driver`-t, hat hely hat külön válasz lehetett volna — és
 * egy bérlő, aki gatewayt váltott, félig a régin maradt volna.
 *
 * A `VentpayHumanQueueCommand` a kapcsolók listáját írja ki (a kulcs neve egy
 * táblázat cellája, nem döntés); a konfigurációs fájl a kulcs forrása.
 */
it('a driver beállítást csak a feloldó olvassa', function () {
    $allowed = [
        'Modules/Payments/Infrastructure/DatabaseGatewayProviders.php',
        'Console/Commands/VentpayHumanQueueCommand.php',
    ];
    $offenders = [];

    foreach ((new Finder)->files()->in(base_path('app'))->name('*.php') as $file) {
        $path = $file->getRelativePathname();

        if (in_array($path, $allowed, true)) {
            continue;
        }

        foreach (explode("\n", $file->getContents()) as $number => $line) {
            if (str_contains($line, 'ventpay.payments.driver') && ! str_starts_with(ltrim($line), '*') && ! str_starts_with(ltrim($line), '//')) {
                $offenders[] = $path.':'.($number + 1).' — '.trim($line);
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('a feloldó tényleg olvassa — az őr nem üres fájlt néz', function () {
    expect((string) file_get_contents(base_path('app/Modules/Payments/Infrastructure/DatabaseGatewayProviders.php')))
        ->toContain("'ventpay.payments.driver'");
});

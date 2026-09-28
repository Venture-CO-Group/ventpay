<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * Az ÁFA-visszafordítást csak a `ventpay:reverse-vat` hívhatja (PR #81 review).
 *
 * A megtérült követelés tilalma a PARANCSBAN ül, nem a Billing szerződésében:
 * a Billing nem kérdezheti a Payments-et (a Payments már a Billing-től függ,
 * a fordított irány körkörös lenne). Egy jövőbeli admin vagy `/v1` végpont,
 * ami a szerződést közvetlenül hívja, szó nélkül megkerülné — ez a teszt
 * állítja meg, mielőtt valaki észrevétlenül kinyitja.
 */
it('a reverseVat egyetlen hívója a ventpay:reverse-vat parancs', function () {
    $callers = [];

    foreach ((new Finder)->files()->in([base_path('app'), base_path('routes')])->name('*.php') as $file) {
        if (preg_match('/->reverseVat\(/', $file->getContents()) === 1) {
            $callers[] = str_replace(base_path().'/', '', $file->getRealPath());
        }
    }

    expect($callers)->toBe(['app/Console/Commands/VentpayReverseVatCommand.php']);
});

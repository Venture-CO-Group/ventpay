<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Money\AmountOutOfRange;
use App\Modules\Platform\Domain\Money\Rounding;

/**
 * A `Rounding` szerződése: minden művelet, ami kiléphet a 64 bites tartományból,
 * itt megy át — és `AmountOutOfRange`-dzsel hasal el, nem némán.
 *
 * Az `halfUpExact` azért van, mert egy árfolyam szorzója ezt a tartományt jóval
 * hamarabb hagyja el, mint maga az összeg: két hat tizedesjegyű jegyzés és egy
 * kétjegyű kitevő szorzata már 4·10^16, nyolc tizedesjeggyel 4·10^20. Egész
 * paraméterrel ez PHP-ban némán floattá válik — és `strict_types` mellett
 * `TypeError`-ként robban egy számlázási úton, ahol `AmountOutOfRange` a helyes
 * válasz, vagy ami rosszabb, pontatlan szorzóként átmegy.
 */
it('a nagy szorzót és osztót pontosan számolja, nem floaton át', function () {
    // 4·10^20 mindkét oldalon: egész paraméterként egyik sem fér el.
    expect(Rounding::halfUpExact('7900', '402370000000000000000', '1000000000000000000'))
        ->toBe(3_178_723);
});

it('a fél felfelé kerekít, a nullától elfelé — nagy tényezőkkel is', function () {
    expect(Rounding::halfUpExact('1', '100000000000000000005', '100000000000000000000'))->toBe(1)
        ->and(Rounding::halfUpExact('1', '150000000000000000000', '100000000000000000000'))->toBe(2)
        ->and(Rounding::halfUpExact('-1', '150000000000000000000', '100000000000000000000'))->toBe(-2);
});

it('a tartományon kívüli eredményre AmountOutOfRange, nem csendes csonkítás', function () {
    expect(fn () => Rounding::halfUpExact((string) PHP_INT_MAX, '1000', '1'))
        ->toThrow(AmountOutOfRange::class);
});

it('nullával nem oszt', function () {
    expect(fn () => Rounding::halfUpExact('1', '1', '0'))->toThrow(InvalidArgumentException::class);
});

it('nem egész paramétert nem fogad el — egy tizedespont itt már elveszett pontosság', function () {
    expect(fn () => Rounding::halfUpExact('1', '1.5', '1'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Rounding::halfUpExact('1', '1', '2.0'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Rounding::halfUpExact('1e3', '1', '1'))->toThrow(InvalidArgumentException::class);
});

it('az egész paraméteres halfUp ugyanaz a művelet', function () {
    // Egy implementáció, két bejárat: ha ez a kettő elválna, az egyik ág
    // kerekítése észrevétlenül megváltozhatna.
    foreach ([[7_900, 40_237, 100], [-1, 3, 2], [0, 5, 3], [99, 1, 4]] as [$value, $multiplier, $divisor]) {
        expect(Rounding::halfUp($value, $multiplier, $divisor))
            ->toBe(Rounding::halfUpExact((string) $value, (string) $multiplier, (string) $divisor));
    }
});

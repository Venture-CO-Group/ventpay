<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Support\DecimalAmount;
use App\Modules\Platform\Domain\Money\Currency;

/**
 * A katalógus-varázslók összegbevitele: tizedes SZÖVEG, amit a backend
 * a deviza kitevőjével egész minor egységgé alakít. Float sehol.
 */
it('a tizedes szöveget a deviza kitevőjével minor egységgé alakítja', function (string $input, string $code, int $exponent, ?int $expected) {
    expect(DecimalAmount::toMinor($input, new Currency($code, $exponent)))->toBe($expected);
})->with([
    'EUR két tizedes' => ['119.00', 'EUR', 2, 11_900],
    'EUR vesszővel' => ['119,5', 'EUR', 2, 11_950],
    'EUR egész' => ['7', 'EUR', 2, 700],
    'EUR csak törtrész' => ['0.03', 'EUR', 2, 3],
    'HUF egész' => ['11900', 'HUF', 0, 11_900],
    'HUF tört nem fér' => ['119.5', 'HUF', 0, null],
    'EUR három tizedes nem fér' => ['1.005', 'EUR', 2, null],
    'negatív' => ['-1', 'EUR', 2, null],
    'szóköz és szöveg' => ['12 EUR', 'EUR', 2, null],
    'üres' => ['', 'EUR', 2, null],
    'tudományos jelölés' => ['1e3', 'EUR', 2, null],
    'a plafon felett' => ['10000000000000.01', 'EUR', 2, null],
    'pontosan a plafon' => ['10000000000000.00', 'EUR', 2, 1_000_000_000_000_000],
]);

<?php

declare(strict_types=1);

use App\Modules\Fx\Domain\AppliedRate;
use App\Modules\Invoicing\Domain\Invoicing\FiscalExchangeRate;

it('az árfolyam EGY egységre szól, szövegként, záró nullák nélkül', function (string $rate, int $unit, string $expected) {
    expect(FiscalExchangeRate::of(new AppliedRate('r', 'XXX', $rate, $unit, '2027-01-04'))->perUnit)->toBe($expected);
})->with([
    'euró' => ['397.530000', 1, '397.53'],
    'egész' => ['400', 1, '400'],
    'egész, nullákkal a végén' => ['400.000000', 1, '400'],
    'százra jegyzett' => ['256.41', 100, '2.5641'],
    'ezerre jegyzett, apró' => ['0.000001', 1000, '0.000000001'],
]);

it('ami nem pozitív tizedes szám, abból nem lesz árfolyam', function (string $rate, int $unit) {
    expect(fn () => FiscalExchangeRate::of(new AppliedRate('r', 'XXX', $rate, $unit, '2027-01-04')))->toThrow(InvalidArgumentException::class);
})->with([['0', 1], ['-1', 1], ['397,53', 1], ['4e2', 1], ["400\n", 1], ['', 1], ['400', 0]]);

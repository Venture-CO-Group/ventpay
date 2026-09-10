<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\UnknownCurrency;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->currencies = app(Currencies::class);
});

it('a kitevő táblából jön, nem feltételezésből', function (string $code, int $exponent) {
    expect($this->currencies->get($code)->exponent)->toBe($exponent);
})->with([
    'HUF' => ['HUF', 0],
    'JPY' => ['JPY', 0],
    'EUR' => ['EUR', 2],
    'USD' => ['USD', 2],
    'GBP' => ['GBP', 2],
    'CHF' => ['CHF', 2],
]);

it('a forint nulla tizedesjegyű a táblában is', function () {
    /** @var object{exponent: int} $row */
    $row = DB::selectOne('select exponent from currencies where code = ?', ['HUF']);

    expect($row->exponent)->toBe(0);
});

it('ismeretlen devizára kivételt dob, nem tippel', function () {
    expect(fn () => $this->currencies->get('XYZ'))->toThrow(UnknownCurrency::class);
});

it('a kódot nagybetűsen kezeli', function () {
    expect($this->currencies->get('eur')->code)->toBe('EUR');
});

it('ugyanarra a kódra ugyanazt a példányt adja', function () {
    // A kitevő nem változik egy kérés közben; a tábla egyszer olvasódik.
    expect($this->currencies->get('EUR'))->toBe($this->currencies->get('EUR'));
});

it('a tábla nem tartalmaz float oszlopot', function () {
    $types = DB::select(
        "select data_type from information_schema.columns
         where table_schema = 'public' and table_name = 'currencies'"
    );

    foreach ($types as $type) {
        expect((string) $type->data_type)->not->toContain('double')
            ->and((string) $type->data_type)->not->toContain('real')
            ->and((string) $type->data_type)->not->toContain('numeric');
    }
});

it('a deviza value object nem fogad el rossz alakú kódot', function (string $code) {
    expect(fn () => new Currency($code, 2))->toThrow(InvalidArgumentException::class);
})->with([
    'too short' => 'EU',
    'too long' => 'EURO',
    'lowercase' => 'eur',
    'digits' => 'E1R',
    'empty' => '',
]);

it('a deviza value object nem fogad el értelmetlen kitevőt', function (int $exponent) {
    expect(fn () => new Currency('EUR', $exponent))->toThrow(InvalidArgumentException::class);
})->with([-1, 5]);

it('a teljes devizalistát is megadja', function () {
    $codes = array_map(fn (Currency $c): string => $c->code, $this->currencies->all());

    expect($codes)->toContain('HUF', 'EUR', 'USD')
        ->and(count($codes))->toBeGreaterThanOrEqual(6);
});

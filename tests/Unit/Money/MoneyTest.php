<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Money\AmountOutOfRange;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\CurrencyMismatch;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Rounding;
use Illuminate\Contracts\Support\Arrayable;

function huf(int $minor): Money
{
    return Money::of($minor, new Currency('HUF', 0));
}

function eur(int $minor): Money
{
    return Money::of($minor, new Currency('EUR', 2));
}

it('minor unit egészből épül', function () {
    $money = eur(12_700);

    expect($money->amountMinor)->toBe(12_700)
        ->and($money->currency->code)->toBe('EUR')
        ->and($money->currency->exponent)->toBe(2);
});

it('float bemenetet nem fogad el', function () {
    // A típusrendszer a kapu: strict_types alatt a float TypeError.
    expect(fn () => Money::of(127.0, new Currency('EUR', 2)))->toThrow(TypeError::class);
});

it('string bemenetet nem fogad el', function (mixed $value) {
    expect(fn () => Money::of($value, new Currency('EUR', 2)))->toThrow(TypeError::class);
})->with([
    'decimal string' => '127.00',
    'integer string' => '12700',
    'formatted' => '127,00 EUR',
    'null' => null,
]);

it('a nulla minden devizában nulla', function () {
    expect(Money::zero(new Currency('HUF', 0))->isZero())->toBeTrue()
        ->and(huf(0)->equals(Money::zero(new Currency('HUF', 0))))->toBeTrue();
});

it('összead és kivon ugyanazon a devizán', function () {
    expect(eur(12_700)->plus(eur(300))->amountMinor)->toBe(13_000)
        ->and(eur(12_700)->minus(eur(700))->amountMinor)->toBe(12_000)
        ->and(eur(100)->minus(eur(300))->amountMinor)->toBe(-200);
});

it('eltérő devizát nem ad össze, hanem kivételt dob', function () {
    expect(fn () => eur(100)->plus(huf(100)))->toThrow(CurrencyMismatch::class)
        ->and(fn () => eur(100)->minus(huf(100)))->toThrow(CurrencyMismatch::class)
        ->and(fn () => eur(100)->compareTo(huf(100)))->toThrow(CurrencyMismatch::class);
});

it('ugyanaz a kód eltérő kitevővel is ütközés', function () {
    // Egy 2 kitevős HUF valahol elrontott konfigurációt jelent; nem hallgatjuk el.
    expect(fn () => huf(100)->plus(Money::of(100, new Currency('HUF', 2))))
        ->toThrow(CurrencyMismatch::class);
});

it('egész számmal szoroz, kerekítés nélkül', function () {
    expect(eur(1_234)->times(3)->amountMinor)->toBe(3_702)
        ->and(eur(1_234)->times(0)->amountMinor)->toBe(0)
        ->and(eur(1_234)->times(-2)->amountMinor)->toBe(-2_468);
});

it('előjelet fordít és abszolút értéket ad', function () {
    expect(eur(-500)->negate()->amountMinor)->toBe(500)
        ->and(eur(-500)->absolute()->amountMinor)->toBe(500)
        ->and(eur(500)->absolute()->amountMinor)->toBe(500);
});

it('összehasonlít', function () {
    expect(eur(100)->isLessThan(eur(200)))->toBeTrue()
        ->and(eur(200)->isGreaterThan(eur(100)))->toBeTrue()
        ->and(eur(100)->equals(eur(100)))->toBeTrue()
        ->and(eur(100)->equals(huf(100)))->toBeFalse()
        ->and(eur(-1)->isNegative())->toBeTrue()
        ->and(eur(0)->isNegative())->toBeFalse();
});

it('immutábilis: a művelet új példányt ad', function () {
    $original = eur(1_000);
    $sum = $original->plus(eur(1));

    expect($original->amountMinor)->toBe(1_000)
        ->and($sum)->not->toBe($original);
});

it('JSON-ban minor unit és kód, soha nem tizedes string', function () {
    $json = json_encode(eur(12_700));

    expect($json)->toBe('{"amount_minor":12700,"currency":"EUR"}')
        ->and($json)->not->toContain('127.00')
        ->and(json_encode(huf(12_700)))->toBe('{"amount_minor":12700,"currency":"HUF"}');
});

it('a tömbös alak is minor unit', function () {
    expect(eur(12_700)->toArray())->toBe(['amount_minor' => 12_700, 'currency' => 'EUR']);
});

it('JSON-ból visszaolvasva ugyanaz', function (int $minor, string $code, int $exponent) {
    $money = Money::of($minor, new Currency($code, $exponent));

    /** @var array{amount_minor: int, currency: string} $decoded */
    $decoded = json_decode((string) json_encode($money), true);

    expect(Money::of($decoded['amount_minor'], new Currency($decoded['currency'], $exponent))->equals($money))
        ->toBeTrue();
})->with([
    'eur' => [12_700, 'EUR', 2],
    'huf' => [12_700, 'HUF', 0],
    'negative' => [-9_999_999, 'EUR', 2],
    'zero' => [0, 'HUF', 0],
]);

it('a kitevőt a deviza adja, nem feltételezés', function () {
    // Aki forintot fillérben tárol, kétszer téved.
    expect(huf(1_000)->formatted())->toBe('1000 HUF')
        ->and(eur(1_000)->formatted())->toBe('10.00 EUR')
        ->and(Money::of(1_000, new Currency('JPY', 0))->formatted())->toBe('1000 JPY');
});

it('nem tud devizát konvertálni — az az Fx modul dolga', function () {
    expect(method_exists(Money::class, 'convert'))->toBeFalse()
        ->and(method_exists(Money::class, 'toCurrency'))->toBeFalse()
        ->and(method_exists(Money::class, 'exchange'))->toBeFalse();
});

it('a pozitív előjelet is meg tudja mondani', function () {
    expect(eur(1)->isPositive())->toBeTrue()
        ->and(eur(0)->isPositive())->toBeFalse()
        ->and(eur(-1)->isPositive())->toBeFalse();
});

it('a túlcsordulás hangos hiba, nem csendes float', function () {
    // PHP az egész túlcsordulást floattá változtatja, szó nélkül — pénzen ez
    // pontosan az, amit ez a kernel nem engedhet meg.
    $huge = eur(PHP_INT_MAX);

    expect(fn () => $huge->plus(eur(1)))->toThrow(AmountOutOfRange::class)
        ->and(fn () => $huge->times(2))->toThrow(AmountOutOfRange::class)
        ->and(fn () => eur(PHP_INT_MIN)->minus(eur(1)))->toThrow(AmountOutOfRange::class);
});

it('a nulla osztó hangos hiba', function () {
    expect(fn () => Rounding::halfUp(100, 1, 0))->toThrow(InvalidArgumentException::class);
});

it('a legkisebb egész összeg abszolút értéke sem lesz float', function () {
    // abs(PHP_INT_MIN) floatot ad; a negate ellenőrzött aritmetikán megy, tehát
    // a tartományon kívüli eredmény hangos hiba.
    expect(fn () => eur(PHP_INT_MIN)->absolute())->toThrow(AmountOutOfRange::class)
        ->and(eur(PHP_INT_MAX)->absolute()->amountMinor)->toBe(PHP_INT_MAX);
});

it('a formázás a legkisebb egész összegen sem hasal el', function () {
    expect(huf(PHP_INT_MIN)->formatted())->toBe(PHP_INT_MIN.' HUF')
        ->and(eur(PHP_INT_MIN)->formatted())->toContain('EUR');
});

it('Arrayable, tehát a toArray-t hívó szerkezetek is minor unitot látnak', function () {
    // A Collection toArray-je a beágyazott Arrayable-t is átfordítja, tehát a
    // minor unitos alak megy tovább, nem egy objektum vagy egy tizedes string.
    expect(eur(12_700))->toBeInstanceOf(Arrayable::class)
        ->and(collect(['price' => eur(12_700)])->toArray())
        ->toBe(['price' => ['amount_minor' => 12_700, 'currency' => 'EUR']]);
});

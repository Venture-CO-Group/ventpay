<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;

/**
 * HUMAN-QUEUE #98 (owner decision, 2026-10-01): a localized display string
 * alongside the raw `{amount_minor, currency}` shape.
 *
 * NO FLOAT, ANYWHERE IN THIS CLASS. `NumberFormatter` is used only to read
 * locale METADATA — the currency symbol, the grouping and decimal separator
 * characters, and the pattern that says whether the symbol sits before or
 * after the number. It never sees the amount: the number itself is built from
 * `amount_minor` with string and `bcmath` arithmetic, the same way
 * `Money::formatted()` already does it. Feeding the amount to
 * `NumberFormatter::formatCurrency()` would need a float, and a float cannot
 * hold a large amount's last cent exactly (first prohibition) — so this class
 * never calls it.
 */
function display_huf(int $minor): Money
{
    return Money::of($minor, new Currency('HUF', 0));
}

function display_eur(int $minor): Money
{
    return Money::of($minor, new Currency('EUR', 2));
}

function display_usd(int $minor): Money
{
    return Money::of($minor, new Currency('USD', 2));
}

function display_gbp(int $minor): Money
{
    return Money::of($minor, new Currency('GBP', 2));
}

it('lokalizált alakot ad a hét támogatott nyelven, forintra, euróra és dollárra', function (string $locale, Money $money, string $expected) {
    expect(MoneyDisplay::format($money, $locale))->toBe($expected);
})->with([
    // The task's own example: hu groups with a NBSP and a trailing "Ft".
    'hu HUF' => ['hu', display_huf(3_218_400), "3\u{00A0}218\u{00A0}400\u{00A0}Ft"],
    'hu EUR' => ['hu', display_eur(3_200), "32,00\u{00A0}EUR"],
    'hu USD' => ['hu', display_usd(3_200), "32,00\u{00A0}USD"],

    // en: the narrow symbol prefixes with no space; HUF has no narrow symbol,
    // so the ISO code prefixes WITH one — real ICU currency-spacing behaviour
    // (CLDR), not a guess: see MoneyDisplay's own docblock for the table this
    // reproduces.
    'en HUF' => ['en', display_huf(12_700), "HUF\u{00A0}12,700"],
    'en EUR' => ['en', display_eur(3_200), '€32.00'],
    'en USD' => ['en', display_usd(3_200), '$32.00'],

    'de HUF' => ['de', display_huf(12_700), "12.700\u{00A0}HUF"],
    'de EUR' => ['de', display_eur(3_200), "32,00\u{00A0}€"],
    'de USD' => ['de', display_usd(3_200), "32,00\u{00A0}$"],

    // fr groups with a NARROW no-break space (U+202F), not a regular NBSP.
    'fr HUF' => ['fr', display_huf(12_700), "12\u{202F}700\u{00A0}HUF"],
    'fr EUR' => ['fr', display_eur(3_200), "32,00\u{00A0}€"],
    'fr USD' => ['fr', display_usd(3_200), "32,00\u{00A0}\$US"],

    'it HUF' => ['it', display_huf(12_700), "12.700\u{00A0}HUF"],
    'it EUR' => ['it', display_eur(3_200), "32,00\u{00A0}€"],
    'it USD' => ['it', display_usd(3_200), "32,00\u{00A0}USD"],

    'es HUF' => ['es', display_huf(12_700), "12.700\u{00A0}HUF"],
    'es EUR' => ['es', display_eur(3_200), "32,00\u{00A0}€"],
    'es USD' => ['es', display_usd(3_200), "32,00\u{00A0}US\$"],

    'ru HUF' => ['ru', display_huf(12_700), "12\u{00A0}700\u{00A0}HUF"],
    'ru EUR' => ['ru', display_eur(3_200), "32,00\u{00A0}€"],
    'ru USD' => ['ru', display_usd(3_200), "32,00\u{00A0}$"],

    // GBP (general review, PR #106 follow-up): a fourth currency, and the
    // one whose symbol is a LETTER-PAIR rather than a single glyph — `£GB`
    // in fr, where the currency-spacing rule (a letter boundary inserts a
    // gap even when the static pattern carries none) matters as much as it
    // does for HUF/USD's own letter-shaped symbols above.
    'en GBP' => ['en', display_gbp(123_400), '£1,234.00'],
    'fr GBP' => ['fr', display_gbp(123_400), "1\u{202F}234,00\u{00A0}£GB"],

    // A 4-digit amount, a >=7-digit amount, and a negative amount, PER
    // LOCALE (general review, PR #106 follow-up): the cases above are all
    // one or two units long, which never exercises more than a single
    // grouping separator. These do — EUR crosses one group boundary, HUF
    // crosses two, and USD combines a group boundary with the sign.
    'hu EUR 4-digit' => ['hu', display_eur(123_400), "1\u{00A0}234,00\u{00A0}EUR"],
    'hu HUF 7-digit' => ['hu', display_huf(12_345_678), "12\u{00A0}345\u{00A0}678\u{00A0}Ft"],
    'hu USD negative' => ['hu', display_usd(-123_456), "-1\u{00A0}234,56\u{00A0}USD"],

    'en EUR 4-digit' => ['en', display_eur(123_400), '€1,234.00'],
    'en HUF 7-digit' => ['en', display_huf(12_345_678), "HUF\u{00A0}12,345,678"],
    'en USD negative' => ['en', display_usd(-123_456), '-$1,234.56'],

    'de EUR 4-digit' => ['de', display_eur(123_400), "1.234,00\u{00A0}€"],
    'de HUF 7-digit' => ['de', display_huf(12_345_678), "12.345.678\u{00A0}HUF"],
    'de USD negative' => ['de', display_usd(-123_456), "-1.234,56\u{00A0}\$"],

    'fr EUR 4-digit' => ['fr', display_eur(123_400), "1\u{202F}234,00\u{00A0}€"],
    'fr HUF 7-digit' => ['fr', display_huf(12_345_678), "12\u{202F}345\u{202F}678\u{00A0}HUF"],
    'fr USD negative' => ['fr', display_usd(-123_456), "-1\u{202F}234,56\u{00A0}\$US"],

    'it EUR 4-digit' => ['it', display_eur(123_400), "1.234,00\u{00A0}€"],
    'it HUF 7-digit' => ['it', display_huf(12_345_678), "12.345.678\u{00A0}HUF"],
    'it USD negative' => ['it', display_usd(-123_456), "-1.234,56\u{00A0}USD"],

    'es EUR 4-digit' => ['es', display_eur(123_400), "1.234,00\u{00A0}€"],
    'es HUF 7-digit' => ['es', display_huf(12_345_678), "12.345.678\u{00A0}HUF"],
    'es USD negative' => ['es', display_usd(-123_456), "-1.234,56\u{00A0}US\$"],

    'ru EUR 4-digit' => ['ru', display_eur(123_400), "1\u{00A0}234,00\u{00A0}€"],
    'ru HUF 7-digit' => ['ru', display_huf(12_345_678), "12\u{00A0}345\u{00A0}678\u{00A0}HUF"],
    'ru USD negative' => ['ru', display_usd(-123_456), "-1\u{00A0}234,56\u{00A0}$"],
]);

it('negatív összeget mínusszal a legelejére tesz, a szimbólum elhelyezését nem mozgatja', function () {
    expect(MoneyDisplay::format(display_huf(-3_218_400), 'hu'))->toBe("-3\u{00A0}218\u{00A0}400\u{00A0}Ft")
        ->and(MoneyDisplay::format(display_eur(-3_250), 'de'))->toBe("-32,50\u{00A0}€")
        ->and(MoneyDisplay::format(display_usd(-3_200), 'en'))->toBe('-$32.00');
});

it('a nullát is helyesen formázza, kitevő szerint', function () {
    expect(MoneyDisplay::format(display_huf(0), 'hu'))->toBe("0\u{00A0}Ft")
        ->and(MoneyDisplay::format(display_eur(0), 'en'))->toBe('€0.00');
});

it('a legkisebb és a legnagyobb egész összegen sem hasal el — bcmath, nem float, pontos egyezéssel', function () {
    // PHP_INT_MIN/MAX mint float elvesztené az utolsó jegyeit (a dupla
    // pontosság ~15-17 tizedesjegynél elfogy, ez a szám tizenkilenc); a
    // formázás ltrim-mel lebontja az előjelet és bcdiv/bcsub-bal dolgozik,
    // pontosan úgy, ahogy a nem lokalizált `Money::formatted()` is teszi.
    // Pontos egyezés (general review, PR #106 follow-up), nem csak
    // toContain/toStartWith — az utóbbi egy elcsúszott csoportosítást vagy
    // egy rossz tizedesjegyet is átengedett volna.
    expect(MoneyDisplay::format(display_eur(PHP_INT_MIN), 'en'))
        ->toBe('-€92,233,720,368,547,758.08')
        ->and(MoneyDisplay::format(display_huf(PHP_INT_MAX), 'hu'))
        ->toBe("9\u{00A0}223\u{00A0}372\u{00A0}036\u{00A0}854\u{00A0}775\u{00A0}807\u{00A0}Ft");
});

it('a kliens nem elemezheti vissza — de a formázó saját magát igen: a megjelenítés visszaolvasva ugyanazt a minor unitot adja', function (string $locale, Money $money) {
    $display = MoneyDisplay::format($money, $locale);

    expect(MoneyDisplay::parse($display, $money->currency, $locale))->toBe($money->amountMinor);
})->with([
    'hu HUF' => ['hu', display_huf(3_218_400)],
    'en EUR' => ['en', display_eur(3_200)],
    'de EUR' => ['de', display_eur(-3_250)],
    'fr USD' => ['fr', display_usd(3_200)],
    'ru HUF' => ['ru', display_huf(0)],
]);

/**
 * A seeded generator, reproducible from its output rather than from luck —
 * the same pattern `tests/Unit/Money/AllocationTest.php` uses for its own
 * property test.
 *
 * @return Generator<array{0: string, 1: Money}>
 */
function money_display_cases(int $count, int $seed = 20261001): Generator
{
    mt_srand($seed);

    $locales = ['hu', 'en', 'de', 'fr', 'it', 'es', 'ru'];
    $currencies = [new Currency('HUF', 0), new Currency('EUR', 2), new Currency('USD', 2)];

    for ($i = 0; $i < $count; $i++) {
        $locale = $locales[mt_rand(0, count($locales) - 1)];
        $currency = $currencies[mt_rand(0, count($currencies) - 1)];
        $minor = mt_rand(-999_999_999, 999_999_999);

        yield [$locale, Money::of($minor, $currency)];
    }
}

it('property: a display mindig visszaolvasva ugyanazt a minor unitot adja, a nyelvtől és a devizától függetlenül', function () {
    foreach (money_display_cases(300) as [$locale, $money]) {
        $display = MoneyDisplay::format($money, $locale);

        expect(MoneyDisplay::parse($display, $money->currency, $locale))
            ->toBe($money->amountMinor, "locale={$locale} currency={$money->currency->code} amount={$money->amountMinor} display={$display}");
    }
});

it('a Money a saját nyelvén is meg tudja magát mondani, és a tömbös alak is viheti additívan', function () {
    $money = display_huf(3_218_400);

    expect($money->displayIn('hu'))->toBe("3\u{00A0}218\u{00A0}400\u{00A0}Ft")
        ->and($money->toArrayLocalized('hu'))->toBe([
            'amount_minor' => 3_218_400,
            'currency' => 'HUF',
            'display' => "3\u{00A0}218\u{00A0}400\u{00A0}Ft",
        ])
        // Additív: a sima toArray() nem változik — az Arrayable szerződés
        // nem vesz paramétert, és a Collection-ök automatikus toArray()-je
        // ezen az alakon múlik.
        ->and($money->toArray())->toBe(['amount_minor' => 3_218_400, 'currency' => 'HUF']);
});

it('a parse() PHP_INT_MIN-t pontosan adja vissza — nem a (int) sztring-cast telítődéséből adódó eggyel kisebb értéket', function () {
    // (int) "9223372036854775808" PHP-ban PHP_INT_MAX-ra telítődik (a string
    // önmagában, pozitívan, már túlcsordul) — egy negálatlan `-9223372036854775807`-et
    // adna PHP_INT_MIN helyett. Ez az EGYETLEN tizenkilenc jegyű negatív
    // összeg, amire ez előfordulhat (general review, PR #106 follow-up).
    $display = MoneyDisplay::format(display_eur(PHP_INT_MIN), 'en');

    expect(MoneyDisplay::parse($display, new Currency('EUR', 2), 'en'))->toBe(PHP_INT_MIN);
});

it('a parse() szemetre kivételt dob, nem egy valószerűnek tűnő, de rossz számot', function () {
    expect(fn () => MoneyDisplay::parse('nem egy összeg', new Currency('EUR', 2), 'en'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => MoneyDisplay::parse('€1,2a3.00', new Currency('EUR', 2), 'en'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => MoneyDisplay::parse('', new Currency('EUR', 2), 'en'))
        ->toThrow(InvalidArgumentException::class);
});

it('a localeParts() nyelvenként és devizánként gyorsítótárazott — nem épít új NumberFormattert minden híváson', function () {
    $property = new ReflectionProperty(MoneyDisplay::class, 'localePartsCache');
    $property->setValue(null, []);

    MoneyDisplay::format(display_eur(100), 'hu');
    $afterFirst = $property->getValue();

    MoneyDisplay::format(display_eur(200), 'hu');
    $afterSecond = $property->getValue();

    // Két hívás, UGYANAZ a nyelv+deviza pár: a gyorsítótár egy bejegyzésnél
    // marad, nem nő — a második hívás nem épített új NumberFormattert.
    expect($afterFirst)->toHaveCount(1)
        ->and($afterSecond)->toBe($afterFirst);

    MoneyDisplay::format(display_huf(100), 'hu');
    expect($property->getValue())->toHaveCount(2);
});

it('a getSymbol()/getPattern() hamis visszatérését világos kivétellel jelzi, nem azzal, hogy egy TypeErrort dob odébb', function () {
    $method = new ReflectionMethod(MoneyDisplay::class, 'stringOrFail');

    expect(fn () => $method->invoke(null, false, 'the currency symbol for en/XXX'))
        ->toThrow(RuntimeException::class, 'the currency symbol for en/XXX')
        ->and($method->invoke(null, 'Ft', 'irrelevant'))->toBe('Ft');
});

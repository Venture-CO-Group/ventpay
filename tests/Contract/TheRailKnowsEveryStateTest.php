<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Subscriptions\Domain\PeriodCalculator;
use App\Modules\Subscriptions\Domain\SubscriptionState;

/**
 * A money rail MINDEN előfizetés-állapotot ismer, és mindegyiket néven nevezi.
 *
 * Az első alakom nyolc `SubscriptionState` esethez hét tagú uniót írt: az
 * `incomplete_expired` kimaradt. A TypeScript nem szólt, mert az érték
 * stringként érkezik a szerverről, és a hívó hely `as never`-rel elhallgattatta
 * az egyetlen ellenőrzést, ami megfogta volna. Az eredmény egy olyan
 * előfizetés, aminek az első fizetése soha nem sikerült és az ablaka bezárult,
 * így jelent meg: EGÉSZSÉGES színben, az „épp most kezdődött" pozícióban, egy
 * i18n-kulcsnak látszó szöveggel. Halott előfizetés újként lerajzolva, azon a
 * képernyőn, aminek pont az a dolga, hogy valaki észrevegye.
 *
 * Ugyanígy hiányzott az `unpaid` és az `incomplete_expired` MINDKÉT szótárból
 * — vagyis pont az a két állapot maradt szó nélkül, amelyik azt jelenti, hogy
 * a vevő elvesztette a hozzáférést, vagy soha meg sem kapta. A rail ígérete
 * („a szó, mindig") ott bukott meg, ahol a legtöbbet számít.
 *
 * Ez a teszt nem a mostani nyolc állapotot rögzíti, hanem a LEKÉPZÉS
 * TELJESSÉGÉT: aki új esetet vesz fel az enumba, ezen bukik el, nem egy
 * ügyfélnél.
 */
function rail_source(): string
{
    return (string) file_get_contents(base_path('resources/js/admin/Components/MoneyRail.vue'));
}

/**
 * Egy `export type X =` unió tagjai.
 *
 * @return list<string>
 */
function rail_union(string $type): array
{
    preg_match('/export type '.$type.' =((?:\s*\|\s*\'[a-z_]+\')+)/', rail_source(), $matched);

    expect($matched)->not->toBeEmpty("Nem találom a(z) {$type} uniót — átnevezték vagy más alakot kapott.");

    preg_match_all("/'([a-z_]+)'/", $matched[1], $members);

    return $members[1];
}

/**
 * Egy `const X: Record<…> = { … }` táblázat kulcsai, KOMMENTEK NÉLKÜL — egy
 * kikommentelt sor nem ad pozíciót, tehát nem is számíthat.
 *
 * @return list<string>
 */
function rail_table(string $name): array
{
    $source = rail_source();
    $start = strpos($source, "const {$name}: Record<");

    expect($start)->not->toBeFalse("Nincs `{$name}` táblázat a MoneyRail.vue-ban.");

    $end = strpos($source, "\n}", (int) $start);
    $block = (string) preg_replace(['~/\*.*?\*/~s', '~//[^\n]*~'], '', substr($source, (int) $start, (int) $end - (int) $start));

    preg_match_all('/^\s{2}([a-z_]+):\s*\{/m', $block, $keys);

    return $keys[1];
}

/**
 * @param  class-string<BackedEnum>  $enum
 * @return list<string>
 */
function enum_values(string $enum): array
{
    $values = array_map(fn (BackedEnum $case): string => (string) $case->value, $enum::cases());
    sort($values);

    return $values;
}

it('a rail uniói pontosan az enumok eseteit sorolják', function (string $type, string $enum) {
    $declared = rail_union($type);
    sort($declared);

    expect($declared)->toBe(enum_values($enum), "A(z) {$type} elmozdult a(z) {$enum} alól: az az állapot hely, szín és NÉV nélkül jelenne meg.");
})->with([
    ['RailState', SubscriptionState::class],
    ['PaymentRailState', PaymentState::class],
]);

it('a rail táblázatai MINDEN állapotnak adnak helyet és színt', function (string $table, string $enum) {
    // A TypeScript `Record<…>` ezt fordításkor is kikényszeríti — ha a
    // typecheck fut. Ez a teszt akkor is mér, amikor nem (a CI-ban a privát
    // csomagok miatt ma nem fut), és a PHP enumhoz köt, nem a TS unióhoz.
    $declared = rail_table($table);
    sort($declared);

    expect($declared)->toBe(enum_values($enum), "A(z) {$table} nem ad minden állapotnak jelölést.");
})->with([
    ['subscriptionRail', SubscriptionState::class],
    ['paymentRail', PaymentState::class],
]);

it('MINDKÉT szótár néven nevezi MINDEN állapotot', function (string $locale) {
    $source = (string) file_get_contents(base_path("resources/js/admin/i18n/{$locale}.ts"));

    preg_match('/\n    state: \{(.*?)\n    \},/s', $source, $block);

    expect($block)->not->toBeEmpty("Nincs `state` blokk a {$locale}.ts-ben.");

    preg_match_all('/^\s{8}([a-z_]+):/m', $block[1], $keys);

    $declared = $keys[1];
    $cases = array_map(fn (SubscriptionState $state): string => $state->value, SubscriptionState::cases());

    sort($declared);
    sort($cases);

    expect($declared)->toBe(
        $cases,
        "A {$locale} szótár állapot-listája elmozdult az enum alól. Egy hiányzó kulcs nem "
        .'üres szöveget ad, hanem magát a KULCSOT rajzolja a képernyőre — `state.unpaid` '
        .'ott, ahol a vevő hozzáférés-vesztésének kellene állnia.'
    );
})->with(['en', 'hu']);

it('MINDKÉT szótár néven nevezi MINDEN számlázási egységet', function (string $locale) {
    // Ugyanaz a hibaosztály, mint az állapotoké: egy hiányzó egység nem üres
    // szöveget ad, hanem a KULCSOT rajzolja ki. A lista forrása a számoló
    // maga, nem egy itt leírt másolat — ha új egység jön, ez bukik el.
    $units = (new ReflectionClassConstant(PeriodCalculator::class, 'INTERVALS'))->getValue();

    $source = (string) file_get_contents(base_path("resources/js/admin/i18n/{$locale}.ts"));

    preg_match('/\n    interval: \{(.*?)\n    \},/s', $source, $block);

    expect($block)->not->toBeEmpty("Nincs `interval` blokk a {$locale}.ts-ben.");

    preg_match_all('/^\s{8}([a-z_]+):/m', $block[1], $keys);

    $declared = $keys[1];
    sort($declared);
    sort($units);

    expect($declared)->toBe($units, "A {$locale} szótár egység-listája elmozdult a PeriodCalculator alól.");
})->with(['en', 'hu']);

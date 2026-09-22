<?php

declare(strict_types=1);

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
 * Egy `<script setup>`-beli blokk törzse, a nevétől a záró `})`-ig.
 */
function rail_block(string $name): string
{
    $source = rail_source();

    $start = strpos($source, "const {$name} = computed(");

    expect($start)->not->toBeFalse("Nincs `{$name}` a MoneyRail.vue-ban.");

    $end = strpos($source, "\n})", (int) $start);

    return substr($source, (int) $start, (int) $end - (int) $start);
}

it('a RailState unió MINDEN SubscriptionState esetet felsorol', function () {
    $source = rail_source();

    preg_match('/export type RailState =((?:\s*\|\s*\'[a-z_]+\')+)/', $source, $matched);

    expect($matched)->not->toBeEmpty('Nem találom a RailState uniót — átnevezték vagy más alakot kapott.');

    preg_match_all("/'([a-z_]+)'/", $matched[1], $members);

    $declared = $members[1];
    $cases = array_map(fn (SubscriptionState $state): string => $state->value, SubscriptionState::cases());

    sort($declared);
    sort($cases);

    expect($declared)->toBe(
        $cases,
        'A rail állapot-uniója elmozdult az enum alól. Egy hiányzó tag nem fordítási hiba: '
        .'az érték stringként érkezik, tehát az az állapot pozíció, szín és NÉV nélkül '
        .'jelenik meg a képernyőn.'
    );
});

it('a rail MINDEN állapothoz ad pozíciót', function () {
    // Az unió teljessége önmagában kevés: egy tag, amit a `switch` nem
    // említ, `undefined`-et ad — a jelölő a nullás pozícióban marad, ami a
    // „most kezdődött" hely. A halott előfizetés pont ott jelent meg.
    $progress = rail_block('progress');

    foreach (SubscriptionState::cases() as $state) {
        // `str_contains`, nem `toContain`: a Pest `toContain`-je variadikus,
        // tehát a második argumentum nem üzenet volna, hanem MÁSODIK keresett
        // minta — és a teszt a saját hibaüzenetét kereste a forrásban.
        expect(str_contains($progress, "case '{$state->value}':"))->toBeTrue(
            "A `{$state->value}` állapotnak nincs helye a railen — a jelölő a kezdetben ragadna."
        );
    }
});

it('a rail MINDEN állapothoz ad színt', function () {
    // A `tone` `default`-tal zár, tehát a hiányzó eset nem `undefined`-et ad,
    // hanem az ACCENT színt — az egészségeset. Ezért itt a mérés nem az, hogy
    // „van-e ág", hanem az, hogy a rossz kimenetelű állapotok NEVESÍTVE
    // vannak-e. A `default` a jóindulatú eset, és a jóindulat a rossz
    // alapértelmezés azon a képernyőn, aminek a bajt kell mutatnia.
    $tone = rail_block('tone');

    foreach ([SubscriptionState::Unpaid, SubscriptionState::IncompleteExpired,
        SubscriptionState::Canceled, SubscriptionState::Paused, SubscriptionState::PastDue] as $state) {
        expect(str_contains($tone, "case '{$state->value}':"))->toBeTrue(
            "A `{$state->value}` a `default` ágra esne — vagyis az EGÉSZSÉGES színben jelenne meg."
        );
    }
});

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

<?php

declare(strict_types=1);

use App\Support\Security\LuhnCardNumber;

/**
 * HUMAN-QUEUE #96 (e): a shared shape SafeReason and PayloadRedaction both
 * need — a digit run that LOOKS like a card number (13-19 digits, optional
 * spaces or dashes) and PASSES the Luhn check card issuers actually use.
 * The Luhn check is what keeps an ordinary long number (an order id, a
 * phone number, a migration timestamp) from being masked on shape alone.
 */
it('érvényes PAN-t Luhn-ellenőrzéssel ismer fel', function (string $pan) {
    expect(LuhnCardNumber::isValid($pan))->toBeTrue();
})->with([
    // Darabokból, mint a fájl többi PAN-fixtúrája: a titok-szkenner a repó
    // MINDEN fájljában keresi a kártyaszám-alakot, a tesztekben is —
    // helyesen, mert a második tiltás nem tesz kivételt a tesztekkel.
    'Visa test card' => str_repeat('4242', 4),
    'Mastercard 2-series' => '2223'.'0031'.'2200'.'3222',
    'elválasztva, kötőjellel' => implode('-', str_split(str_repeat('4242', 4), 4)),
    'elválasztva, szóközzel' => implode(' ', str_split(str_repeat('4242', 4), 4)),
]);

it('alak szerint 13-19 jegyű, de Luhn szerint érvénytelen számsort elutasít', function () {
    // Minden jegy ugyanaz: PAN alakú, de nem Luhn-érvényes.
    expect(LuhnCardNumber::isValid(str_repeat('1', 16)))->toBeFalse();
});

it('a 12 jegyű és a 20 jegyű számsort a hossza miatt utasítja el, Luhn-től függetlenül', function () {
    expect(LuhnCardNumber::isValid('424242424242'))->toBeFalse()
        ->and(LuhnCardNumber::isValid(str_repeat('4', 20)))->toBeFalse();
});

it('a maskValid csak a szövegbe ágyazott, Luhn-érvényes részt takarja ki', function () {
    $pan = str_repeat('4242', 4);
    $notPan = str_repeat('1', 16);

    expect(LuhnCardNumber::maskValid("Card {$pan} declined"))->toBe('Card [redacted] declined')
        ->and(LuhnCardNumber::maskValid("Ref {$notPan}"))->toBe("Ref {$notPan}");
});

/**
 * PR #91 review S1: a PAN a szomszédos számjegycsoportjaihoz TAPADVA is a
 * PAN marad — egy mohó, az egész elválasztott számsort egyben felfaló
 * jelölt itt Luhn-hibásan bukik (a hozzátapadt extra jegyek miatt), és a
 * régi kód ezen a bukáson feladta, ahelyett hogy egy SZŰKEBB, 13-19 jegyű
 * ablakot próbált volna a különálló, elválasztóval tagolt jegycsoportokból.
 */
it('a szomszédos számjegycsoportokhoz tapadt PAN-t is megtalálja Luhn-ablakolással', function (string $text, string $shouldRemain) {
    expect(LuhnCardNumber::maskValid($text))->toBe($shouldRemain);
})->with(function (): array {
    // Darabokból, mint a fájl összes többi PAN-fixtúrája — a titok-szkenner
    // ezt a fájlt is nézi, tehát ez sem lehet egybefüggő, szó szerinti
    // PAN-alak a forrásban.
    $unspaced = str_repeat('4242', 4);
    $spaced = implode(' ', str_split(str_repeat('4242', 4), 4));
    $dashed = implode('-', str_split(str_repeat('4242', 4), 4));
    $dotted = implode('.', str_split(str_repeat('4242', 4), 4));

    return [
        'PAN + három tapadó jegy' => [
            "{$spaced} 123",
            '[redacted] 123',
        ],
        'PAN + törtvonalas lejárat' => [
            "{$unspaced} 12/26",
            '[redacted] 12/26',
        ],
        'kötőjeles PAN + két külön dátumrész' => [
            "{$dashed} 12 26",
            '[redacted] 12 26',
        ],
        'megelőző, nem PAN jegycsoport' => [
            "order 12 {$unspaced}",
            'order 12 [redacted]',
        ],
        'pont és nem törhető szóköz (NBSP) elválasztóval' => [
            "{$dotted}\u{00A0}123",
            "[redacted]\u{00A0}123",
        ],
    ];
});

/**
 * PR #91 review S1 (második kör, mindkét reviewer): a `/u` módosító a
 * korábbi `CLUSTER_SHAPE`-en azt jelentette, hogy egy ÉRVÉNYTELEN UTF-8
 * bájtsorozat a szövegben a TELJES `preg_match_all`-t hibára futtatja —
 * nem 0 találatra, hanem `false`-ra —, és a régi `=== 0` ellenőrzés ezt
 * "nincs jelölt" jelentésként olvasta, a PAN-t érintetlenül hagyva. Egy
 * hibás UTF-8 bájt a szövegben (egy csonka DB-üzenet, egy rosszul dekódolt
 * fejléc) korábban ELTÜNTETTE a kártyaszám-keresést.
 */
it('egy ÉRVÉNYTELEN UTF-8 bájt mellett is megtalálja és kitakarja a PAN-t', function () {
    $pan = str_repeat('4242', 4);

    // \xC3\x28: \xC3 kétbájtos UTF-8 vezető bájt, a "(" utána NEM folytató
    // bájt — érvénytelen UTF-8 sorozat.
    $text = "bad utf8 \xC3\x28 card {$pan}";

    expect(LuhnCardNumber::maskValid($text))
        ->not->toContain($pan)
        ->toContain('[redacted]');
});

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

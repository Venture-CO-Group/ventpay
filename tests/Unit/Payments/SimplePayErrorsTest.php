<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Infrastructure\SimplePay\SimplePayErrors;

/**
 * A szolgáltató numerikus kódjai a mag szótárára.
 *
 * A leképzés nem kényelem: a `.claude/rules/payments.md` szerint a
 * `stolen_card` és a `fraudulent` NULLA újrapróbálást és azonnali leválasztást
 * jelent, az `insufficient_funds` pedig egy későbbi próbát. Ugyanaz a
 * kimenet két különböző néven két különböző pénzügyi döntés.
 */
it('a MEGNEVEZETT kódot lefordítja', function () {
    expect(SimplePayErrors::map([2064]))->toBe(GatewayFailure::InsufficientFunds)
        ->and(SimplePayErrors::map([2068]))->toBe(GatewayFailure::AuthenticationRequired)
        ->and(SimplePayErrors::map([5000]))->toBe(GatewayFailure::TemporarilyUnavailable);
});

it('SZÖVEGKÉNT érkező számot is ért', function () {
    // A szolgáltató JSON-ja hol számként, hol idézőjelben küldi.
    expect(SimplePayErrors::map(['2064']))->toBe(GatewayFailure::InsufficientFunds);
});

it('az ISMERETLEN kód ISMERETLEN marad, nem elutasítás', function () {
    // `Declined`-ra fordítva egy kód, amit nem tanítottunk meg, egy találgatás
    // lenne, aminek a vevő pénze a tétje; kemény hibára fordítva pedig egy
    // fizetés maradna a földön, amit egy újrapróbálás beszedett volna.
    expect(SimplePayErrors::map([9999]))->toBe(GatewayFailure::Unknown);
});

it('a MEGNEVEZETT kód akkor is győz, ha egy általános mellett áll', function () {
    // A szolgáltató listát küld. Az utolsót véve egy záró általános kód
    // eltörölné a `stolen_card`-ot — az az egy válasz, amit nem szabad
    // felpuhítani.
    expect(SimplePayErrors::map([9999, 2064]))->toBe(GatewayFailure::InsufficientFunds)
        ->and(SimplePayErrors::map([2064, 9999]))->toBe(GatewayFailure::InsufficientFunds);
});

it('a NEM SZÁM bejegyzést átugorja, nem hasal el rajta', function () {
    expect(SimplePayErrors::map(['akarmi', null, ['beagyazott'], 2064]))
        ->toBe(GatewayFailure::InsufficientFunds);
});

it('ÜRES listára ISMERETLEN', function () {
    expect(SimplePayErrors::map([]))->toBe(GatewayFailure::Unknown)
        ->and(SimplePayErrors::map(['csak-szoveg']))->toBe(GatewayFailure::Unknown);
});

it('KÉT MEGNEVEZETT kód közül az ELSŐ dönt', function () {
    // A sorrend szabálya nem stílus: az utolsót véve egy záró általános kód
    // eltörölné a `stolen_card`-ot, ami az egyetlen válasz, amit nem szabad
    // felpuhítani. A korábbi teszt ezt nem mérte — csak ismeretlen kód mellett
    // volt megnevezett —, tehát az „utolsó dönt" mutáció túlélte.
    expect(SimplePayErrors::map([2064, 2067]))->toBe(GatewayFailure::InsufficientFunds)
        ->and(SimplePayErrors::map([2067, 2064]))->toBe(GatewayFailure::IssuerBlocked);
});

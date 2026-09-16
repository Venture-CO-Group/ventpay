<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\StornoOrCorrection;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;

/**
 * Specifikáció 13.3: teljes visszatérítés → SZTORNÓ, részleges vagy adatjavítás
 * → HELYESBÍTŐ. A szabály egy helyen él, mert a két bizonylat jogilag különböző
 * dolog: a sztornó azt mondja, hogy az ügylet nem történt meg, a helyesbítő azt,
 * hogy másképp történt.
 */
/**
 * Saját néven: a Pest MINDEN tesztfájlt egy folyamatba tölt, tehát két azonos
 * nevű globális függvény végzetes hiba — nem egy bukó teszt, hanem az egész
 * készlet. A `huf()` már él a `MoneyTest`-ben.
 */
function storno_huf(int $minor): Money
{
    return Money::of($minor, new Currency('HUF', 0));
}

it('a TELJES visszatérítés sztornó', function () {
    expect(StornoOrCorrection::forRefund(storno_huf(31_000), storno_huf(31_000)))->toBe(FiscalDocumentKind::Storno);
});

it('a RÉSZLEGES visszatérítés helyesbítő', function () {
    expect(StornoOrCorrection::forRefund(storno_huf(31_000), storno_huf(10_000)))->toBe(FiscalDocumentKind::Correction);
});

it('az utolsó forintig részleges az részleges', function () {
    // 30 999 nem 31 000. A „gyakorlatilag teljes" fogalom itt nem létezik: a
    // különbség egy fillér is lehet, és a bizonylat típusa attól más lesz.
    expect(StornoOrCorrection::forRefund(storno_huf(31_000), storno_huf(30_999)))->toBe(FiscalDocumentKind::Correction);
});

it('az adatjavítás akkor is helyesbítő, ha nincs visszatérítés', function () {
    // Elírt név vagy adószám: az ügylet megtörtént, csak a bizonylat mond róla
    // valami rosszat. Sztornózva azt állítanánk, hogy meg sem történt.
    expect(StornoOrCorrection::forDataFix())->toBe(FiscalDocumentKind::Correction);
});

it('a visszatérítés nem haladhatja meg a számla összegét', function () {
    // A pénzszabályok kimondják; itt azért is számít, mert a „több mint teljes"
    // eset sztornónak LÁTSZANA egy naiv >= összehasonlításban.
    expect(fn () => StornoOrCorrection::forRefund(storno_huf(31_000), storno_huf(31_001)))
        ->toThrow(InvalidArgumentException::class);
});

it('a nulla visszatérítés nem bizonylat', function () {
    expect(fn () => StornoOrCorrection::forRefund(storno_huf(31_000), storno_huf(0)))
        ->toThrow(InvalidArgumentException::class);
});

it('eltérő devizát nem hasonlít össze', function () {
    expect(fn () => StornoOrCorrection::forRefund(
        storno_huf(31_000),
        Money::of(100, new Currency('EUR', 2)),
    ))->toThrow(InvalidArgumentException::class);
});

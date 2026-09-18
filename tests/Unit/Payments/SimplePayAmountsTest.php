<?php

declare(strict_types=1);

use App\Modules\Payments\Infrastructure\SimplePay\SimplePayAmounts;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;

/**
 * A második adapter pénz-leképzése.
 *
 * A mag kisegységben számol és másban soha; ez a szolgáltató úgy mondja az
 * összeget, ahogy egy számla — a forint `31000`, az euró `310.00`. A százas
 * szorzó egyetlen helyen él, mert két helyen alkalmazva előbb-utóbb kétszer
 * alkalmazódik.
 *
 * A `.claude/rules/money.md` property-based tesztet követel mindenre, ami pénzt
 * számol. Itt a tulajdonság a KÖRBEJÁRÁS: ami kimegy és visszajön, az
 * ugyanannyi — bitre, nem kerekítve.
 */
beforeEach(function () {
    $this->amounts = new SimplePayAmounts;
    $this->huf = new Currency('HUF', 0);
    $this->eur = new Currency('EUR', 2);
});

it('a FORINT kitevője nulla, tehát nincs tizedes', function () {
    // Aki forintot fillérben küld, kétszer téved: egyszer a szolgáltatónál,
    // egyszer a számlán.
    expect($this->amounts->toProvider(Money::of(31_000, $this->huf)))->toBe('31000');
});

it('az EURÓ két tizedessel megy ki, és nem float-on keresztül', function () {
    expect($this->amounts->toProvider(Money::of(31_000, $this->eur)))->toBe('310.00')
        ->and($this->amounts->toProvider(Money::of(5, $this->eur)))->toBe('0.05')
        ->and($this->amounts->toProvider(Money::of(100, $this->eur)))->toBe('1.00');
});

it('NEGATÍV összeg előjele nem szivárog a törtrészbe', function () {
    // A kézenfekvő `intdiv` és `%` negatív bemeneten `-3.-50`-et adna.
    expect($this->amounts->toProvider(Money::of(-350, $this->eur)))->toBe('-3.50');
});

it('KÖRBEJÁRÁS: ami kimegy és visszajön, bitre ugyanannyi', function () {
    // Property-based, a `money.md` szerint kötelezően. A határok külön is
    // benne vannak: nulla, egy kisegység, és egy összeg a 32 bites tartomány
    // fölött — az utóbbin egy float-alapú leképzés már nem pontos.
    $cases = [0, 1, 5, 99, 100, 101, 999, 1_000, 31_000, 2_147_483_648, 9_007_199_254_740_993];

    for ($i = 0; $i < 200; $i++) {
        $cases[] = random_int(0, 100_000_000_000);
    }

    foreach ($cases as $minor) {
        foreach ([$this->huf, $this->eur] as $currency) {
            $money = Money::of($minor, $currency);

            expect($this->amounts->fromProvider($this->amounts->toProvider($money), $currency)->amountMinor)
                ->toBe($minor, "{$minor} {$currency->code}");
        }
    }
});

it('a FLOAT-ként érkező összeget elutasítja, nem kerekíti', function () {
    // Ha a szolgáltató idézőjelek nélkül küldi a `310.00`-t, a dekódoló
    // double-t csinál belőle, és az utolsó jegy már nem megbízható. Nincs
    // becsületes kerekítés vissza: a kérdés az, hogy melyik összeget gondolta,
    // és egy float erre nem tud válaszolni.
    expect(fn () => $this->amounts->fromProvider(310.00, $this->eur))
        ->toThrow(InvalidArgumentException::class, 'floating point');
});

it('TÖBB tizedest, mint amennyi a devizának van, elutasít', function () {
    // Fél cent csendben elejtve az a fajta eltérés, amit egy rekonciliáció egy
    // hónapon át keres.
    expect(fn () => $this->amounts->fromProvider('310.005', $this->eur))
        ->toThrow(InvalidArgumentException::class, '2 decimal');

    expect(fn () => $this->amounts->fromProvider('310.5', $this->huf))
        ->toThrow(InvalidArgumentException::class, '0 decimal');
});

it('NEM SZÁM összeget elutasít', function () {
    foreach (['', 'akarmi', '31 000', '3e4', '31,00', '.5'] as $bad) {
        expect(fn () => $this->amounts->fromProvider($bad, $this->huf))
            ->toThrow(InvalidArgumentException::class, 'not a number');
    }
});

it('EGÉSZKÉNT érkező összeget is elfogad, a deviza kitevője szerint', function () {
    // A szolgáltató a forintot egészként küldi vissza, az eurót szövegként.
    expect($this->amounts->fromProvider(31_000, $this->huf)->amountMinor)->toBe(31_000)
        ->and($this->amounts->fromProvider(310, $this->eur)->amountMinor)->toBe(31_000);
});

it('a TÚLCSORDULÓ összeget elutasítja, mielőtt float lenne belőle', function () {
    // A `(int) $whole * 10 ** $exponent` túlcsorduláskor CSENDBEN double-lá
    // válik — és egy double, ami kisegységet tart, az első tiltás. A
    // `Money::of()` int típusjelölése fogja meg, nem ez az osztály: a hívó egy
    // `TypeError`-t kap ott, ahol `InvalidArgumentException`-t vár, és az
    // `amountFrom()` `catch`-e nem az az alak.
    //
    // Forinttal ez nem látszik: kitevő nélkül nincs szorzás, a `(int)` cast
    // pedig `PHP_INT_MAX`-ra telít. A tesztem korábban forinttal mért, és a
    // hiányzó őr mutációja ezért túlélt.
    expect(fn () => $this->amounts->fromProvider('99999999999999999999.99', $this->eur))
        ->toThrow(InvalidArgumentException::class, 'larger than any money');

    expect(fn () => $this->amounts->fromProvider('9223372036854775807.99', $this->eur))
        ->toThrow(InvalidArgumentException::class, 'larger than any money');

    // A HATÁR mindkét oldala. Csak alulról mérve egy `bccomp($fraction.$whole)`
    // sorrendcsere túlélt: a `92233720368547758.08` — az ELSŐ elutasítandó
    // érték — átment volna, `$minor` double lett volna belőle, és a
    // `Money::of()` `TypeError`-t dobott volna. Pont az az alak, amiről ennek
    // a metódusnak a kommentje azt mondja, hogy megelőzi.
    expect($this->amounts->fromProvider('92233720368547758.07', $this->eur)->amountMinor)
        ->toBe(9223372036854775807);

    expect(fn () => $this->amounts->fromProvider('92233720368547758.08', $this->eur))
        ->toThrow(InvalidArgumentException::class, 'larger than any money');
});

it('RÖVIDEBB törtrészt a deviza szerint PÁRNÁZ, jobbról', function () {
    // `310.5` euróban 31050, nem 31005. A körbejárási property ezt szerkezetileg
    // nem éri el: a `toProvider` mindig teljes szélességű törtrészt ad, tehát az
    // egyjegyű törtrész ága sosem fut le benne — mérve, a `STR_PAD_LEFT`
    // mutáns a TELJES készleten túlélt, és fél euró tűnt el csendben.
    expect($this->amounts->fromProvider('310.5', $this->eur)->amountMinor)->toBe(31_050)
        ->and($this->amounts->fromProvider('310.05', $this->eur)->amountMinor)->toBe(31_005);
});

it('a NEGATÍV előjelet visszafelé is megtartja', function () {
    // A property-teszt `random_int(0, …)`-ból dolgozik, tehát a negatív ág
    // fedetlen volt: az előjelet eldobva egy visszatérítés pozitív összegként
    // jött volna vissza.
    expect($this->amounts->fromProvider('-310.00', $this->eur)->amountMinor)->toBe(-31_000)
        ->and($this->amounts->fromProvider('-31000', $this->huf)->amountMinor)->toBe(-31_000);
});

it('SZÓKÖZZEL párnázott összeget is elolvas', function () {
    // A `trim()` törölhető volt úgy, hogy a készlet zöld marad — és egy
    // szóközzel párnázott összeg `null`-lá válik, abból „a szolgáltató nem
    // mondta meg", abból pedig egy kifizetett, mégis kiegyenlítetlen bizonylat
    // a behajtási létrán. Ugyanaz az út, mint a vezető nullák esetében.
    expect($this->amounts->fromProvider(' 31000 ', $this->huf)->amountMinor)->toBe(31_000)
        ->and($this->amounts->fromProvider("\t310.00\n", $this->eur)->amountMinor)->toBe(31_000);
});

<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\UnsupportedAmount;
use App\Modules\Payments\Infrastructure\Stripe\StripeAmountMapper;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\UnknownCurrency;

/**
 * A Stripe HUF-sajátossága KIZÁRÓLAG az adapter felelőssége (CLAUDE.md 5.).
 *
 * A domainben a forint kitevője nulla: `amount_minor` forintot jelent. A Stripe
 * a HUF-ot a saját API-jában századokban várja, ÉS megköveteli, hogy az összeg
 * százzal osztható legyen. A kettő együtt azt adja, hogy a ×100 átváltás a
 * szabályt konstrukcióból teljesíti — a teszt ezt méri, nem feltételezi.
 */
/**
 * A regiszter helyben, nem az adatbázisból.
 *
 * Ez egység-teszt: a kitevő forrása a `Currencies` kontraktus, és az, hogy a
 * szállítója adatbázis, ennek a kódnak nem tartozik rá. A konténerből kérve a
 * teszt egy DB-kapcsolatot követelt, és a „nulla hitelesítő adattal is zöld"
 * futásban `QueryException`-nel bukott — olyan hibával, aminek semmi köze
 * ahhoz, amit mér.
 */
function currency_registry(int $hufExponent = 0): Currencies
{
    return new class($hufExponent) implements Currencies
    {
        public function __construct(private readonly int $hufExponent) {}

        public function get(string $code): Currency
        {
            $code = strtoupper($code);

            $exponent = match ($code) {
                'HUF' => $this->hufExponent,
                'JPY' => 0,
                'EUR', 'USD', 'GBP', 'CHF' => 2,
                default => throw UnknownCurrency::code($code),
            };

            return new Currency($code, $exponent);
        }

        public function all(): array
        {
            return array_map($this->get(...), ['HUF', 'JPY', 'EUR', 'USD', 'GBP', 'CHF']);
        }
    };
}

beforeEach(function () {
    $this->mapper = new StripeAmountMapper(currency_registry());
    $this->huf = new Currency('HUF', 0);
    $this->eur = new Currency('EUR', 2);
});

it('a forintot századokra váltja, és az eredmény százzal osztható', function () {
    expect($this->mapper->toStripe(Money::of(31_000, $this->huf)))->toBe(3_100_000)
        ->and($this->mapper->toStripe(Money::of(31_000, $this->huf)) % 100)->toBe(0)
        ->and($this->mapper->toStripe(Money::of(1, $this->huf)))->toBe(100);
});

it('a kéttizedesű devizát érintetlenül adja tovább', function () {
    expect($this->mapper->toStripe(Money::of(12_700, $this->eur)))->toBe(12_700);
});

it('visszafelé is pontos — a kerekítés sehol nem jelenik meg', function () {
    // Property: minden forintösszegre oda-vissza ugyanaz jön ki.
    mt_srand(20260914);

    for ($i = 0; $i < 500; $i++) {
        $minor = mt_rand(1, 50_000_000);
        $money = Money::of($minor, $this->huf);

        expect($this->mapper->fromStripe($this->mapper->toStripe($money), 'huf')->amountMinor)
            ->toBe($minor);
    }
});

it('a nem százzal osztható beérkező HUF összeget elutasítja, nem kerekíti', function () {
    // Ha a Stripe valaha ilyet küld, az azt jelenti, hogy a szabály, amire
    // építünk, megváltozott. Kerekítve ez néma fillérveszteség lenne minden
    // tranzakción; elutasítva hangos hiba egy helyen.
    expect(fn () => $this->mapper->fromStripe(3_100_050, 'huf'))
        ->toThrow(UnsupportedAmount::class);
});

it('a rosszul konfigurált HUF kitevőt is elutasítja, mielőtt összeget küldene', function () {
    // Fillérben tárolt forint: a ×100 átváltás után százszoros összeg menne ki.
    // Ez az a hiba, ami a spec szerint „kétszer téved".
    expect(fn () => $this->mapper->toStripe(Money::of(31_000, new Currency('HUF', 2))))
        ->toThrow(UnsupportedAmount::class);
});

it('a devizakódot a Stripe alakjában adja — kisbetűvel', function () {
    expect($this->mapper->currencyFor(Money::of(1, $this->huf)))->toBe('huf')
        ->and($this->mapper->currencyFor(Money::of(1, $this->eur)))->toBe('eur');
});

it('nulla összeget nem küld ki', function () {
    // A Stripe elutasítja, de a hibaüzenete a hívónak semmit nem mond arról,
    // melyik belső művelet állított elő nulla forintos fizetést.
    expect(fn () => $this->mapper->toStripe(Money::of(0, $this->huf)))
        ->toThrow(UnsupportedAmount::class);
});

it('negatív összeget sem — a visszatérítés iránya a végponté, nem az összegé', function () {
    expect(fn () => $this->mapper->toStripe(Money::of(-100, $this->huf)))
        ->toThrow(UnsupportedAmount::class);
});

it('a rosszul konfigurált kitevőt BEFELÉ is elutasítja', function () {
    // Kifelé helyesen dobott, befelé viszont némán századrészt adott:
    // 310,00 Ft ott, ahol 31 000-et fizettek.
    // A kitevő az adatbázisból jön, tehát a hibás konfiguráció itt egy hibásan
    // regisztrált deviza — pontosan az, ami egy rossz migrációból előállhat.
    $mapper = new StripeAmountMapper(currency_registry(hufExponent: 2));

    expect(fn () => $mapper->fromStripe(3_100_000, 'huf'))->toThrow(UnsupportedAmount::class);
});

it('nullát és negatívat befelé sem fogad el', function () {
    expect(fn () => $this->mapper->fromStripe(0, 'huf'))->toThrow(UnsupportedAmount::class)
        ->and(fn () => $this->mapper->fromStripe(-1_000_000, 'huf'))->toThrow(UnsupportedAmount::class);
});

it('a túlcsordulást a saját hibájával utasítja el, nem TypeError-ral', function () {
    // A ×100 szorzás PHP-ban floattá csordul — és a float pénzen az első
    // tiltás.
    expect(fn () => $this->mapper->toStripe(Money::of(PHP_INT_MAX, $this->huf)))
        ->toThrow(UnsupportedAmount::class);
});

/**
 * feeFromStripe() — HUMAN-QUEUE #97 (a), tulajdonosi döntés 2026-10-01.
 *
 * Ez a KIZÁRÓLAGOS hely, ahol ez az adapter egy fillérben érkező HUF-díjat
 * kerekít: félnél felfelé, egész forintra, mielőtt a domain Money-t kap. A
 * domain innentől fillért soha nem lát — a visszaadott Money már a végső,
 * egész forintos érték, amin semmi lejjebb nem kerekít még egyszer.
 *
 * fromStripe()/signedFromStripe() szándékosan érintetlen marad (ld. fent a
 * „nem százzal osztható... elutasítja, nem kerekíti" teszt): az az általános
 * összeg-konverzió, amin a kiszámlázott/terhelt összeg, a visszatérítés és a
 * vita összege megy át, és AZOKNAK 100-zal oszthatónak KELL lenniük — csak a
 * DÍJ az, aminek nem kell, mert egy kulcsszámított, nem a mi oldalunkon
 * kerekített érték.
 */
it('a nem százzal osztható HUF-díjat félnél felfelé egész forintra kerekíti, a Stripe-határon', function () {
    // 19 050 fillér = 190,50 Ft — pontosan a fél, ami felfelé kerekül: 191 Ft.
    expect($this->mapper->feeFromStripe(19_050, 'huf')->amountMinor)->toBe(191)
        ->and($this->mapper->feeFromStripe(19_050, 'huf')->currency->code)->toBe('HUF');
});

it('a százzal osztható HUF-díjat változatlanul adja, kerekítés nélkül', function () {
    expect($this->mapper->feeFromStripe(32_000, 'huf')->amountMinor)->toBe(320);
});

it('a kéttizedesű devizájú díjat nem kerekíti — ott nincs mit', function () {
    expect($this->mapper->feeFromStripe(100, 'eur')->amountMinor)->toBe(100)
        ->and($this->mapper->feeFromStripe(100, 'eur')->currency->code)->toBe('EUR');
});

it('a feeFromStripe is elutasítja a rosszul konfigurált HUF kitevőt, nem kerekíti el a hibát', function () {
    $mapper = new StripeAmountMapper(currency_registry(hufExponent: 2));

    expect(fn () => $mapper->feeFromStripe(19_050, 'huf'))->toThrow(UnsupportedAmount::class);
});

/**
 * Kerekítési határesetek (PR #103 review 2 és 4). 49 és 150 fillér a
 * mappernél a kerekítés ARITMETIKÁJÁT méri — a StripeGatewayTest méri azt,
 * hogy egy nullára kerekülő díj a gateway szintjén NEM válik eseménnyé.
 * A nagy érték a `PHP_INT_MAX`-hoz közeli skálát méri, bcmath-on át, a sima
 * PHP-összeadás túlcsordulása nélkül.
 */
it('kerekítési határesetek, előjelesen is', function (int $fillerek, int $expectedWholeForints) {
    expect($this->mapper->feeFromStripe($fillerek, 'huf')->amountMinor)->toBe($expectedWholeForints);
})->with([
    '49 fillér -> 0 Ft (lefelé)' => [49, 0],
    '50 fillér -> 1 Ft (félnél felfelé)' => [50, 1],
    '149 fillér -> 1 Ft (lefelé)' => [149, 1],
    '150 fillér -> 2 Ft (félnél felfelé)' => [150, 2],
    '-50 fillér -> -1 Ft (nullától távolodva)' => [-50, -1],
    '-150 fillér -> -2 Ft' => [-150, -2],
    '-19050 fillér -> -191 Ft' => [-19_050, -191],
    'PHP_INT_MAX közelében, lefelé eső maradékkal' => [9_223_372_036_854_775_749, 92_233_720_368_547_757],
    'PHP_INT_MAX közelében, pontosan félen' => [9_223_372_036_854_775_750, 92_233_720_368_547_758],
]);

/**
 * property: minden fillérértékre — előjelesen is — a feeFromStripe a
 * nullától távolodó félnél-felfelé egész forintot adja.
 *
 * A PHP `%` operátora ELŐJELES: `-19050 % 100` nem 50, hanem -50. Egy
 * `$fillerek % 100 >= 50` alakú oracle emiatt a teljes negatív tartományon
 * hibásan ítélne, méghozzá csendben — az eredeti verzió ezt a tartományt
 * nem is mintázta (PR #103 review 4). Az oracle itt az ABSZOLÚT értéken
 * kerekít, és az eredeti előjelet állítja vissza — ugyanaz az irány, amit a
 * `Rounding::halfUp()` dokumentációja is ír le ("half away from zero").
 *
 * A korábbi "nincs második kerekítés" állítás a `toStripe()`-on át ment —
 * ami egy NULLA vagy NEGATÍV Money-n `UnsupportedAmount::notPositive`-ot
 * dobott volna, tehát a mintavételt szándékosan az 1-49 sávból és a negatív
 * tartományból távol kellett tartani. Ehelyett az "nincs második kerekítés"
 * állítás itt IDEMPOTENCIA: a már kerekített forintot századra visszaszorozva
 * és ÚJRA a mérendő függvényen átengedve ugyanazt az értéket kapjuk —
 * nullán és negatív előjelen is igaz, és nem igényli a `toStripe()` pozitív
 * összeg szabályát.
 */
it('property: minden fillérértékre, előjelesen is, a feeFromStripe a nullától távolodó félnél-felfelé egész forintot adja', function () {
    mt_srand(20261002);

    for ($i = 0; $i < 500; $i++) {
        $fillerek = mt_rand(-50_000_000, 50_000_000);

        if ($fillerek === 0) {
            // A gateway réteg a nullát (és a nullára kerekülőt) a hívás
            // ELŐTT/UTÁN szűri ki (StripeGatewayTest) — a mapper önmagában a
            // nullát is korrekt Money-ként adja vissza, de ez nem tartozik
            // ehhez a mintához: a nulla fillér a Stripe válaszában soha nem
            // jelent díjat, csak annak hiányát.
            continue;
        }

        $sign = $fillerek <=> 0;
        $abs = abs($fillerek);
        $expected = $sign * (intdiv($abs, 100) + ($abs % 100 >= 50 ? 1 : 0));

        $fee = $this->mapper->feeFromStripe($fillerek, 'huf');

        expect($fee->amountMinor)->toBe($expected)
            ->and($fee->currency->code)->toBe('HUF')
            // Idempotencia, nem oda-vissza Stripe-konverzió: a már kerekített
            // forintot századra visszaszorozva és újra átengedve a mérendő
            // függvényen, ugyanazt az értéket kapjuk — az EGYETLEN kerekítés
            // itt történt, és semmi lejjebb nem nyúl bele még egyszer, nullán
            // és negatív előjelen is.
            ->and($this->mapper->feeFromStripe($fee->amountMinor * 100, 'huf')->amountMinor)->toBe($expected);
    }
});

it('a feeFromStripe negatív összeget is egyszer, a nullától elfelé kerekít: az átváltott visszatérítés is olvasható (A5)', function () {
    // Az átváltott mozgás bruttója (EUR-ban visszatérítve, HUF-ban
    // elszámolva) negatív is lehet; a félérték ugyanúgy a nullától elfelé.
    expect($this->mapper->feeFromStripe(-739_841, 'huf')->amountMinor)->toBe(-7_398)
        ->and($this->mapper->feeFromStripe(-739_850, 'huf')->amountMinor)->toBe(-7_399)
        ->and($this->mapper->feeFromStripe(739_850, 'huf')->amountMinor)->toBe(7_399)
        ->and($this->mapper->feeFromStripe(739_849, 'huf')->amountMinor)->toBe(7_398);
});

it('property: a feeFromStripe a pontos fillér-értéktől legfeljebb fél forintra tér el, előjeltől függetlenül, és előjel-szimmetrikus', function () {
    mt_srand(4242);

    for ($i = 0; $i < 2_000; $i++) {
        $fillér = mt_rand(-50_000_000, 50_000_000);
        $forint = $this->mapper->feeFromStripe($fillér, 'huf')->amountMinor;

        expect(abs($forint * 100 - $fillér))->toBeLessThanOrEqual(50)
            ->and($this->mapper->feeFromStripe(-$fillér, 'huf')->amountMinor)->toBe(-$forint);
    }
});

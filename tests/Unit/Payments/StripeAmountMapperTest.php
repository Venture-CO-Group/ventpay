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

<?php

declare(strict_types=1);

use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\AmountOutOfRange;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * `.claude/rules/money.md`: pénzt számoló kódra property-based teszt kötelező.
 * A konverzió pénzt számol.
 *
 * A kézzel írt példák azt mérik, amire gondoltunk; ez azt, amire nem. Fix
 * maggal, hogy egy bukás reprodukálható legyen.
 *
 * A központi állítás nem egy második implementáció — az ugyanazt a hibát
 * követné el —, hanem magának a „fél felfelé" kerekítésnek a DEFINÍCIÓJA, pontos
 * egész aritmetikával ellenőrizve: ha a válasz r, a számláló N és a nevező D,
 * akkor |N − r·D| · 2 ≤ |D|, és döntetlennél r a nullától elfelé van. Ez
 * egyszerre zárja ki a köztes kerekítést (az kettőnél nagyobb eltérést adna) és
 * a rossz irányt.
 */
beforeEach(function () {
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    Carbon::setTestNow(Carbon::parse('2026-03-16T09:00:00Z'));
});

afterEach(fn () => Carbon::setTestNow());

/**
 * @return array{0: string, 1: string} the exact numerator and denominator of
 *                                     amount × (rateFrom/unitFrom) ÷ (rateTo/unitTo),
 *                                     with the minor unit exponents folded in
 */
function fx_exact_ratio(int $amount, array $from, array $to, int $fromExponent, int $toExponent): array
{
    $scale = static fn (string $rate): array => [
        str_replace('.', '', $rate),
        bcpow('10', (string) (str_contains($rate, '.') ? strlen(explode('.', $rate)[1]) : 0), 0),
    ];

    [$fromDigits, $fromScale] = $scale($from['rate']);
    [$toDigits, $toScale] = $scale($to['rate']);

    $numerator = bcmul((string) $amount, $fromDigits, 0);
    $numerator = bcmul($numerator, $toScale, 0);
    $numerator = bcmul($numerator, (string) $to['unit'], 0);
    $numerator = bcmul($numerator, bcpow('10', (string) $toExponent, 0), 0);

    $denominator = bcmul($toDigits, $fromScale, 0);
    $denominator = bcmul($denominator, (string) $from['unit'], 0);
    $denominator = bcmul($denominator, bcpow('10', (string) $fromExponent, 0), 0);

    return [$numerator, $denominator];
}

function fx_store(string $currency, string $rate, int $unit, string $day = '2026-03-16'): string
{
    $id = (string) Str::uuid();

    DB::table('fx_rates')->insert([
        'id' => $id, 'currency' => $currency, 'unit' => $unit, 'rate' => $rate,
        'quote_date' => $day, 'source' => 'mnb', 'fetched_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

it('a konverzió a pontos hányados legközelebbi egésze, ezer véletlen eseten', function () {
    mt_srand(20260918);

    $currencies = [
        'HUF' => new Currency('HUF', 0),
        'EUR' => new Currency('EUR', 2),
        'USD' => new Currency('USD', 2),
        'JPY' => new Currency('JPY', 0),
    ];

    for ($i = 0; $i < 1_000; $i++) {
        // Minden kör a saját napján. A táblán nincs delete jog — helyesen —, és
        // egy napra több jegyzést írva a legutolsó lekérés nyerne, ami itt
        // ugyanaz a befagyasztott pillanat volna.
        $day = Carbon::parse('2023-01-01')->addDays($i)->toDateString();

        // Tizedesek nulla és nyolc között: a tárolt skálát CHECK korlátozza, a
        // felső vég pedig az, ahol a szorzó elhagyja a 64 bites tartományt.
        $quotes = [];

        foreach (['EUR', 'USD', 'JPY'] as $code) {
            $decimals = mt_rand(0, 8);
            $whole = (string) mt_rand(1, 99_999);
            $rate = $decimals === 0
                ? $whole
                : $whole.'.'.str_pad((string) mt_rand(0, 10 ** $decimals - 1), $decimals, '0', STR_PAD_LEFT);

            $quotes[$code] = ['rate' => $rate, 'unit' => [1, 10, 100, 1_000][mt_rand(0, 3)]];
            fx_store($code, $rate, $quotes[$code]['unit'], $day);
        }

        $quotes['HUF'] = ['rate' => '1', 'unit' => 1];

        $codes = array_keys($currencies);
        $fromCode = $codes[mt_rand(0, 3)];
        $toCode = $codes[mt_rand(0, 3)];

        if ($fromCode === $toCode) {
            continue;
        }

        // Előjeles: a jóváírás ugyanezen az úton megy, és a kerekítés iránya
        // ott a nullától elfelé kell legyen, nem lefelé.
        $amount = mt_rand(0, 1) === 0 ? mt_rand(-50_000_000, -1) : mt_rand(0, 50_000_000);

        $conversion = app(Fx::class)->convert(
            Money::of($amount, $currencies[$fromCode]),
            $currencies[$toCode],
            $day,
        );

        $result = (string) $conversion->amount->amountMinor;

        [$numerator, $denominator] = fx_exact_ratio(
            $amount,
            $quotes[$fromCode],
            $quotes[$toCode],
            $currencies[$fromCode]->exponent,
            $currencies[$toCode]->exponent,
        );

        $residual = bcsub($numerator, bcmul($result, $denominator, 0), 0);
        $distance = bcmul(ltrim($residual, '-'), '2', 0);

        $context = "{$amount} {$fromCode}→{$toCode}, "
            ."{$quotes[$fromCode]['rate']}/{$quotes[$fromCode]['unit']} → "
            ."{$quotes[$toCode]['rate']}/{$quotes[$toCode]['unit']}";

        // A legközelebbi egész: ennél nagyobb eltérés csak köztes kerekítésből
        // vagy elveszett pontosságból jöhet.
        expect(bccomp($distance, $denominator, 0))->toBeLessThanOrEqual(0, "túl messze: {$context}");

        // Döntetlennél a nullától elfelé. A maradék előjele ilyenkor megegyezik
        // a hányadoséval, ha lefelé kerekítettünk — ezt zárjuk ki.
        if (bccomp($distance, $denominator, 0) === 0) {
            $awayFromZero = bccomp(ltrim($result, '-'), '0', 0) > 0;

            expect($awayFromZero)->toBeTrue("döntetlen a nulla felé kerekítve: {$context}");
        }
    }
});

it('a jóváírás bitre a számla tükre, ötszáz véletlen eseten', function () {
    // Az egyetlen kerekítés iránya a nullától elfelé van, tehát az összeg
    // előjelének megfordítása a NAGYSÁGOT nem változtathatja meg. Ha lefelé
    // kerekítenénk, a jóváírás egy fillérrel eltérne a számlától, és a
    // különbség egy egyeztetésben bukkanna fel megmagyarázhatatlanul.
    mt_srand(20260919);

    $eur = new Currency('EUR', 2);
    $huf = new Currency('HUF', 0);
    $usd = new Currency('USD', 2);

    fx_store('EUR', '402.37', 1);
    fx_store('USD', '370.1234', 1);

    $fx = app(Fx::class);

    for ($i = 0; $i < 500; $i++) {
        $amount = mt_rand(1, 90_000_000);

        foreach ([[$eur, $huf], [$eur, $usd], [$huf, $eur]] as [$from, $into]) {
            $positive = $fx->convert(Money::of($amount, $from), $into, '2026-03-16');
            $negative = $fx->convert(Money::of(-$amount, $from), $into, '2026-03-16');

            expect($negative->amount->amountMinor)->toBe(-$positive->amount->amountMinor);
        }
    }
});

it('a konverzió monoton — nagyobb összegből nem lesz kisebb', function () {
    mt_srand(20260920);

    fx_store('EUR', '402.37', 1);

    $eur = new Currency('EUR', 2);
    $huf = new Currency('HUF', 0);
    $fx = app(Fx::class);

    for ($i = 0; $i < 300; $i++) {
        $smaller = mt_rand(-10_000_000, 10_000_000);
        $larger = $smaller + mt_rand(0, 1_000_000);

        expect($fx->convert(Money::of($larger, $eur), $huf, '2026-03-16')->amount->amountMinor)
            ->toBeGreaterThanOrEqual($fx->convert(Money::of($smaller, $eur), $huf, '2026-03-16')->amount->amountMinor);
    }
});

it('a tartományon kívüli eredmény HIBA, nem körbefordulás', function () {
    // Egy 64 biten kívülre eső eredmény némán floattá válna, és egy float
    // összeg az az egy dolog, amit ez a mag meg akar akadályozni.
    fx_store('EUR', '99999.99999999', 1);

    expect(fn () => app(Fx::class)->convert(
        Money::of(PHP_INT_MAX - 1, new Currency('EUR', 2)),
        new Currency('HUF', 0),
        '2026-03-16',
    ))->toThrow(AmountOutOfRange::class);
});

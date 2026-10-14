<?php

declare(strict_types=1);

use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\AmountOutOfRange;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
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
    $this->context->bind($this->tenant->id, Mode::Test);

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
    // A bcmath saját decimális kezelésével, nem a `scaled()` sztring-darabolásának
    // megismétlésével: ha ott egy elemzési hiba van, itt nem jelenhet meg
    // ugyanúgy. A skála 40, a bemenetek legfeljebb 8 tizedesűek, tehát minden
    // szorzat pontos; a végén mindkét oldal ugyanazzal a hatvánnyal egésszé
    // szorozva marad az egzakt hányados.
    $scale = 40;
    $shift = bcpow('10', (string) $scale, 0);

    $numerator = bcmul((string) $amount, $from['rate'], $scale);
    $numerator = bcmul($numerator, (string) $to['unit'], $scale);
    $numerator = bcmul($numerator, bcpow('10', (string) $toExponent, 0), $scale);

    $denominator = bcmul($to['rate'], (string) $from['unit'], $scale);
    $denominator = bcmul($denominator, bcpow('10', (string) $fromExponent, 0), $scale);

    return [bcmul($numerator, $shift, 0), bcmul($denominator, $shift, 0)];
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

            // A CHECK 12 egész és 8 tizedes jegyet enged, és az EGÉSZ
            // tartományt be kell járni. Az 1-nél kisebb árfolyam nem
            // különlegesség: ott az osztó nagyobb a számlálónál, az összeg
            // nullára kerekedhet, és a túlcsordulás profilja fordított. A
            // 12 jegyű felső vég pedig az, ahol a szorzó elhagyja a 64 bitet.
            // A nulla egész saját ága, nem a véletlen mellékterméke: a
            // korábbi alakban háromezerből kilencven eset esett ide, ami
            // nagyjából annyi, mint a semmi.
            $wholeDigits = [0, 0, 1, 2, 3, 5, 9, 12][mt_rand(0, 7)];
            $whole = $wholeDigits === 0
                ? '0'
                : (string) mt_rand(0, 10 ** $wholeDigits - 1);

            // Nulla egész csak tizedessel érvényes: a CHECK a csupa nullát
            // kizárja, és egy nulla árfolyam a szorzó oldalán néma 0 Ft.
            if ($whole === '0' && $decimals === 0) {
                $decimals = mt_rand(1, 8);
            }

            $rate = $decimals === 0
                ? $whole
                : $whole.'.'.str_pad((string) mt_rand(0, 10 ** $decimals - 1), $decimals, '0', STR_PAD_LEFT);

            if (preg_match('/^0+(\.0+)?$/', $rate) === 1) {
                $rate = substr($rate, 0, -1).'1';
            }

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
        $amount = mt_rand(0, 1) === 0 ? mt_rand(-500_000, -1) : mt_rand(0, 500_000);

        try {
            $conversion = app(Fx::class)->convert(
                Money::of($amount, $currencies[$fromCode]),
                $currencies[$toCode],
                $day,
            );
        } catch (AmountOutOfRange) {
            // A tartomány két vége egymás mellé is kerülhet: egy 12 jegyű
            // árfolyam osztva egy 0,00000001-essel olyan eredményt ad, ami
            // nem fér 64 bitbe. Ez a HELYES válasz — külön, determinista
            // teszt méri —, itt nincs mit a kerekítésről állítani.
            continue;
        }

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

        // Döntetlennél a nullától ELFELÉ. Őr, nem fedezet: véletlen
        // árfolyamoknál a döntetlen elhanyagolható valószínűségű, a fedezetet
        // a szándékosan előállított eset adja alább. Az előző állítás ezt
        // magától nem dönti el:
        // döntetlennél a távolság definíció szerint pontosan D, akármelyik
        // irányba kerekítettünk. Amiben a két irány különbözik, az a maradék
        // ELŐJELE — a nullától elfelé kerekítve a maradék a számlálóval
        // ellentétes irányba mutat.
        if (bccomp($distance, $denominator, 0) === 0) {
            expect(bccomp($residual, '0', 0))
                ->toBe(-bccomp($numerator, '0', 0), "döntetlen a nulla felé kerekítve: {$context}");
        }
    }
});

it('a DÖNTETLEN a nullától elfelé kerekít — szándékosan előállítva', function () {
    // A véletlen generátor döntetlent gyakorlatilag sosem ad: nyolc tizedesű
    // árfolyamoknál a pontos hányados fél értékre esése elhanyagolható
    // valószínűségű. A fenti ciklus döntetlen-ága ezért ŐR, nem fedezet — a
    // fedezet ez a teszt.
    //
    // A konstrukció: EUR 1,00 és USD 2,00 mellett a szorzó 1 000 000, az osztó
    // 2 000 000, tehát a hányados pontosan az összeg fele. Páratlan összegre ez
    // mindig fél érték.
    fx_store('EUR', '1.00', 1);
    fx_store('USD', '2.00', 1);

    $eur = new Currency('EUR', 2);
    $usd = new Currency('USD', 2);
    $fx = app(Fx::class);

    foreach ([1, 3, 5, 7, 99, 12_345, 999_999] as $odd) {
        $expected = intdiv($odd + 1, 2);

        expect($fx->convert(Money::of($odd, $eur), $usd, '2026-03-16')->amount->amountMinor)
            ->toBe($expected, "döntetlen {$odd} pozitív oldalon")
            // A nullától elfelé, tehát a jóváírás a számla tükre. Fél lefelé
            // kerekítve a két oldal egy centtel eltérne, és a különbség egy
            // egyeztetésben bukkanna fel megmagyarázhatatlanul.
            ->and($fx->convert(Money::of(-$odd, $eur), $usd, '2026-03-16')->amount->amountMinor)
            ->toBe(-$expected, "döntetlen {$odd} negatív oldalon");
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

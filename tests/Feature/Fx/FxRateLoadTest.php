<?php

declare(strict_types=1);

use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\Contracts\FxRates;
use App\Modules\Fx\Domain\FxRateTooOld;
use App\Modules\Fx\Domain\FxSourceUnavailable;
use App\Modules\Fx\Domain\FxSourceUnreadable;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A napi betöltés. Az idempotencia itt nem kényelmi kérdés: a parancs
 * újrapróbál, és egy nem idempotens betöltés minden újrapróbálásnál egy újabb
 * sort hagyna ugyanarra a napra — onnantól pedig „melyik az igazi" kérdés
 * lenne, amire nincs válasz.
 */
beforeEach(function () {
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);
    config()->set('ventpay.fx.mnb.endpoint', 'https://mnb.example/arfolyamok.asmx');

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id);

    Carbon::setTestNow(Carbon::parse('2026-03-16T11:15:00', 'Europe/Budapest'));
});

afterEach(fn () => Carbon::setTestNow());

function mnb_day(): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/mnb/rates.xml'));
}

it('ugyanarra a napra és devizára EGY sort hagy, hányszor is fut', function () {
    Http::fake(['mnb.example/*' => Http::response(mnb_day())]);

    $rates = app(FxRates::class);

    expect($rates->load('2026-03-16'))->toBe(2);

    // Másodszorra nulla ÚJ sor — és összesen is kettő.
    expect($rates->load('2026-03-16'))->toBe(0)
        ->and(DB::table('fx_rates')->count())->toBe(2);
});

it('a nem jegyzett devizán átlép, nem hasal el rajta', function () {
    // A regiszter azt tartja, amiben árazni tudunk; a forrás azt, amit jegyez.
    // A kettő eltérhet, és ez nem hiba.
    Http::fake(['mnb.example/*' => Http::response(mnb_day())]);

    app(FxRates::class)->load('2026-03-16');

    expect(DB::table('fx_rates')->pluck('currency')->all())->toEqualCanonicalizing(['EUR', 'JPY']);
});

it('a könyvelési devizára nem tárol jegyzést', function () {
    // Egy 1.0-s HUF sor azt tenné igazzá, hogy „van árfolyamunk" egy olyan
    // konverzióra, ami sosem néz árfolyamot.
    Http::fake(['mnb.example/*' => Http::response(mnb_day())]);

    app(FxRates::class)->load('2026-03-16');

    expect(DB::table('fx_rates')->where('currency', 'HUF')->count())->toBe(0);
});

it('a parancs újrapróbál, és a végén nem tesz úgy, mintha sikerült volna', function () {
    Log::spy();
    Http::fake(['mnb.example/*' => Http::response('', 503)]);

    $this->artisan('ventpay:load-fx-rates', ['--date' => '2026-03-16', '--attempts' => 2])->assertFailed();

    expect(DB::table('fx_rates')->count())->toBe(0);

    Log::shouldHaveReceived('error');
});

it('a sikeres futás tárol, és nulla kilépési kóddal zár', function () {
    Http::fake(['mnb.example/*' => Http::response(mnb_day())]);

    $this->artisan('ventpay:load-fx-rates', ['--date' => '2026-03-16'])->assertSuccessful();

    expect(DB::table('fx_rates')->count())->toBe(2);
});

it('dátum nélkül a MAI napot kéri, a PUBLIKÁLÓ naptára szerint', function () {
    // Nem a bérlőé: az árfolyam a jegyző jegybank napja szerint egy nap ténye,
    // és egy lisszaboni bérlő nem kér másik napot ugyanattól a forrástól.
    Tenant::create(['slug' => 'lisbon', 'name' => 'Lisbon', 'timezone' => 'Europe/Lisbon']);

    Http::fake(['mnb.example/*' => Http::response(mnb_day())]);

    $this->artisan('ventpay:load-fx-rates')->assertSuccessful();

    expect(DB::table('fx_rates')->value('quote_date'))->toContain('2026-03-16');
});

it('a szabálytalan dátumot elutasítja, nem küld kérést', function () {
    Http::preventStrayRequests();

    $this->artisan('ventpay:load-fx-rates', ['--date' => 'tegnap'])->assertFailed();
});

it('bérlő nélkül nem hibázik, csak nem csinál semmit', function () {
    // A bérlő csak azért kell, mert a tábla az alkalmazás kapcsolatán át
    // olvasódik; maguk a sorok senkié. Nulla bérlőnél nincs mit konvertálni.
    //
    // A könyvtár kicserélve, nem a sor törölve: a bérlőt az alkalmazás-role
    // nem törölheti — helyesen —, és a teszt az ÁGAT méri, nem a jogosultságot.
    app()->instance(TenantDirectory::class, new class implements TenantDirectory
    {
        public function all(): array
        {
            return [];
        }
    });

    Http::preventStrayRequests();

    $this->artisan('ventpay:load-fx-rates', ['--date' => '2026-03-16'])->assertSuccessful();
});

it('a NULL driver kitalált árfolyamait nem írja a táblába', function () {
    // Ez a packet tézise, adatbázis-oldalról nézve. A `NullFxProvider` kerek
    // számokat ad (EUR 400,00), és az `fx_rates` az a hely, ahol egy kitalált
    // szám bizonylatra kerülő ténnyé válik. Az alapértelmezett éles konfiguráció
    // `FX_PROVIDER=null`, az ütemezés pedig feltétel nélkül fut: a betöltésnek
    // magának kell megtagadnia, nem a kapcsolónak.
    config()->set('ventpay.fx.provider', 'null');
    config()->set('ventpay.live.fx', false);

    Http::preventStrayRequests();

    expect(app(FxRates::class)->load('2026-03-16'))->toBe(0)
        ->and(DB::table('fx_rates')->count())->toBe(0);
});

it('a NULL driveres parancs sem ír sort, és ezt ki is mondja', function () {
    config()->set('ventpay.fx.provider', 'null');
    config()->set('ventpay.live.fx', false);

    Http::preventStrayRequests();

    $this->artisan('ventpay:load-fx-rates', ['--date' => '2026-03-16'])
        ->expectsOutputToContain('No exchange rate source is configured')
        ->assertSuccessful();

    expect(DB::table('fx_rates')->count())->toBe(0);
});

it('egy MÁS forrás sorát nem olvassa fel konverzióhoz', function () {
    // Ha valaha egy null driveres futás, egy migráció vagy egy másik adapter
    // hagyott sort a táblában, az nem versenyezhet a beállított forráséval — és
    // nem is oldható fel véletlenszerűen egy azonos napon.
    DB::table('fx_rates')->insert([
        'id' => (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => '400.00',
        'quote_date' => '2026-03-16', 'source' => 'null', 'fetched_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(app(FxRates::class)->applicableOn('EUR', '2026-03-16'))->toBeNull();
});

it('a publikáló HELYESBÍTÉSÉT eltárolja, és onnantól azt használja', function () {
    // A táblán nincs update jog, és jól nincs: a helyesbítés új sor. Ha a kulcs
    // ezt megakadályozná, ventPay örökre a rosszat használná — riadó nélkül,
    // mert a második futás „0 jegyzés tárolva"-t írna ki és sikerrel zárna.
    // Egy fake, egy megosztott állapoton: a második `Http::fake` regisztráció
    // sosem futna le, mert a hívások gyűlnek és az ELSŐ illeszkedő minta nyer.
    $day = new ArrayObject(['body' => mnb_day()]);
    Http::fake(fn () => Http::response($day['body']));

    expect(app(FxRates::class)->load('2026-03-16'))->toBe(2);

    Carbon::setTestNow(Carbon::parse('2026-03-16T16:00:00', 'Europe/Budapest'));
    $day['body'] = str_replace('402,37', '402,41', mnb_day());

    expect(app(FxRates::class)->load('2026-03-16'))->toBe(1)
        ->and(DB::table('fx_rates')->where('currency', 'EUR')->count())->toBe(2)
        ->and(app(FxRates::class)->applicableOn('EUR', '2026-03-16')?->rate)->toBe('402.41');
});

it('egy olvashatatlan jegyzés nem viszi magával a nap többi devizáját', function () {
    // Egy rossz deviza a forrás oldalán különben MINDEN deviza betöltését
    // megakadályozná, minden nap — és a küszöb közben az összesen ketyeg.
    Http::fake(['mnb.example/*' => Http::response(str_replace('unit="100"', 'unit=""', mnb_day()))]);

    expect(fn () => app(FxRates::class)->load('2026-03-16'))->toThrow(FxSourceUnreadable::class);

    // Amit el lehetett tárolni, az eltárolódott.
    expect(DB::table('fx_rates')->pluck('currency')->all())->toBe(['EUR']);
});

it('az olvashatatlan jegyzés miatt a parancs elhasal, és megnevezi a devizát', function () {
    Log::spy();
    Http::fake(['mnb.example/*' => Http::response(str_replace('unit="100"', 'unit=""', mnb_day()))]);

    $this->artisan('ventpay:load-fx-rates', ['--date' => '2026-03-16', '--attempts' => 1])->assertFailed();

    Log::shouldHaveReceived('error')->withArgs(
        fn (string $message, array $context): bool => str_contains((string) ($context['currencies'] ?? ''), 'JPY')
    );
});

it('az elérhetetlen forrásra nem próbálja végig a devizákat', function () {
    // Egy 503 nem devizánkénti probléma: hat kérés hat ugyanolyan válaszért,
    // háromszor újrapróbálva, tizennyolc kérés egy leállt szolgáltatásnak.
    Http::fake(['mnb.example/*' => Http::response('', 503)]);

    expect(fn () => app(FxRates::class)->load('2026-03-16'))->toThrow(FxSourceUnavailable::class);

    Http::assertSentCount(1);
});

it('amit a betöltő ír, azt a konverter olvassa — végponttól végpontig', function () {
    // A konverziós tesztek nyers inserttel töltenek, és az elrejtette, hogy a
    // betöltő és az olvasó ugyanabban a forrásban egyezik-e. Ez az egy teszt a
    // valódi úton megy végig: fake HTTP → adapter → tábla → konverzió.
    Http::fake(['mnb.example/*' => Http::response(mnb_day())]);

    app(FxRates::class)->load('2026-03-16');

    $conversion = app(Fx::class)->convert(
        Money::of(10_000, new Currency('EUR', 2)),
        new Currency('HUF', 0),
        '2026-03-16',
    );

    // 100,00 € × 402,37 = 40 237 Ft — a tizedesVESSZŐS jegyzésből, floaton át
    // 40 200 lenne.
    expect($conversion->amount->amountMinor)->toBe(40_237)
        ->and($conversion->rateIds())->toHaveCount(1)
        ->and($conversion->rates[0]->rate)->toBe('402.37')
        ->and(DB::table('fx_rates')->where('id', $conversion->rateIds()[0])->exists())->toBeTrue();
});

it('a NULL driveres futás után a konverzió MEGTAGADJA, nem talál ki árfolyamot', function () {
    // A lánc másik vége: forrás nélkül nincs sor, sor nélkül nincs konverzió.
    // Ez a helyes kudarc — egy visszautasítás, amire valakinek válaszolnia kell,
    // jobb egy 400,00-s árfolyamon kiállított számlánál.
    config()->set('ventpay.fx.provider', 'null');
    config()->set('ventpay.live.fx', false);

    Http::preventStrayRequests();

    app(FxRates::class)->load('2026-03-16');

    expect(fn () => app(Fx::class)->convert(
        Money::of(10_000, new Currency('EUR', 2)),
        new Currency('HUF', 0),
        '2026-03-16',
    ))->toThrow(FxRateTooOld::class);
});

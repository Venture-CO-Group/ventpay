<?php

declare(strict_types=1);

use App\Console\Commands\VentpayLoadFxRatesCommand;
use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\Contracts\FxProvider;
use App\Modules\Fx\Domain\Contracts\FxRates;
use App\Modules\Fx\Domain\FxQuote;
use App\Modules\Fx\Domain\FxRateTooOld;
use App\Modules\Fx\Domain\FxSourceUnavailable;
use App\Modules\Fx\Domain\FxSourceUnreadable;
use App\Modules\Fx\Domain\UnknownFxCurrency;
use App\Modules\Fx\Infrastructure\MnbRateProvider;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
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
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    Carbon::setTestNow(Carbon::parse('2026-03-16T11:15:00', 'Europe/Budapest'));

    // A parancs visszalépése valódi alvás, és fake nélkül a CI-ben is az:
    // három próbálkozás hat másodperc a teszt közben. Fake-elve gyorsabb, és
    // mellesleg mérhető is lesz — ma semmi nem méri, hogy visszalép-e.
    Sleep::fake();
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

    // Két próbálkozás, egy visszalépés közöttük — és az UTOLSÓ után nincs, mert
    // az már csak a parancs kilépését késleltetné.
    Sleep::assertSleptTimes(1);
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

it('a VISSZAVONT helyesbítés után újra az eredeti jegyzés áll', function () {
    // A→B→A. A közzétett értékre kulcsolva a harmadik megfigyelés a SAJÁT első
    // sorával ütközött volna, a betöltő „már megvan"-ként lenyelte volna, és a
    // visszavont B maradt volna érvényben — örökre, riadó nélkül. Ugyanaz a
    // néma rossz árfolyam, amit a kulcs kibővítése zárni akart, csak szűkebb
    // kiváltóval.
    $day = new ArrayObject(['body' => mnb_day()]);
    Http::fake(fn () => Http::response($day['body']));

    $rates = app(FxRates::class);

    expect($rates->load('2026-03-16'))->toBe(2);

    $day['body'] = str_replace('402,37', '402,41', mnb_day());
    expect($rates->load('2026-03-16'))->toBe(1)
        ->and($rates->applicableOn('EUR', '2026-03-16')?->rate)->toBe('402.41');

    // A publikáló visszavonja: újra az eredeti szám.
    $day['body'] = mnb_day();
    expect($rates->load('2026-03-16'))->toBe(1)
        ->and($rates->applicableOn('EUR', '2026-03-16')?->rate)->toBe('402.37')
        ->and(DB::table('fx_rates')->where('currency', 'EUR')->count())->toBe(3);
});

it('a később ÍRÓ, de korábban KÉRDEZŐ betöltés nem üti ki a helyesbítést', function () {
    // Két átfedő futás: egy kézi visszatöltés az ütemezett mellett. A lassabb
    // korábban kérdezte a forrást (még a régi számot kapta), de később ír sort.
    // A sor beérkezése szerint rendezve a FELÜLÍRT jegyzés nyerne a helyesbítés
    // felett — tartósan, mert a táblán nincs update jog, és egy visszavont
    // helyesbítésnél soha nem jön újabb publikálás, ami helyrerakná.
    //
    // A `sequence` ezt nem tudja megoldani: azt a beszúrás osztja, tehát épp a
    // rosszat teszi legfelülre. A lekérés pillanata dönti el.
    $slow = Carbon::parse('2026-03-16T11:15:00Z');
    $fast = Carbon::parse('2026-03-16T11:20:00Z');

    $quotes = new ArrayObject([]);

    app()->bind(MnbRateProvider::class, fn () => new class($quotes) implements FxProvider
    {
        public function __construct(private ArrayObject $quotes) {}

        public function quote(string $currency, string $quoteDate): FxQuote
        {
            [$rate, $observedAt] = $this->quotes[$currency] ?? throw UnknownFxCurrency::of($currency);

            return new FxQuote($currency, 1, $rate, $quoteDate, 'mnb', $observedAt);
        }
    });

    // A gyors futás beír: ez a HELYESBÍTÉS.
    $quotes['EUR'] = ['402.41', $fast];
    expect(app(FxRates::class)->load('2026-03-16'))->toBe(1);

    // A lassú futás csak most ér ide — a RÉGI számmal, amit korábban kérdezett.
    $quotes['EUR'] = ['402.37', $slow];
    app(FxRates::class)->load('2026-03-16');

    expect(app(FxRates::class)->applicableOn('EUR', '2026-03-16')?->rate)->toBe('402.41');
});

it('a MIKROSZEKUNDUM is számít: egy másodpercen belül is a későbbi lekérés nyer', function () {
    // A kapcsolat dátumformátuma `Y-m-d H:i:s`-nél megáll, tehát Carbonként
    // kötve két töredék másodperccel eltérő lekérés a DB-ben azonos idő lenne,
    // és a `sequence` döntene — ami itt épp a rosszat választaná, mert a
    // KÉSŐBBI lekérés íródik be ELŐBB.
    // Ugyanaz a másodperc MÁSODPERCRE KEREKÍTVE is: .100000 és .400000 egyaránt
    // 11:15:00. Az eredeti .900000 felfelé kerekedett a következő másodpercre,
    // tehát a teszt akkor is átment volna, ha az oszlop nem tárol
    // mikroszekundumot — vagyis nem azt mérte, amit a neve állít.
    $early = Carbon::parse('2026-03-16T11:15:00.100000Z');
    $late = Carbon::parse('2026-03-16T11:15:00.400000Z');

    $quotes = new ArrayObject([]);

    app()->bind(MnbRateProvider::class, fn () => new class($quotes) implements FxProvider
    {
        public function __construct(private ArrayObject $quotes) {}

        public function quote(string $currency, string $quoteDate): FxQuote
        {
            [$rate, $observedAt] = $this->quotes[$currency] ?? throw UnknownFxCurrency::of($currency);

            return new FxQuote($currency, 1, $rate, $quoteDate, 'mnb', $observedAt);
        }
    });

    $quotes['EUR'] = ['402.41', $late];
    app(FxRates::class)->load('2026-03-16');

    $quotes['EUR'] = ['402.37', $early];
    app(FxRates::class)->load('2026-03-16');

    expect(app(FxRates::class)->applicableOn('EUR', '2026-03-16')?->rate)->toBe('402.41');
});

it('azonos másodpercben írt megfigyelések közül a SORSZÁM dönt, nem az óra', function () {
    // A `fetched_at` mikroszekundumát a kapcsolat dátumformátuma elveszi, tehát
    // két egy másodpercen belüli megfigyelés azon döntetlen — és a döntetlent
    // egy véletlen UUID oldaná fel. Egy helyesbítés és a helyesbített szám
    // között sorsolással.
    //
    // A két id szándékosan úgy van választva, hogy az `id desc` a RÉGEBBIT
    // hozná: ha a rendezés valaha visszaesik rá, ez a teszt megbukik, nem
    // pedig kétszer háromból átmegy.
    $fields = [
        'currency' => 'EUR', 'unit' => 1, 'quote_date' => '2026-03-16', 'source' => 'mnb',
        'fetched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ];

    DB::table('fx_rates')->insert(['id' => 'ffffffff-ffff-4fff-8fff-ffffffffffff', 'rate' => '402.37'] + $fields);
    DB::table('fx_rates')->insert(['id' => '00000000-0000-4000-8000-000000000000', 'rate' => '402.41'] + $fields);

    expect(app(FxRates::class)->applicableOn('EUR', '2026-03-16')?->rate)->toBe('402.41');
});

it('a változatlan jegyzés nem hagy új sort, hányszor is fut', function () {
    // A visszavonás kezeléséhez az összehasonlítás egyoldalú lett: a LEGUTOLSÓ
    // megfigyeléshez mérünk, nem a tábla egészéhez. Az idempotencia ettől nem
    // sérülhet — különben a napi job minden futásnál új sort hagyna, és a
    // „melyik az igazi" kérdésre megint nem lenne válasz.
    Http::fake(['mnb.example/*' => Http::response(mnb_day())]);

    $rates = app(FxRates::class);

    expect($rates->load('2026-03-16'))->toBe(2)
        ->and($rates->load('2026-03-16'))->toBe(0)
        ->and($rates->load('2026-03-16'))->toBe(0)
        ->and(DB::table('fx_rates')->count())->toBe(2);
});

it('a séma által elutasított jegyzés sem viszi magával a nap többi devizáját', function () {
    // Az adapter alakszabályai lazábbak a sémáénál: a `rate()` regexe korlátlan
    // tizedest enged, a CHECK nyolcat. Egy ilyen jegyzés SQLSTATE 23514-et ad,
    // ami NEM UniqueConstraintViolationException — elkapatlanul kirobbanna a
    // ciklusból, és a regiszterben utána következő devizák be sem töltődnének.
    Http::fake(['mnb.example/*' => Http::response(
        str_replace('402,37', '402,123456789', mnb_day())
    )]);

    expect(fn () => app(FxRates::class)->load('2026-03-16'))->toThrow(FxSourceUnreadable::class);

    // A jen bement, pedig az euró sora előtte bukott el.
    expect(DB::table('fx_rates')->pluck('currency')->all())->toBe(['JPY']);
});

it('a válasz devizája és napja is ellenőrzött, nem csak a forrás neve', function () {
    // Egy rossz deviza alatt bejegyzett árfolyam közvetlenül számlaösszeg: az
    // olvasó boldogan felolvassa. A nap ugyanígy.
    app()->bind(MnbRateProvider::class, fn () => new class implements FxProvider
    {
        public function quote(string $currency, string $quoteDate): FxQuote
        {
            return new FxQuote('CHF', 1, '402.37', $quoteDate, 'mnb', Carbon::now());
        }
    });

    expect(fn () => app(FxRates::class)->load('2026-03-16'))->toThrow(LogicException::class);

    expect(DB::table('fx_rates')->count())->toBe(0);
});

it('az adapter nem írhat más forrás neve alatt, mint amiként regisztrálva van', function () {
    // A drivernév az, ami az oszlopba kerül, és az olvasó arra szűr. Egy
    // adapter, amit az egyik néven regisztrálnak és a másikként válaszol, olyan
    // jegyzéseket írna, amiket soha senki nem olvas — némán.
    app()->bind(MnbRateProvider::class, fn () => new class implements FxProvider
    {
        public function quote(string $currency, string $quoteDate): FxQuote
        {
            return new FxQuote($currency, 1, '402.37', $quoteDate, 'valami-mas', Carbon::now());
        }
    });

    expect(fn () => app(FxRates::class)->load('2026-03-16'))->toThrow(LogicException::class);

    expect(DB::table('fx_rates')->count())->toBe(0);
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

it('a teljesen jegyzés nélküli nap hangos, nem néma siker', function () {
    // Munkanapon. Egy megváltozott dátumformátum a forrás oldalán PONTOSAN így
    // néz ki, és az a változat három nappal később konverzió-megtagadásként
    // derül ki, nulla nyommal bármelyik logban. (Hétvégén ugyanez az igazság és
    // nem hír — azt a lentebbi teszt méri.)
    Log::spy();

    Http::fake(['mnb.example/*' => Http::response(str_replace('2026-03-16', '2026-03-20', mnb_day()))]);

    expect(app(FxRates::class)->load('2026-03-16'))->toBe(0);

    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $message): bool => str_contains($message, 'quoted nothing at all')
    );
});

it('az infrastruktúra hibáját NEM könyveli el olvashatatlan jegyzésként', function () {
    // A jogosultsághiány, a kapcsolatvesztés és a deadlock mind QueryException.
    // Devizánként elnyelve a parancs azt logolná, hogy a JEGYZÉSEKET nem
    // lehetett olvasni — miközben a forrás hibátlanul válaszolt —, és az
    // ügyeletet a rossz irányba küldené.
    Http::fake(['mnb.example/*' => Http::response(mnb_day())]);

    $role = (string) config('ventpay.tenancy.app_role');
    $owner = DB::connection('pgsql_owner');

    $owner->statement("revoke insert on fx_rates from {$role}");

    try {
        // 42501, nem 23xxx: a séma nem a JEGYZÉST utasította el, hanem az
        // írást magát. Ennek tovább kell dobódnia.
        expect(fn () => app(FxRates::class)->load('2026-03-16'))
            ->toThrow(QueryException::class, 'permission denied');
    } finally {
        $owner->statement("grant insert on fx_rates to {$role}");
    }
});

it('a lekérés pillanata MIKROSZEKUNDUMMAL tárolódik, nem másodpercre kerekítve', function () {
    // A Laravel alapértelmezett timestamp-precizitása NULLA, és a Postgres a
    // `timestamptz(0)`-ba íráskor a legközelebbi másodpercre KEREKÍT. Ezen az
    // egy oszlopon múlik, melyik jegyzés áll egy napra; a séma és a kód
    // egymástól külön fájlban él, tehát ezt ki kell mondani.
    /** @var object{datetime_precision: int|string}|null $column */
    $column = DB::selectOne(
        "select datetime_precision from information_schema.columns
         where table_name = 'fx_rates' and column_name = 'fetched_at'"
    );

    expect((int) $column?->datetime_precision)->toBe(6);

    // És a tárolt érték is megőrzi.
    DB::table('fx_rates')->insert([
        'id' => (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => '402.37',
        'quote_date' => '2026-03-16', 'source' => 'mnb',
        'fetched_at' => '2026-03-16 11:15:00.123456+00',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect((string) DB::table('fx_rates')->value('fetched_at'))->toContain('.123456');
});

it('a hétvégi üres nap NEM ír figyelmeztetést', function () {
    // Az MNB szombaton-vasárnap semmit nem jegyez. Benne hagyva ez évi
    // száznégy hamis riadó lenne, és pont abban tűnne el az az egy, ami
    // számít — egy megváltozott dátumformátum a forrás oldalán.
    Log::spy();

    // A válasz a péntek jegyzéseit hozza; szombatra egyik deviza sincs benne.
    Http::fake(['mnb.example/*' => Http::response(mnb_day())]);

    // 2026-03-21 szombat.
    expect(app(FxRates::class)->load('2026-03-21'))->toBe(0);

    Log::shouldNotHaveReceived('warning');
});

it('az ütemezés a PUBLIKÁLÓ zónájában fut, a parancs saját konstansa szerint', function () {
    // A kettő két külön fájlban él, és külön-külön mindkettő értelmesnek látszik.
    // Együtt viszont az a szabály, hogy a lekérés a jegybank közzététele UTÁN
    // essen: az ütemezés zónáját Európán kívülre állítva a 11:15 helyi idő már a
    // közzététel elé kerülne, és minden futás üresen térne vissza — három nap
    // múlva pedig minden devizás konverzió megtagadna.
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => $event->description === 'ventpay:load-fx-rates');

    expect($events)->toHaveCount(1);

    $reflection = new ReflectionClass(VentpayLoadFxRatesCommand::class);

    expect($events->first()->timezone)->toBe($reflection->getConstant('PUBLISHER_TIMEZONE'));
});

function previous_day_rate(string $currency, string $rate, int $unit = 1): void
{
    DB::table('fx_rates')->insert([
        'id' => (string) Str::uuid(), 'currency' => $currency, 'unit' => $unit, 'rate' => $rate,
        'quote_date' => '2026-03-13', 'source' => 'mnb', 'fetched_at' => '2026-03-13 11:15:00+00',
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('a lépésőr: a túl nagyot ugró jegyzést nem tárolja, és hangosan bukik (#5)', function () {
    // 300 → 402,37 Ft/EUR: +34%. Inkább sérült válasz, mint piac — az MNB csak
    // titkosítatlan HTTP-n válaszol.
    previous_day_rate('EUR', '300.00');
    previous_day_rate('JPY', '249.10', unit: 100);
    Http::fake(['mnb.example/*' => Http::response(mnb_day())]);
    Log::spy();

    expect(fn () => app(FxRates::class)->load('2026-03-16'))->toThrow(FxSourceUnreadable::class);

    expect(DB::table('fx_rates')->where('quote_date', '2026-03-16')->pluck('currency')->all())->toBe(['JPY']);
    Log::shouldHaveReceived('error')->withArgs(fn (string $m, array $c): bool => str_contains($m, 'beyond the daily guard') && $c['currency'] === 'EUR')->once();
});

it('a lépésőrön belüli mozgást és az első jegyzést tárolja', function () {
    // EUR 400,00 → 402,37: +0,59%, belül. JPY-nak nincs előző napja: nincs
    // mihez képest ugrani.
    previous_day_rate('EUR', '400.00');
    Http::fake(['mnb.example/*' => Http::response(mnb_day())]);

    expect(app(FxRates::class)->load('2026-03-16'))->toBe(2);
});

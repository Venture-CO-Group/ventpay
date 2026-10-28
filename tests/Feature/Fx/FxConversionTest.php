<?php

declare(strict_types=1);

use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\Contracts\FxRates;
use App\Modules\Fx\Domain\FxRateTooOld;
use App\Modules\Fx\Domain\StoredRate;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Specifikáció 7. A packet két tiltása: **árfolyamot becsülni vagy
 * interpolálni** tilos, és **konverziót rate_id rögzítése nélkül** elvégezni
 * tilos. Minden alábbi állítás e kettő valamelyikét méri.
 */
beforeEach(function () {
    // A beállított forrás, mert a konverter csak attól olvas: egy másik adapter
    // — vagy a kitalált árfolyamokat adó null driver — sora nem hivatkozható
    // jegyzés. A `store_rate()` ugyanezt a forrást írja.
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    Carbon::setTestNow(Carbon::parse('2026-03-16T09:00:00Z'));

    $this->huf = new Currency('HUF', 0);
    $this->eur = new Currency('EUR', 2);
    $this->usd = new Currency('USD', 2);
    $this->jpy = new Currency('JPY', 0);
});

afterEach(fn () => Carbon::setTestNow());

function store_rate(string $currency, string $rate, string $date, int $unit = 1): string
{
    $id = (string) Str::uuid();

    DB::table('fx_rates')->insert([
        'id' => $id,
        'currency' => $currency,
        'unit' => $unit,
        'rate' => $rate,
        'quote_date' => $date,
        'source' => 'mnb',
        'fetched_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

it('a HUF→HUF konverzió no-op, és nem néz árfolyamot', function () {
    // Nincs egyetlen jegyzés sem a táblában: ha a konverzió bármit keresne,
    // elhasalna. Egy „mindig szorozz eggyel" út is hazugság lenne — a
    // válaszban rate_id lenne egy jegyzésre, amit nem használtunk.
    $conversion = app(Fx::class)->convert(Money::of(31_000, $this->huf), $this->huf, '2026-03-16');

    expect($conversion->amount->amountMinor)->toBe(31_000)
        ->and($conversion->amount->currency->code)->toBe('HUF')
        ->and($conversion->rates)->toBe([])
        ->and($conversion->quoteDate())->toBeNull()
        ->and($conversion->stale)->toBeFalse();
});

it('a devizás összeget a nap jegyzésével forintosítja, és a rate_id-t visszaadja', function () {
    $rateId = store_rate('EUR', '400.000000', '2026-03-16');

    $conversion = app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->huf, '2026-03-16');

    // 79,00 € × 400 = 31 600 Ft. A HUF kitevője 0, tehát a minor unit forint.
    // A könyvelési deviza a pivot: nincs sora, és nem is hivatkozható — egy id,
    // ami semmire nem oldódik fel, rosszabb a hiánynál.
    expect($conversion->amount->amountMinor)->toBe(31_600)
        ->and($conversion->amount->currency->code)->toBe('HUF')
        ->and($conversion->rateIds())->toBe([$rateId])
        ->and($conversion->rates[0]->rate)->toBe('400.000000')
        ->and($conversion->rates[0]->unit)->toBe(1)
        ->and($conversion->quoteDate())->toBe('2026-03-16')
        ->and($conversion->stale)->toBeFalse();
});

it('visszafelé is konvertál, ugyanazzal a jegyzéssel', function () {
    $rateId = store_rate('EUR', '400.000000', '2026-03-16');

    $conversion = app(Fx::class)->convert(Money::of(31_600, $this->huf), $this->eur, '2026-03-16');

    expect($conversion->amount->amountMinor)->toBe(7_900)
        ->and($conversion->rateIds())->toBe([$rateId]);
});

it('az EGYSÉGSZORZÓT tiszteletben tartja — nem feltételezi az 1-et', function () {
    // A jegyzés forint per SZÁZ jen. Egyet feltételezve az összeg százszoros,
    // és a kódban ez semminek látszik.
    $rateId = store_rate('JPY', '250.000000', '2026-03-16', unit: 100);

    $conversion = app(Fx::class)->convert(Money::of(10_000, $this->jpy), $this->huf, '2026-03-16');

    // 10 000 ¥ × 250 / 100 = 25 000 Ft.
    expect($conversion->amount->amountMinor)->toBe(25_000)
        ->and($conversion->rateIds())->toBe([$rateId])
        ->and($conversion->rates[0]->unit)->toBe(100);
});

it('két deviza között EGYSZER kerekít, nem forinton át kétszer', function () {
    store_rate('EUR', '400.000000', '2026-03-16');
    store_rate('USD', '370.000000', '2026-03-16');

    $conversion = app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->usd, '2026-03-16');

    // 79 € = 31 600 Ft = 85,405405… $ → 85,41 $. Forinton át két lépésben
    // kerekítve 85,40 jönne ki: egy összeg életében egy kerekítés van.
    expect($conversion->amount->amountMinor)->toBe(8_541);
});

it('kereszt-devizás konverziónál MINDKÉT jegyzést rögzíti', function () {
    // Az osztóban ülő jegyzés ugyanúgy része a válasznak, mint a szorzóban ülő.
    // Csak az egyiket rögzítve a bizonyíték teljesnek LÁTSZIK — és ez rosszabb,
    // mint a semmi, mert hitelesnek tűnik.
    $eur = store_rate('EUR', '400.000000', '2026-03-16');
    $usd = store_rate('USD', '370.000000', '2026-03-16');

    $conversion = app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->usd, '2026-03-16');

    expect($conversion->rateIds())->toBe([$eur, $usd])
        ->and(array_map(fn ($rate) => $rate->currency, $conversion->rates))->toBe(['EUR', 'USD']);
});

it('eltérő napú jegyzéseknél a válasz nem mond magának ellent', function () {
    // Ez volt a konkrét hiba: a rögzített id a 03-16-i EUR soré, a válasz
    // dátuma a 03-13-i USD-é. Aki egy év múlva visszaolvassa az id alapján a
    // sort, más napot lát, mint amit a konverzió magáról állít.
    $eur = store_rate('EUR', '400.000000', '2026-03-16');
    $usd = store_rate('USD', '370.000000', '2026-03-13');

    $conversion = app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->usd, '2026-03-16');

    expect($conversion->rateIds())->toBe([$eur, $usd])
        // Minden hivatkozott id a saját napját hozza, és a válasz dátuma a
        // leggyengébb láncszemé.
        ->and($conversion->rates[0]->quoteDate)->toBe('2026-03-16')
        ->and($conversion->rates[1]->quoteDate)->toBe('2026-03-13')
        ->and($conversion->quoteDate())->toBe('2026-03-13')
        ->and($conversion->stale)->toBeTrue();
});

it('nyolc tizedesjegyű jegyzéssel sem csordul túl a szorzó', function () {
    // Két nyolc tizedesű jegyzés és egy kétjegyű kitevő szorzata 4·10^20: egész
    // aritmetikával ez PHP-ban némán floattá válik, `strict_types` mellett
    // pedig TypeError egy számlázási úton. A tárolt skálát CHECK korlátozza, de
    // a számolás nem függhet attól, hogy az a korlát a másik fájlban megmarad.
    store_rate('EUR', '402.37000000', '2026-03-16');
    store_rate('USD', '370.12345678', '2026-03-16');

    $conversion = app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->usd, '2026-03-16');

    // 79 € × 402,37 / 370,12345678 = 85,8770… $ → 85,88 $.
    expect($conversion->amount->amountMinor)->toBe(8_588);
});

it('a CHECK által még megengedett legnagyobb jegyzést is pontosan olvassa', function () {
    // A migráció 12 egész és 8 tizedes jegyet enged. Ez húsz számjegy: az
    // `(int)` cast rajta `PHP_INT_MAX`-ot ad KIVÉTEL NÉLKÜL, tehát az árfolyam
    // csendben egy másikra cserélődne. A tárolt korlát és a számolás két külön
    // fájlban él, és ez a teszt köti össze őket.
    store_rate('EUR', '999999999999.99999999', '2026-03-16');

    $conversion = app(Fx::class)->convert(Money::of(3, $this->eur), $this->huf, '2026-03-16');

    // 0,03 € × 999 999 999 999,99999999 = 29 999 999 999,99999999… → 30 000 000 000 Ft.
    expect($conversion->amount->amountMinor)->toBe(30_000_000_000);
});

it('a JÓVÁÍRÁS a számla tükre — ugyanaz a szám, ellenkező előjellel', function () {
    store_rate('EUR', '402.370000', '2026-03-16');

    $invoice = app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->huf, '2026-03-16');
    $credit = app(Fx::class)->convert(Money::of(-7_900, $this->eur), $this->huf, '2026-03-16');

    expect($credit->amount->amountMinor)->toBe(-$invoice->amount->amountMinor);
});

it('hétvégére az előző munkanap jegyzését használja, EXPLICIT jelöléssel', function () {
    // 2026-03-14 szombat. A jegyzés péntekről van.
    $rateId = store_rate('EUR', '400.000000', '2026-03-13');

    $conversion = app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->huf, '2026-03-14');

    expect($conversion->amount->amountMinor)->toBe(31_600)
        ->and($conversion->rateIds())->toBe([$rateId])
        // A dátum a jegyzésé, nem a kérdésé: aki ezt visszaolvassa, lássa,
        // melyik nap árfolyamán számoltunk.
        ->and($conversion->quoteDate())->toBe('2026-03-13')
        ->and($conversion->stale)->toBeTrue();
});

it('a küszöbnél régebbi jegyzésre LEÁLL, nem becsül', function () {
    // A `max_stale_days` alapértéke 5 (#5, 2026-10-28). A jegyzés hat napos.
    store_rate('EUR', '400.000000', '2026-03-10');

    expect(fn () => app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->huf, '2026-03-16'))
        ->toThrow(FxRateTooOld::class);
});

it('a küszöbön belüli régi jegyzés viszont használható — stale jelöléssel', function () {
    store_rate('EUR', '400.000000', '2026-03-13');

    $conversion = app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->huf, '2026-03-16');

    expect($conversion->stale)->toBeTrue()
        ->and($conversion->quoteDate())->toBe('2026-03-13');
});

it('#5: a leghosszabb hazai szünet (húsvét: nagypéntek–húsvéthétfő) után a csütörtöki jegyzés kedden is használható — stale jelöléssel', function () {
    // 2027 húsvétja: márc. 25. csütörtök az utolsó jegyzés; 26. péntek, 29. hétfő ünnep.
    store_rate('EUR', '400.000000', '2027-03-25');

    $conversion = app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->huf, '2027-03-30');

    expect($conversion->stale)->toBeTrue()->and($conversion->quoteDate())->toBe('2027-03-25');
});

it('a JÖVŐBELI jegyzést nem használja a kérdezett napra', function () {
    // Interpoláció a másik irányban: a holnapi árfolyam a mai teljesítésre
    // ugyanúgy kitalált szám.
    store_rate('EUR', '400.000000', '2026-03-20');

    expect(fn () => app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->huf, '2026-03-16'))
        ->toThrow(FxRateTooOld::class);
});

it('jegyzés nélküli devizára nem talál ki semmit', function () {
    expect(fn () => app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->huf, '2026-03-16'))
        ->toThrow(FxRateTooOld::class);
});

it('a stale riadó EL IS JUT valakihez, nem csak sor lesz belőle', function () {
    // Egy sor az outboxban olvasó nélkül nem riadó (HUMAN-QUEUE #26). A
    // `ventpay.outbox.alarms` lista az, ami a logba is kiviszi — ahol a meglévő
    // riasztás látja.
    Log::spy();

    store_rate('EUR', '400.000000', '2026-03-13');

    app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->huf, '2026-03-16');

    Log::shouldHaveReceived('error')->withArgs(
        fn (string $message, array $context): bool => ($context['event'] ?? null) === 'fx.rate_stale'
    );
});

it('a stale konverzió riadót ad, a friss nem', function () {
    store_rate('EUR', '400.000000', '2026-03-13');

    app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->huf, '2026-03-16');

    expect(DB::table('outbox_events')->where('name', 'fx.rate_stale')->count())->toBe(1);

    store_rate('EUR', '402.000000', '2026-03-16');

    app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->huf, '2026-03-16');

    expect(DB::table('outbox_events')->where('name', 'fx.rate_stale')->count())->toBe(1);
});

it('az árfolyam sosem float — a tárolt érték karakterláncként jön vissza', function () {
    // Egy 0.1-es bináris hiba egy árfolyamon egy összeg hibája, amit valaki
    // kifizet. A szorzás bcmath-tal megy, a jegyzés decimálisként tárolva.
    store_rate('EUR', '402.370000', '2026-03-16');

    $conversion = app(Fx::class)->convert(Money::of(100, $this->eur), $this->huf, '2026-03-16');

    // 1,00 € × 402,37 = 402,37 Ft → 402 Ft (fél felfelé, egy kerekítés).
    expect($conversion->amount->amountMinor)->toBe(402);
});

it('a nulla összeg is konvertálódik, és rate_id-t kap', function () {
    // Nem rövidzár: egy nulla ellenérték is a nap árfolyamán nulla, és a
    // bizonylat ugyanúgy hivatkozik a jegyzésre.
    $rateId = store_rate('EUR', '400.000000', '2026-03-16');

    $conversion = app(Fx::class)->convert(Money::of(0, $this->eur), $this->huf, '2026-03-16');

    expect($conversion->amount->amountMinor)->toBe(0)
        ->and($conversion->rateIds())->toBe([$rateId]);
});

it('a NULLA árfolyamot a konverter is elutasítja, nem csak a CHECK', function () {
    // A tábla kényszere ma kizárja, és ez nem elég: a fájl saját elve az, hogy
    // az aritmetika ne függjön attól, hogy egy kényszer egy MÁSIK fájlban él.
    // Az osztó oldalán a nulla legalább hangos; a szorzón néma 0 Ft.
    app()->instance(FxRates::class, new class implements FxRates
    {
        public function load(string $quoteDate): int
        {
            return 0;
        }

        public function applicableOn(string $currency, string $onDate): ?StoredRate
        {
            return new StoredRate('sor-1', $currency, 1, '0.00', $onDate, 'mnb');
        }

        public function find(string $rateId): ?StoredRate
        {
            return null;
        }
    });

    expect(fn () => app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->huf, '2026-03-16'))
        ->toThrow(InvalidArgumentException::class);
});

it('a válasz megmondja, MELYIK napra kérdeztük', function () {
    // A `stale` csak annyit mond, hogy a jegyzés régebbi a kérdezett napnál —
    // azt nem, hogy mennyivel. Aki egy év múlva olvassa vissza, épp ezt kérdezi,
    // és a hívó oldalán külön eltárolva a kettő elcsúszhat.
    store_rate('EUR', '400.000000', '2026-03-13');

    $conversion = app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->huf, '2026-03-16');

    expect($conversion->askedFor)->toBe('2026-03-16')
        ->and($conversion->quoteDate())->toBe('2026-03-13');

    // No-op konverziónál is: ott nincs jegyzés, de a kérdezett nap ugyanúgy tény.
    expect(app(Fx::class)->convert(Money::of(1, $this->huf), $this->huf, '2026-03-16')->askedFor)
        ->toBe('2026-03-16');
});

<?php

declare(strict_types=1);

use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\FxRateTooOld;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Specifikáció 7. A packet két tiltása: **árfolyamot becsülni vagy
 * interpolálni** tilos, és **konverziót rate_id rögzítése nélkül** elvégezni
 * tilos. Minden alábbi állítás e kettő valamelyikét méri.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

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
        ->and($conversion->rateId)->toBeNull()
        ->and($conversion->stale)->toBeFalse();
});

it('a devizás összeget a nap jegyzésével forintosítja, és a rate_id-t visszaadja', function () {
    $rateId = store_rate('EUR', '400.000000', '2026-03-16');

    $conversion = app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->huf, '2026-03-16');

    // 79,00 € × 400 = 31 600 Ft. A HUF kitevője 0, tehát a minor unit forint.
    expect($conversion->amount->amountMinor)->toBe(31_600)
        ->and($conversion->amount->currency->code)->toBe('HUF')
        ->and($conversion->rateId)->toBe($rateId)
        ->and($conversion->quoteDate)->toBe('2026-03-16')
        ->and($conversion->stale)->toBeFalse();
});

it('visszafelé is konvertál, ugyanazzal a jegyzéssel', function () {
    $rateId = store_rate('EUR', '400.000000', '2026-03-16');

    $conversion = app(Fx::class)->convert(Money::of(31_600, $this->huf), $this->eur, '2026-03-16');

    expect($conversion->amount->amountMinor)->toBe(7_900)
        ->and($conversion->rateId)->toBe($rateId);
});

it('az EGYSÉGSZORZÓT tiszteletben tartja — nem feltételezi az 1-et', function () {
    // A jegyzés forint per SZÁZ jen. Egyet feltételezve az összeg százszoros,
    // és a kódban ez semminek látszik.
    $rateId = store_rate('JPY', '250.000000', '2026-03-16', unit: 100);

    $conversion = app(Fx::class)->convert(Money::of(10_000, $this->jpy), $this->huf, '2026-03-16');

    // 10 000 ¥ × 250 / 100 = 25 000 Ft.
    expect($conversion->amount->amountMinor)->toBe(25_000)
        ->and($conversion->rateId)->toBe($rateId);
});

it('két deviza között EGYSZER kerekít, nem forinton át kétszer', function () {
    store_rate('EUR', '400.000000', '2026-03-16');
    store_rate('USD', '370.000000', '2026-03-16');

    $conversion = app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->usd, '2026-03-16');

    // 79 € = 31 600 Ft = 85,405405… $ → 85,41 $. Forinton át két lépésben
    // kerekítve 85,40 jönne ki: egy összeg életében egy kerekítés van.
    expect($conversion->amount->amountMinor)->toBe(8_541);
});

it('hétvégére az előző munkanap jegyzését használja, EXPLICIT jelöléssel', function () {
    // 2026-03-14 szombat. A jegyzés péntekről van.
    $rateId = store_rate('EUR', '400.000000', '2026-03-13');

    $conversion = app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->huf, '2026-03-14');

    expect($conversion->amount->amountMinor)->toBe(31_600)
        ->and($conversion->rateId)->toBe($rateId)
        // A dátum a jegyzésé, nem a kérdésé: aki ezt visszaolvassa, lássa,
        // melyik nap árfolyamán számoltunk.
        ->and($conversion->quoteDate)->toBe('2026-03-13')
        ->and($conversion->stale)->toBeTrue();
});

it('a küszöbnél régebbi jegyzésre LEÁLL, nem becsül', function () {
    // A `max_stale_days` alapértéke 3. A jegyzés öt napos.
    store_rate('EUR', '400.000000', '2026-03-11');

    expect(fn () => app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->huf, '2026-03-16'))
        ->toThrow(FxRateTooOld::class);
});

it('a küszöbön belüli régi jegyzés viszont használható — stale jelöléssel', function () {
    store_rate('EUR', '400.000000', '2026-03-13');

    $conversion = app(Fx::class)->convert(Money::of(7_900, $this->eur), $this->huf, '2026-03-16');

    expect($conversion->stale)->toBeTrue()
        ->and($conversion->quoteDate)->toBe('2026-03-13');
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
        ->and($conversion->rateId)->toBe($rateId);
});

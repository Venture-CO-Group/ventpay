<?php

declare(strict_types=1);

use App\Modules\Fx\Domain\Contracts\FxRates;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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

it('dátum nélkül a MAI napot kéri, a bérlő naptára szerint', function () {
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

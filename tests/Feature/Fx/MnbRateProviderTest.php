<?php

declare(strict_types=1);

use App\Modules\Fx\Domain\FxSourceUnavailable;
use App\Modules\Fx\Domain\FxSourceUnreadable;
use App\Modules\Fx\Domain\UnknownFxCurrency;
use App\Modules\Fx\Infrastructure\MnbRateProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Az adapter SAJÁT logikája — a tizedesvessző, az egységszorzó, a nap szerinti
 * szűrés, a burkoló kibontása. Hogy a szolgáltatás tényleg ezt küldi, az
 * emberi kapu (HUMAN-QUEUE #5), nem teszt.
 */
function mnb_response(): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/mnb/rates.xml'));
}

beforeEach(function () {
    config()->set('ventpay.fx.mnb.endpoint', 'https://mnb.example/arfolyamok.asmx');
    $this->provider = app(MnbRateProvider::class);
});

it('a tizedesVESSZŐS árfolyamot pontosan olvassa, nem floatként', function () {
    // A `(float) '402,37'` PHP-ban 402.0 — a tört csendben elveszik, minden
    // egyes jegyzésen, olyan irányban, amit senki nem vesz észre.
    Http::fake(['mnb.example/*' => Http::response(mnb_response())]);

    expect($this->provider->quote('EUR', '2026-03-16')->rate)->toBe('402.37');
});

it('az egységszorzót OLVASSA, nem feltételezi', function () {
    // A jen forint per SZÁZ jenben van jegyezve. Egyet feltételezve a számla
    // százszoros, és a kódban ez semminek látszik.
    Http::fake(['mnb.example/*' => Http::response(mnb_response())]);

    $quote = $this->provider->quote('JPY', '2026-03-16');

    expect($quote->unit)->toBe(100)
        ->and($quote->rate)->toBe('249.50');
});

it('csak a KÉRT napot fogadja el, a szomszédost nem', function () {
    // A szolgáltatás tartományt válaszol. Egy szomszédos napot csendben
    // elfogadva a becslés egy réteggel mélyebben történne, mint ahol bárki
    // keresné.
    Http::fake(['mnb.example/*' => Http::response(mnb_response())]);

    expect(fn () => $this->provider->quote('EUR', '2026-03-17'))->toThrow(UnknownFxCurrency::class);
});

it('a nem jegyzett devizára nem talál ki semmit', function () {
    Http::fake(['mnb.example/*' => Http::response(mnb_response())]);

    expect(fn () => $this->provider->quote('CHF', '2026-03-16'))->toThrow(UnknownFxCurrency::class);
});

it('a kérés a kért napra és devizára szól', function () {
    Http::fake(['mnb.example/*' => Http::response(mnb_response())]);

    $this->provider->quote('EUR', '2026-03-16');

    Http::assertSent(fn (Request $request): bool => str_contains($request->body(), '<startDate>2026-03-16</startDate>')
        && str_contains($request->body(), '<endDate>2026-03-16</endDate>')
        && str_contains($request->body(), '<currencyNames>EUR</currencyNames>'));
});

it('az olvashatatlan válasz a VÁLASZ baja, nem egy jegyzésé', function () {
    // Egy dokumentum, ami nem az, amit kértünk, minden devizára ugyanaz a
    // válasz: devizánként újrakérdezve hat kérés lenne három próbálkozáson át,
    // tizennyolc kérés egy WAF-oldalért. Csak a jegyzés SAJÁT mezői tartoznak
    // arra a devizára.
    Http::fake(['mnb.example/*' => Http::response('nem xml')]);

    expect(fn () => $this->provider->quote('EUR', '2026-03-16'))->toThrow(FxSourceUnavailable::class);
});

it('a napi jegyzésnél nagyobb választ el sem olvassa', function () {
    Http::fake(['mnb.example/*' => Http::response(str_repeat('x', 300_000))]);

    expect(fn () => $this->provider->quote('EUR', '2026-03-16'))->toThrow(FxSourceUnavailable::class);
});

it('az üres burkolót is — szintén a válasz baja', function () {
    Http::fake(['mnb.example/*' => Http::response(
        '<?xml version="1.0"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
        .'<soap:Body><GetExchangeRatesResponse><GetExchangeRatesResult></GetExchangeRatesResult>'
        .'</GetExchangeRatesResponse></soap:Body></soap:Envelope>'
    )]);

    expect(fn () => $this->provider->quote('EUR', '2026-03-16'))->toThrow(FxSourceUnavailable::class);
});

it('a hibás válaszkód a forrás ELÉRHETETLENSÉGE, nem olvashatatlansága', function () {
    // A kettő megkülönböztetése nem szőrszálhasogatás: az olvashatatlan jegyzést
    // a betöltő devizánként elnyeli és a nap többi devizáját eltárolja, az
    // elérhetetlen forrásnál viszont azonnal abbahagyja.
    Http::fake(['mnb.example/*' => Http::response('', 503)]);

    expect(fn () => $this->provider->quote('EUR', '2026-03-16'))->toThrow(FxSourceUnavailable::class);
});

it('az egység nélküli jegyzésre NEM esik vissza egyre', function () {
    Http::fake(['mnb.example/*' => Http::response(
        '<?xml version="1.0"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
        .'<soap:Body><GetExchangeRatesResponse><GetExchangeRatesResult>'
        .'&lt;MNBExchangeRates&gt;&lt;Day date="2026-03-16"&gt;&lt;Rate curr="EUR"&gt;402,37&lt;/Rate&gt;'
        .'&lt;/Day&gt;&lt;/MNBExchangeRates&gt;'
        .'</GetExchangeRatesResult></GetExchangeRatesResponse></soap:Body></soap:Envelope>'
    )]);

    expect(fn () => $this->provider->quote('EUR', '2026-03-16'))->toThrow(FxSourceUnreadable::class);
});

it('a nulla vagy negatív árfolyamot elutasítja', function () {
    Http::fake(['mnb.example/*' => Http::response(
        '<?xml version="1.0"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
        .'<soap:Body><GetExchangeRatesResponse><GetExchangeRatesResult>'
        .'&lt;MNBExchangeRates&gt;&lt;Day date="2026-03-16"&gt;&lt;Rate unit="1" curr="EUR"&gt;0&lt;/Rate&gt;'
        .'&lt;/Day&gt;&lt;/MNBExchangeRates&gt;'
        .'</GetExchangeRatesResult></GetExchangeRatesResponse></soap:Body></soap:Envelope>'
    )]);

    expect(fn () => $this->provider->quote('EUR', '2026-03-16'))->toThrow(FxSourceUnreadable::class);
});

it('a szabálytalan devizakód nem kerül bele a kérés törzsébe', function () {
    Http::preventStrayRequests();

    expect(fn () => $this->provider->quote('EUR</currencyNames><x>', '2026-03-16'))
        ->toThrow(InvalidArgumentException::class);
});

<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Tax\Domain\Contracts\TaxEngine;
use App\Modules\Tax\Domain\Contracts\TaxRates;
use App\Modules\Tax\Domain\Contracts\Vies;
use App\Modules\Tax\Domain\Evidence;
use App\Modules\Tax\Domain\EvidenceKind;
use App\Modules\Tax\Domain\TaxContext;
use App\Modules\Tax\Domain\TaxTreatment;
use App\Modules\Tax\Domain\UndeterminableTax;
use App\Modules\Tax\Domain\ViesUnavailable;
use App\Modules\Tax\Infrastructure\NullVies;
use App\Modules\Tax\Infrastructure\ViesFactory;
use App\Support\Drivers\LiveDriverDisabled;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A visszautasítási utak.
 *
 * Ezek az ágak élesben ritkán futnak, és pont ezért kell rájuk teszt: egy
 * elrontott elutasítás nem hibaként jelentkezik, hanem úgy, hogy a rendszer
 * MÉGIS ad egy választ — és az a válasz egy adóhatóság felé tett állítás.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    Carbon::setTestNow(Carbon::parse('2026-04-10T09:00:00Z'));
});

afterEach(fn () => Carbon::setTestNow());

function refusal_context(string $country = 'HU'): TaxContext
{
    return new TaxContext(
        customerCountry: $country,
        isBusiness: false,
        vatNumber: null,
        evidence: [
            new Evidence(EvidenceKind::BillingAddress, $country),
            new Evidence(EvidenceKind::PaymentMethodCountry, $country),
        ],
        amount: Money::of(10_000, new Currency('EUR', 2)),
        suppliedOn: '2026-04-10',
    );
}

it('a fa ismeretlen TÉNYRE megáll, nem lépi át a szabályt', function () {
    // Egy elgépelt tény némán sosem illeszkedne, és az alatta lévő szabály
    // venné át a döntést — csendben, egy másik adókulccsal.
    config()->set('ventpay.tax.decision_tree', [
        ['when' => ['in_eu_' => true], 'then' => 'domestic'],
    ]);

    expect(fn () => app(TaxEngine::class)->determine(refusal_context()))
        ->toThrow(RuntimeException::class, 'in_eu_');
});

it('a fa ismeretlen ELBÁNÁSRA is megáll', function () {
    config()->set('ventpay.tax.decision_tree', [
        ['when' => [], 'then' => 'kedvezmenyes'],
    ]);

    expect(fn () => app(TaxEngine::class)->determine(refusal_context()))->toThrow(ValueError::class);
});

it('elbánás nélküli szabály nem szabály', function () {
    config()->set('ventpay.tax.decision_tree', [['when' => []]]);

    expect(fn () => app(TaxEngine::class)->determine(refusal_context()))
        ->toThrow(RuntimeException::class, 'no treatment');
});

it('rosszul formált feltételhalmazra megáll', function () {
    config()->set('ventpay.tax.decision_tree', [['when' => 'domestic', 'then' => 'domestic']]);

    expect(fn () => app(TaxEngine::class)->determine(refusal_context()))
        ->toThrow(RuntimeException::class, 'malformed');
});

it('ha EGYETLEN szabály sem illeszkedik, az elutasítás — nem alapértelmezés', function () {
    // Egy „ha idáig eljutottunk, akkor belföldi" ág pont az a kitalált válasz,
    // ami ellen az egész modul készült.
    config()->set('ventpay.tax.decision_tree', [
        ['when' => ['in_eu' => false, 'domestic' => true], 'then' => 'domestic'],
    ]);

    expect(fn () => app(TaxEngine::class)->determine(refusal_context()))
        ->toThrow(UndeterminableTax::class, 'without a rule matching');
});

it('üres fa nem jelent szabad utat', function () {
    config()->set('ventpay.tax.decision_tree', []);

    expect(fn () => app(TaxEngine::class)->determine(refusal_context()))->toThrow(UndeterminableTax::class);
});

it('a lezárt érvényességű kulcsot a lezárás UTÁN nem alkalmazza', function () {
    DB::table('tax_rates')->insert([
        'id' => (string) Str::uuid(), 'country' => 'HU', 'kind' => 'standard', 'rate_bps' => 2_700,
        'valid_from' => '2020-01-01', 'valid_to' => '2026-03-31', 'source' => 'teszt',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(app(TaxRates::class)->inForce('HU', 'standard', '2026-03-31')?->rateBps)->toBe(2_700)
        ->and(app(TaxRates::class)->inForce('HU', 'standard', '2026-04-01'))->toBeNull();

    // És a motor sem talál ki egyet a helyére.
    expect(fn () => app(TaxEngine::class)->determine(refusal_context()))->toThrow(UndeterminableTax::class);
});

it('az érvényesség KEZDETE előtt sem alkalmazza', function () {
    DB::table('tax_rates')->insert([
        'id' => (string) Str::uuid(), 'country' => 'HU', 'kind' => 'standard', 'rate_bps' => 2_500,
        'valid_from' => '2026-07-01', 'valid_to' => null, 'source' => 'teszt',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(app(TaxRates::class)->inForce('HU', 'standard', '2026-06-30'))->toBeNull()
        ->and(app(TaxRates::class)->inForce('HU', 'standard', '2026-07-01')?->rateBps)->toBe(2_500);
});

it('két nyitott végű kulcs ugyanarra az országra és fajtára NEM létezhet', function () {
    // Enélkül a „melyik kulcs volt érvényes" kérdésre két válasz lenne, és a
    // rendezés döntené el — nem a szabály.
    $row = [
        'country' => 'HU', 'kind' => 'standard', 'rate_bps' => 2_700,
        'valid_from' => '2020-01-01', 'valid_to' => null, 'source' => 'teszt',
        'created_at' => now(), 'updated_at' => now(),
    ];

    DB::table('tax_rates')->insert(['id' => (string) Str::uuid()] + $row);

    expect(fn () => DB::table('tax_rates')->insert(['id' => (string) Str::uuid()] + $row))
        ->toThrow(QueryException::class);
});

it('a lezárás nem eshet a kezdet elé', function () {
    expect(fn () => DB::table('tax_rates')->insert([
        'id' => (string) Str::uuid(), 'country' => 'HU', 'kind' => 'standard', 'rate_bps' => 2_700,
        'valid_from' => '2026-07-01', 'valid_to' => '2026-01-01', 'source' => 'teszt',
        'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('kétszáz százalék fölötti kulcsot a séma sem enged', function () {
    // Nem a szám a lényeg, hanem hogy egy elcsúszott tizedesjegy ne érjen el
    // bizonylatig: 27% helyett 2700% ugyanúgy „szám".
    expect(fn () => DB::table('tax_rates')->insert([
        'id' => (string) Str::uuid(), 'country' => 'HU', 'kind' => 'standard', 'rate_bps' => 270_000,
        'valid_from' => '2020-01-01', 'valid_to' => null, 'source' => 'teszt',
        'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('ismeretlen VIES driverre nevesített hiba', function () {
    config()->set('ventpay.tax.vies_driver', 'valami');
    config()->set('ventpay.live.invoicing', true);

    expect(fn () => app(ViesFactory::class)->make())
        ->toThrow(RuntimeException::class, "No VAT verification driver named 'valami'");
});

it('az éles VIES driver kapcsoló nélkül nem indul', function () {
    config()->set('ventpay.tax.vies_driver', 'eu');
    config()->set('ventpay.live.invoicing', false);

    expect(fn () => app(ViesFactory::class)->make())->toThrow(LiveDriverDisabled::class);
});

it('a null driver a szabálytalan adószámot is elutasítja', function () {
    expect(fn () => (new NullVies)->check('nem adószám'))->toThrow(InvalidArgumentException::class);
});

it('a null driver nem ad konzultációs azonosítót', function () {
    // Egy kitalált azonosító egy adóellenőrzésen bizonyítéknak látszana.
    $outcome = (new NullVies)->check('DE123456789');

    expect($outcome->consultationNumber)->toBeNull()
        ->and($outcome->checkId)->toBeNull()
        ->and($outcome->fromCache)->toBeFalse();
});

it('a VIES kapcsolathiba is kimaradás, nem érvénytelenség', function () {
    config()->set('ventpay.tax.vies_driver', 'eu');
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.tax.vies_endpoint', 'https://vies.example/x');

    Http::fake(fn () => throw new ConnectionException('idő túllépés'));

    expect(fn () => app(Vies::class)->check('DE123456789'))->toThrow(ViesUnavailable::class);
});

it('a túl nagy választ a VIES adapter sem olvassa el', function () {
    config()->set('ventpay.tax.vies_driver', 'eu');
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.tax.vies_endpoint', 'https://vies.example/x');

    Http::fake(['vies.example/*' => Http::response(str_repeat('x', 70_000))]);

    expect(fn () => app(Vies::class)->check('DE123456789'))->toThrow(ViesUnavailable::class);
});

it('a „valid" elem nélküli választ sem értelmezi nemleges válasznak', function () {
    // Egy SOAP Fault nem azt jelenti, hogy az adószám rossz.
    config()->set('ventpay.tax.vies_driver', 'eu');
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.tax.vies_endpoint', 'https://vies.example/x');

    Http::fake(['vies.example/*' => Http::response(
        '<?xml version="1.0"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
        .'<soap:Body><soap:Fault><faultstring>MS_UNAVAILABLE</faultstring></soap:Fault></soap:Body></soap:Envelope>'
    )]);

    expect(fn () => app(Vies::class)->check('DE123456789'))->toThrow(ViesUnavailable::class);
});

it('az elbánás megmondja magáról, hogy eldőlt-e', function () {
    expect(TaxTreatment::ManualReview->isDecided())->toBeFalse()
        ->and(TaxTreatment::Domestic->isDecided())->toBeTrue()
        ->and(TaxTreatment::ReverseCharge->isDecided())->toBeTrue()
        ->and(TaxTreatment::Oss->isDecided())->toBeTrue()
        ->and(TaxTreatment::OutsideScope->isDecided())->toBeTrue();
});

it('minden elbánásnak van hivatkozási szövege', function () {
    foreach (TaxTreatment::cases() as $treatment) {
        expect($treatment->reference())->not->toBe('');
    }
});

it('a szabálytalan teljesítési dátumot a kontextus sem fogadja el', function () {
    expect(fn () => new TaxContext(
        customerCountry: 'HU',
        isBusiness: false,
        vatNumber: null,
        evidence: [],
        amount: Money::of(1, new Currency('EUR', 2)),
        suppliedOn: 'tegnap',
    ))->toThrow(InvalidArgumentException::class);
});

<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Tax\Domain\Contracts\Vies;
use App\Modules\Tax\Domain\ViesUnavailable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * Specifikáció 11.3. A VIES kimaradása nem kivétel, hanem üzemi állapot: a
 * szolgáltatás rendszeresen elérhetetlen, és egy számlázás, ami ilyenkor
 * megáll, egy hónapban többször áll meg.
 */
beforeEach(function () {
    config()->set('ventpay.tax.vies_driver', 'eu');
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.tax.vies_endpoint', 'https://vies.example/services/checkVatService');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    Carbon::setTestNow(Carbon::parse('2026-04-10T09:00:00Z'));
});

afterEach(fn () => Carbon::setTestNow());

function vies_response(bool $valid, string $consultation = 'WAPIAAAAXaBcDeF', ?string $name = null): string
{
    $flag = $valid ? 'true' : 'false';

    return '<?xml version="1.0" encoding="UTF-8"?>'
        .'<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
        .'<checkVatApproxResponse xmlns="urn:ec.europa.eu:taxud:vies:services:checkVat:types">'
        ."<countryCode>DE</countryCode><vatNumber>123456789</vatNumber><valid>{$flag}</valid>"
        ."<requestIdentifier>{$consultation}</requestIdentifier>"
        .($name === null ? '' : "<name>{$name}</name>")
        .'</checkVatApproxResponse></soap:Body></soap:Envelope>';
}

it('az érvényes adószámot rögzíti, konzultációs azonosítóval', function () {
    // A konzultációs azonosító a bizonyíték arra, hogy az ellenőrzés MEGTÖRTÉNT
    // — egy adóellenőrzésen ez a szám a védekezés, nem a mi naplónk.
    Http::fake(['vies.example/*' => Http::response(vies_response(valid: true))]);

    $outcome = app(Vies::class)->check('DE123456789');

    expect($outcome->valid)->toBeTrue()
        ->and($outcome->consultationNumber)->toBe('WAPIAAAAXaBcDeF');

    /** @var object{valid: bool, consultation_number: string, vat_number: string} $row */
    $row = DB::table('vies_checks')->first();

    expect($row->valid)->toBeTrue()
        ->and($row->consultation_number)->toBe('WAPIAAAAXaBcDeF')
        ->and($row->vat_number)->toBe('DE123456789');
});

it('az érvénytelen adószámot is rögzíti — az is eredmény', function () {
    Http::fake(['vies.example/*' => Http::response(vies_response(valid: false))]);

    expect(app(Vies::class)->check('DE123456789')->valid)->toBeFalse()
        ->and(DB::table('vies_checks')->count())->toBe(1);
});

it('kimaradáskor a küszöbön belüli UTOLSÓ SIKERES ellenőrzést használja', function () {
    // Egy fake, egy megosztott állapoton: a hívások GYŰLNEK, és az ELSŐ
    // illeszkedő minta nyer — egy második `Http::fake` regisztráció sosem futna.
    $service = new ArrayObject(['up' => true]);
    Http::fake(fn () => $service['up']
        ? Http::response(vies_response(valid: true))
        : Http::response('', 503));

    app(Vies::class)->check('DE123456789');

    // Huszonkilenc nappal később a szolgáltatás nem válaszol.
    Carbon::setTestNow(Carbon::parse('2026-05-09T09:00:00Z'));
    $service['up'] = false;

    $outcome = app(Vies::class)->check('DE123456789');

    expect($outcome->valid)->toBeTrue()
        // De nem tesz úgy, mintha most ellenőrizte volna.
        ->and($outcome->checkedAt->toDateString())->toBe('2026-04-10')
        ->and($outcome->fromCache)->toBeTrue()
        // És nem hagy hamis sort a naplóban egy ellenőrzésről, ami nem történt meg.
        ->and(DB::table('vies_checks')->count())->toBe(1);
});

it('a küszöbön TÚLI gyorsítótárat nem használja', function () {
    $service = new ArrayObject(['up' => true]);
    Http::fake(fn () => $service['up']
        ? Http::response(vies_response(valid: true))
        : Http::response('', 503));

    app(Vies::class)->check('DE123456789');

    // A VIES_CACHE_DAYS alapértéke 30.
    Carbon::setTestNow(Carbon::parse('2026-05-12T09:00:00Z'));
    $service['up'] = false;

    expect(fn () => app(Vies::class)->check('DE123456789'))->toThrow(ViesUnavailable::class);
});

it('kimaradás és gyorsítótár nélkül NEM mond érvényeset', function () {
    Http::fake(['vies.example/*' => Http::response('', 503)]);

    expect(fn () => app(Vies::class)->check('DE123456789'))->toThrow(ViesUnavailable::class);

    expect(DB::table('vies_checks')->count())->toBe(0);
});

it('az olvashatatlan választ sem értelmezi érvényesnek', function () {
    Http::fake(['vies.example/*' => Http::response('nem xml')]);

    expect(fn () => app(Vies::class)->check('DE123456789'))->toThrow(ViesUnavailable::class);
});

it('a szabálytalan adószámot el sem küldi', function () {
    Http::preventStrayRequests();

    expect(fn () => app(Vies::class)->check('nem adószám'))->toThrow(InvalidArgumentException::class);
});

it('a vies_checks sort nem lehet módosítani vagy törölni', function () {
    Http::fake(['vies.example/*' => Http::response(vies_response(valid: true))]);

    app(Vies::class)->check('DE123456789');

    expect(fn () => DB::update('update vies_checks set valid = false'))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::delete('delete from vies_checks'))
        ->toThrow(QueryException::class);
});

it('a null driver nem mond érvényeset egyetlen adószámra sem', function () {
    // Hitelesítő adat nélkül a rendszer felépül, de nem tesz adóügyi állítást:
    // egy „minden érvényes" fake nulla százalékos számlákat gyártana.
    config()->set('ventpay.tax.vies_driver', 'null');
    config()->set('ventpay.live.invoicing', false);
    app()->forgetInstance(Vies::class);

    Http::preventStrayRequests();

    expect(app(Vies::class)->check('DE123456789')->valid)->toBeFalse();
});

it('a gyorsítótárat CSAK kimaradáskor nézi, nem a szolgáltatás helyett', function () {
    // Egy meglévő ellenőrzés arról a NAPRÓL szóló bizonyíték, amikor készült.
    // Élő szolgáltatás mellett felhasználva minden hitelesítés csendben öregedne,
    // és egy időközben visszavont adószám érvényesnek látszana a küszöb végéig.
    $service = new ArrayObject(['valid' => true, 'calls' => 0]);

    Http::fake(function () use ($service) {
        $service['calls'] = $service['calls'] + 1;

        return Http::response(vies_response(valid: $service['valid']));
    });

    app(Vies::class)->check('DE123456789');

    // A szolgáltatás él, de az adószámot időközben visszavonták.
    $service['valid'] = false;

    $outcome = app(Vies::class)->check('DE123456789');

    expect($outcome->valid)->toBeFalse()
        ->and($outcome->fromCache)->toBeFalse()
        ->and($service['calls'])->toBe(2)
        ->and(DB::table('vies_checks')->count())->toBe(2);
});

it('kimaradáskor egy ÉRVÉNYTELEN korábbi ellenőrzés NEM helyettesít', function () {
    // Az érvénytelen válasz is eredmény, de nem olyan, amire számlát lehet
    // építeni: a helyettesítés azt mondaná, „tudjuk, hogy rossz", miközben csak
    // annyit tudunk, hogy tegnap rossz volt — és egy azóta rendezett adószámra
    // a kimaradás végéig ÁFÁ-t számláznánk.
    $service = new ArrayObject(['up' => true]);

    Http::fake(fn () => $service['up']
        ? Http::response(vies_response(valid: false))
        : Http::response('', 503));

    expect(app(Vies::class)->check('DE123456789')->valid)->toBeFalse();

    Carbon::setTestNow(Carbon::parse('2026-04-20T09:00:00Z'));
    $service['up'] = false;

    expect(fn () => app(Vies::class)->check('DE123456789'))->toThrow(ViesUnavailable::class);
});

it('a cég nevét is rögzíti a válaszból — a „---" nem név (#75)', function (?string $name, ?string $expected) {
    Http::fake(['*' => Http::response(vies_response(true, name: $name))]);

    $outcome = app(Vies::class)->check('DE123456789');

    expect($outcome->traderName)->toBe($expected)
        ->and(DB::table('vies_checks')->where('id', $outcome->checkId)->value('trader_name'))->toBe($expected);
})->with([
    'név' => ['BEISPIEL GMBH', 'BEISPIEL GMBH'],
    'nem közölt' => ['---', null],
    'hiányzik' => [null, null],
]);

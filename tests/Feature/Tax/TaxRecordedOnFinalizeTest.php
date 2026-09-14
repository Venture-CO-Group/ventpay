<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use App\Modules\Tax\Domain\Evidence;
use App\Modules\Tax\Domain\EvidenceKind;
use App\Modules\Tax\Domain\TaxDecision;
use App\Modules\Tax\Domain\TaxTreatment;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Specifikáció 11: a döntés a véglegesítéskor RÖGZÜL, és onnantól nem számolódik
 * újra. A tizennégy tiltás egyike szerint nyílt dokumentumon utólag adót
 * újraszámolni tilos — egy kulcsváltozás nem írhatja át, mit mondott egy már
 * kiállított bizonylat.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    Carbon::setTestNow(Carbon::parse('2026-04-10T09:00:00Z'));

    $this->determinations = app(TaxDeterminations::class);
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Saját néven, nem a döntési fa tesztjének helperét használva: a Pest minden
 * tesztfájlt EGY folyamatba tölt, tehát egy másik fájl globális függvénye
 * véletlenül elérhető — és a fájl önmagában futtatva elhasal. Két fájl közti
 * ilyen kapcsolat akkor derül ki, amikor valaki az egyiket átnevezi.
 */
function recorded_tax_rate(string $country, string $kind, int $bps): string
{
    $id = (string) Str::uuid();

    DB::table('tax_rates')->insert([
        'id' => $id,
        'country' => $country,
        'kind' => $kind,
        'rate_bps' => $bps,
        'valid_from' => '2020-01-01',
        'valid_to' => null,
        'source' => 'teszt',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

function recorded_decision(TaxTreatment $treatment, ?string $rateId, int $bps): TaxDecision
{
    return new TaxDecision(
        treatment: $treatment,
        placeOfSupply: $treatment === TaxTreatment::ManualReview ? null : 'AT',
        taxRateId: $rateId,
        rateBps: $bps,
        taxAmount: Money::of($bps === 0 ? 0 : 2_000, new Currency('EUR', 2)),
        evidence: [
            new Evidence(EvidenceKind::BillingAddress, 'AT'),
            new Evidence(EvidenceKind::IpCountry, 'AT'),
        ],
    );
}

it('a döntés és MINDEN bizonyítéka egy sorban rögzül', function () {
    $rateId = recorded_tax_rate('AT', 'standard', 2_000);
    $documentId = (string) Str::uuid();

    $id = $this->determinations->record($documentId, recorded_decision(TaxTreatment::Oss, $rateId, 2_000));

    /** @var object{treatment: string, place_of_supply: string, tax_rate_id: string, rate_bps: int} $row */
    $row = DB::table('tax_determinations')->where('id', $id)->first();

    expect($row->treatment)->toBe('oss')
        ->and($row->place_of_supply)->toBe('AT')
        ->and($row->tax_rate_id)->toBe($rateId)
        ->and((int) $row->rate_bps)->toBe(2_000);

    // A bizonyítékok a döntés mellett állnak: az „miért ezt az országot"
    // kérdésre egy év múlva ez a válasz.
    expect(DB::table('tax_evidences')->where('tax_determination_id', $id)->pluck('kind')->all())
        ->toEqualCanonicalizing(['billing_address', 'ip_country']);
});

it('a rögzített döntést nem lehet átírni vagy törölni', function () {
    $rateId = recorded_tax_rate('AT', 'standard', 2_000);
    $id = $this->determinations->record((string) Str::uuid(), recorded_decision(TaxTreatment::Oss, $rateId, 2_000));

    // A sor létezésének ellenőrzése ELŐRE: a Postgresben egy elbukott utasítás
    // megmérgezi a tranzakciót, tehát az elutasítás UTÁN minden további
    // lekérdezés 25P02-vel hasal el — és az úgy nézne ki, mintha a sor tűnt
    // volna el.
    expect(DB::table('tax_determinations')->where('id', $id)->exists())->toBeTrue();

    // Mindkettő beágyazott tranzakcióban, ami a Postgresben mentőpont: így az
    // elbukott utasítás oda áll vissza, nem a teszt külső tranzakcióját viszi.
    expect(fn () => DB::transaction(fn () => DB::update('update tax_determinations set rate_bps = 0')))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::delete('delete from tax_determinations')))
        ->toThrow(QueryException::class);

    expect(DB::table('tax_determinations')->where('id', $id)->exists())->toBeTrue();
});

it('adót számoló döntés NEM állhat kulcs-hivatkozás nélkül', function () {
    // A DB kényszere, nem az alkalmazásé: egy adatmigráció vagy egy konzolszkript
    // különben olyan sort hagyna, ami adót állít, de nem mondja meg, mi alapján.
    expect(fn () => DB::table('tax_determinations')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'treatment' => 'oss',
        'place_of_supply' => 'AT',
        'tax_rate_id' => null,
        'rate_bps' => 2_000,
        'reference' => 'oss',
        'decided_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('emberi elbírálás NEM hordozhat teljesítési helyet vagy kulcsot', function () {
    // Ez a kényszer a „ne a legvalószínűbbet válaszd" szabály adatbázis-oldali
    // fele: egy elbírálásra váró sor, amiben mégis ott egy ország, előbb-utóbb
    // úgy olvasódik, mint a válasz.
    expect(fn () => DB::table('tax_determinations')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'treatment' => 'manual_review',
        'place_of_supply' => 'AT',
        'tax_rate_id' => null,
        'rate_bps' => 0,
        'reference' => 'manual review',
        'decided_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('a bizonyíték oszlopa nyers IP-t nem fogad el — a DB sem', function () {
    // Az `Evidence` konstruktora már zárja; ez az az eset, amikor valaki
    // megkerüli a value objectet. A tizennégy tiltás nem a hívó fegyelmén áll.
    $rateId = recorded_tax_rate('AT', 'standard', 2_000);
    $id = $this->determinations->record((string) Str::uuid(), recorded_decision(TaxTreatment::Oss, $rateId, 2_000));

    expect(fn () => DB::table('tax_evidences')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'tax_determination_id' => $id,
        'kind' => 'ip_country',
        'country' => '203.0.113.7',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('a fordított adózás nulla kulccsal, kulcs-hivatkozás nélkül rögzül', function () {
    $id = $this->determinations->record(
        (string) Str::uuid(),
        recorded_decision(TaxTreatment::ReverseCharge, null, 0),
    );

    /** @var object{treatment: string, rate_bps: int, reference: string} $row */
    $row = DB::table('tax_determinations')->where('id', $id)->first();

    expect($row->treatment)->toBe('reverse_charge')
        ->and((int) $row->rate_bps)->toBe(0)
        ->and($row->reference)->toBe('reverse charge');
});

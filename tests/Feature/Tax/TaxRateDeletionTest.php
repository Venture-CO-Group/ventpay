<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use App\Modules\Tax\Domain\DecisionGrounds;
use App\Modules\Tax\Domain\Evidence;
use App\Modules\Tax\Domain\EvidenceKind;
use App\Modules\Tax\Domain\TaxDecision;
use App\Modules\Tax\Domain\TaxTreatment;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CommitsToDatabase;

/**
 * A hivatkozott kulcssor nem húzható ki a döntés alól (`restrictOnDelete`).
 *
 * Ez az a teszt, amiről a nyolcadik körben azt írtam, hogy „nem írható meg
 * ebben a készletben" — és az állítás HAMIS volt. A holtpont nem a tesztből
 * jött, hanem abból, hogy a `RefreshesSchema` tranzakcióba csomagolja a
 * tesztet, a kulcstáblát viszont a tulajdonosi kapcsolat írja: a DELETE a még
 * nyitott tranzakcióra várt.
 *
 * A repóban pontosan erre van egy trait, amit négy másik teszt már használ. A
 * tanulság igaz volt, a következtetés nem — és így egy valódi kényszer mérés
 * nélkül maradt, a következő embert pedig egy olyan parancshoz irányítottam,
 * ami soha nem fogja megmérni.
 */
uses(CommitsToDatabase::class);

beforeEach(function () {
    $this->useCommittedSchema();

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
});

afterEach(function () {
    // A trait kimondottan kéri, és nélküle a COMMITOLT bérlő átszivárog minden
    // következő tesztbe — ott pedig `tenants_slug_unique` ütközésként jelenik
    // meg, jó messze az okától. A kulcstáblát külön kell takarítani: nincs
    // `tenant_id`-ja, tehát a bérlőtörlés kaszkádja nem viszi el.
    DB::connection('pgsql_owner')->table('tax_determinations')->delete();
    DB::connection('pgsql_owner')->table('tax_rates')->delete();

    $this->clearCommittedData();
});

it('a hivatkozott kulcssort nem lehet törölni', function () {
    $rateId = (string) Str::uuid();

    DB::connection('pgsql_owner')->table('tax_rates')->insert([
        'id' => $rateId, 'country' => 'AT', 'kind' => 'standard', 'rate_bps' => 2_000,
        'valid_from' => '2020-01-01', 'valid_to' => null, 'source' => 'teszt',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    app(TaxDeterminations::class)->record(null, new TaxDecision(
        treatment: TaxTreatment::Oss,
        placeOfSupply: 'AT',
        taxRateId: $rateId,
        rateBps: 2_000,
        taxAmount: Money::of(2_000, new Currency('EUR', 2)),
        evidence: [new Evidence(EvidenceKind::BillingAddress, 'AT')],
        grounds: DecisionGrounds::Evidence,
    ));

    // Ez teszi a spec „a bizonylat a tax_rate_id-t tárolja, nem a százalékot"
    // ígéretét rekonstruálhatóvá: a hivatkozott sor nem tűnhet el alóla.
    expect(fn () => DB::connection('pgsql_owner')->table('tax_rates')->where('id', $rateId)->delete())
        ->toThrow(QueryException::class, 'tax_determinations_tax_rate_id_foreign');

    expect(DB::connection('pgsql_owner')->table('tax_rates')->where('id', $rateId)->exists())->toBeTrue();
});

it('a nem hivatkozott kulcssor viszont törölhető', function () {
    // Az őr a hivatkozást védi, nem a táblát zárja le: egy tévedésből betöltött,
    // még senki által nem idézett sor javítható.
    $rateId = (string) Str::uuid();

    DB::connection('pgsql_owner')->table('tax_rates')->insert([
        'id' => $rateId, 'country' => 'PL', 'kind' => 'standard', 'rate_bps' => 2_300,
        'valid_from' => '2020-01-01', 'valid_to' => null, 'source' => 'teszt',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    DB::connection('pgsql_owner')->table('tax_rates')->where('id', $rateId)->delete();

    expect(DB::connection('pgsql_owner')->table('tax_rates')->where('id', $rateId)->exists())->toBeFalse();
});

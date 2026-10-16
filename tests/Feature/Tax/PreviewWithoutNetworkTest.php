<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Tax\Domain\Contracts\TaxEngine;
use App\Modules\Tax\Domain\Contracts\Vies;
use App\Modules\Tax\Domain\Evidence;
use App\Modules\Tax\Domain\EvidenceKind;
use App\Modules\Tax\Domain\TaxContext;
use App\Modules\Tax\Domain\TaxTreatment;
use App\Modules\Tax\Domain\UndeterminableTax;
use App\Modules\Tax\Infrastructure\EuVies;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * Az ügyféloldal „következő számla" előnézete ugyanazt az adólépést futtatja,
 * mint a számlázás (UI v2 U6) — de egy oldalbetöltés nem hívhatja a VIES-t,
 * és nem írhat `vies_checks` sort (review, 2026-10-16). Hálózat nélkül a motor
 * a már rögzített, érvényes ellenőrzést használja; ha nincs ilyen, nem talál ki
 * kezelést, hanem kimondja: az adó még ellenőrzésre vár.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    Carbon::setTestNow(Carbon::parse('2026-04-10T09:00:00Z'));

    $this->loadTaxRate('HU', 'standard', 2_700, '2020-01-01', null);
    $this->loadTaxRate('DE', 'standard', 1_900, '2020-01-01', null);

    // Az éles adapter: ha a motor mégis kérdezne, a kérés itt akadna el.
    Http::preventStrayRequests();
    app()->instance(Vies::class, app(EuVies::class));
    app()->forgetInstance(TaxEngine::class);
    $this->engine = app(TaxEngine::class);

    $this->context = fn (): TaxContext => new TaxContext(
        customerCountry: 'DE',
        isBusiness: true,
        vatNumber: 'DE123456789',
        evidence: [new Evidence(EvidenceKind::BillingAddress, 'DE'), new Evidence(EvidenceKind::PaymentMethodCountry, 'DE')],
        amount: Money::of(10_000, new Currency('EUR', 2)),
        suppliedOn: '2026-04-10',
        withoutNetwork: true,
    );
});

afterEach(fn () => Carbon::setTestNow());

it('rögzített ellenőrzés nélkül nem kérdez és nem ír — az adó „ellenőrzésre vár"', function () {
    expect(fn () => $this->engine->determine(($this->context)()))
        ->toThrow(fn (UndeterminableTax $e) => expect($e->reason)->toBe(UndeterminableTax::VIES_NOT_CHECKED));

    expect(DB::table('vies_checks')->count())->toBe(0);
});

it('a rögzített, érvényes ellenőrzéssel ugyanazt dönti, mint a számlázás — hálózat nélkül', function () {
    $checkId = (string) Str::uuid();
    DB::table('vies_checks')->insert([
        'id' => $checkId, 'tenant_id' => $this->tenant->id, 'vat_number' => 'DE123456789',
        'country' => 'DE', 'requested_at' => Carbon::now()->subDay(), 'valid' => true,
        'consultation_number' => 'WAPI-X', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);

    $decision = $this->engine->determine(($this->context)());

    expect($decision->treatment)->toBe(TaxTreatment::ReverseCharge)
        ->and($decision->viesCheckId)->toBe($checkId)
        ->and(DB::table('vies_checks')->count())->toBe(1);
});

it('egy „érvénytelen" ellenőrzés nem áll ki helyette: ugyanúgy ellenőrzésre vár', function () {
    DB::table('vies_checks')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'vat_number' => 'DE123456789',
        'country' => 'DE', 'requested_at' => Carbon::now()->subDay(), 'valid' => false,
        'consultation_number' => null, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);

    expect(fn () => $this->engine->determine(($this->context)()))->toThrow(UndeterminableTax::class);
});

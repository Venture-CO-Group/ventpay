<?php

declare(strict_types=1);

use App\Modules\Tax\Domain\Contracts\TaxRates;
use App\Modules\Tax\Domain\HomeRateAssumption;
use Illuminate\Database\QueryException;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/*
 * v1.36.0 (BACKLOG V7a-utó / V7b-utó (2), HUMAN-QUEUE #155 (1)): a `reduced`
 * kulcsfajta Magyarországon KÉT kulcs (5% és 18%). A fajta marad a kategória
 * (`standard`, `reduced`, `zero`, `exempt`); a `code` oszlop a fajtán belüli
 * finomítás (`reduced_5`, `reduced_18`). A kulcs továbbra is adat a táblában
 * (11. tiltás): a kód név, a százalékot a sor mondja.
 */
it('a két magyar kedvezményes kulcs egyszerre hatályban lehet — és mellettük a kód nélküli reduced is', function () {
    $this->loadTaxRate('HU', 'reduced', 500, code: 'reduced_5');
    $this->loadTaxRate('HU', 'reduced', 1_800, code: 'reduced_18');
    $this->loadTaxRate('HU', 'reduced', 500);

    expect($this->ownedTaxRates()->where('country', 'HU')->where('kind', 'reduced')->count())->toBe(3);
});

it('ugyanannak a kódnak két átfedő sora továbbra is ütközik — a kódon belül egy kulcs egy napon', function () {
    $this->loadTaxRate('HU', 'reduced', 1_800, '2020-01-01', code: 'reduced_18');

    expect(fn () => $this->loadTaxRate('HU', 'reduced', 1_700, '2026-07-01', code: 'reduced_18'))
        ->toThrow(QueryException::class, 'tax_rates_no_overlap');

    // A kulcsváltás alakja (szomszédos ablakok) a kódon belül is megy.
    $this->ownedTaxRates()->where('code', 'reduced_18')->update(['valid_to' => '2026-06-30']);
    $this->loadTaxRate('HU', 'reduced', 1_700, '2026-07-01', code: 'reduced_18');

    expect($this->ownedTaxRates()->where('code', 'reduced_18')->count())->toBe(2);
});

it('a kód a saját fajtáját finomítja: más fajta előtagja, nagybetű vagy üres utótag nem mehet be', function (string $kind, string $code) {
    expect(fn () => $this->loadTaxRate('HU', $kind, 500, code: $code))
        ->toThrow(QueryException::class, 'tax_rates_code_refines_kind');
})->with([
    'más fajta' => ['standard', 'reduced_5'],
    'nagybetű' => ['reduced', 'reduced_A'],
    'üres utótag' => ['reduced', 'reduced_'],
    'a fajta maga' => ['reduced', 'reduced'],
]);

it('a kulcs-kereső a kódot pontosan, a fajtát a kód nélküli sorra oldja fel — a meglévő `reduced` hivatkozás változatlan', function () {
    $five = $this->loadTaxRate('HU', 'reduced', 500, code: 'reduced_5');
    $eighteen = $this->loadTaxRate('HU', 'reduced', 1_800, code: 'reduced_18');
    $plain = $this->loadTaxRate('HU', 'reduced', 500);
    $this->loadTaxRate('HU', 'standard', 2_700);
    $rates = app(TaxRates::class);

    $found = $rates->inForce('HU', 'reduced_18', '2026-12-24');
    expect($found?->id)->toBe($eighteen)
        ->and($found?->rateBps)->toBe(1_800)
        ->and($found?->kind)->toBe('reduced')
        ->and($found?->code)->toBe('reduced_18')
        ->and($rates->inForce('HU', 'reduced_5', '2026-12-24')?->id)->toBe($five)
        ->and($rates->inForce('HU', 'reduced', '2026-12-24')?->id)->toBe($plain)
        ->and($rates->inForce('HU', 'reduced', '2026-12-24')?->code)->toBeNull()
        ->and($rates->inForce('HU', 'standard', '2026-12-24')?->rateBps)->toBe(2_700)
        // Nincs ilyen kód: nincs kulcs — semmi nem találgat.
        ->and($rates->inForce('HU', 'reduced_7', '2026-12-24'))->toBeNull()
        ->and($rates->inForce('AT', 'reduced_18', '2026-12-24'))->toBeNull();
});

it('kód nélküli reduced sor híján a `reduced` nem esik át egy kódos sorra (nem találgat az 5 és a 18 között)', function () {
    $this->loadTaxRate('HU', 'reduced', 500, code: 'reduced_5');
    $this->loadTaxRate('HU', 'reduced', 1_800, code: 'reduced_18');

    expect(app(TaxRates::class)->inForce('HU', 'reduced', '2026-12-24'))->toBeNull();
});

it('a betöltő --hu-reduced kapcsolóval a két magyar kedvezményes kulcsot is betölti, forrással; alapból nem', function () {
    $this->artisan('ventpay:load-tax-rates', ['--force' => true])->assertSuccessful();
    expect($this->ownedTaxRates()->where('kind', 'reduced')->count())->toBe(0);

    $this->artisan('ventpay:load-tax-rates', ['--force' => true, '--hu-reduced' => true])->assertSuccessful();

    expect($this->ownedTaxRates()->where('country', 'HU')->where('code', 'reduced_5')->value('rate_bps'))->toBe(500)
        ->and($this->ownedTaxRates()->where('country', 'HU')->where('code', 'reduced_18')->value('rate_bps'))->toBe(1_800)
        ->and((string) $this->ownedTaxRates()->where('code', 'reduced_18')->value('source'))->toContain('NEM SZAKMAI ADÓTANÁCSADÓI VÉLEMÉNY');

    // Másodszor: semmit nem ír felül.
    $this->artisan('ventpay:load-tax-rates', ['--force' => true, '--hu-reduced' => true])->assertSuccessful();
    expect($this->ownedTaxRates()->where('kind', 'reduced')->count())->toBe(2);
});

it('a belföldi feltevés kódonként hasonlít: egy külföldi kód nélküli `reduced` sor nem buktatja a --hu-reduced betöltést', function () {
    // Germany's 7% is an uncoded `reduced` row; Hungary's 5% is `reduced_5` — not the same rate, not compared.
    $this->loadTaxRate('DE', 'reduced', 700, '2026-01-01');

    $this->artisan('ventpay:load-tax-rates', ['--force' => true, '--hu-reduced' => true])->assertSuccessful();

    expect($this->ownedTaxRates()->where('country', 'HU')->where('code', 'reduced_5')->exists())->toBeTrue();

    // The same code abroad IS compared: a foreign reduced_18 above Hungary's would still be reported.
    expect(HomeRateAssumption::violations([
        (object) ['country' => 'HU', 'kind' => 'reduced', 'code' => 'reduced_18', 'rate_bps' => 1800, 'valid_from' => '2026-01-01', 'valid_to' => null],
        (object) ['country' => 'XX', 'kind' => 'reduced', 'code' => 'reduced_18', 'rate_bps' => 1900, 'valid_from' => '2026-01-01', 'valid_to' => null],
        (object) ['country' => 'DE', 'kind' => 'reduced', 'code' => null, 'rate_bps' => 700, 'valid_from' => '2026-01-01', 'valid_to' => null],
    ], 'HU'))->toHaveCount(1);
});

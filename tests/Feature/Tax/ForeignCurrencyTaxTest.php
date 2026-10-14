<?php

declare(strict_types=1);

use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\FxRateTooOld;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Rounding;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Tax\Domain\Contracts\TaxEngine;
use App\Modules\Tax\Domain\Evidence;
use App\Modules\Tax\Domain\EvidenceKind;
use App\Modules\Tax\Domain\TaxContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * Specifikáció 11 + 7: devizás bizonylaton a HUF ÁFA-érték a TELJESÍTÉS napi
 * árfolyamával számolódik, és a felhasznált jegyzés a bizonylathoz kötődik.
 *
 * A két modul itt és csak itt találkozik, és a találkozás iránya számít: az adó
 * a bizonylat devizájában dől el, a forintosítás utána jön. Fordítva — előbb
 * forintra váltva, majd adózva — két kerekítés lenne ugyanazon az összegen.
 */
beforeEach(function () {
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    Carbon::setTestNow(Carbon::parse('2026-04-10T09:00:00Z'));

    $this->ownedTaxRates()->insert([
        'id' => (string) Str::uuid(), 'country' => 'HU', 'kind' => 'standard', 'rate_bps' => 2_700,
        'valid_from' => '2020-01-01', 'valid_to' => null, 'source' => 'teszt',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    DB::table('fx_rates')->insert([
        'id' => (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => '402.37',
        'quote_date' => '2026-04-10', 'source' => 'mnb', 'fetched_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
});

afterEach(fn () => Carbon::setTestNow());

it('az ÁFA a bizonylat devizájában dől el, és utána forintosodik — EGY kerekítéssel', function () {
    $decision = app(TaxEngine::class)->determine(new TaxContext(
        customerCountry: 'HU',
        isBusiness: false,
        vatNumber: null,
        evidence: [
            new Evidence(EvidenceKind::BillingAddress, 'HU'),
            new Evidence(EvidenceKind::PaymentMethodCountry, 'HU'),
        ],
        amount: Money::of(10_000, new Currency('EUR', 2)),
        suppliedOn: '2026-04-10',
    ));

    // 100,00 € × 27% = 27,00 €.
    expect($decision->taxAmount->amountMinor)->toBe(2_700)
        ->and($decision->taxAmount->currency->code)->toBe('EUR');

    // A forintosítás az Fx modul dolga, a TELJESÍTÉS napjával, és a jegyzést
    // vissza is adja — a bizonylat ezt köti magához.
    $converted = app(Fx::class)->convert(
        $decision->taxAmount,
        new Currency('HUF', 0),
        '2026-04-10',
    );

    // 27,00 € × 402,37 = 10 863,99 Ft → 10 864 Ft.
    expect($converted->amount->amountMinor)->toBe(10_864)
        ->and($converted->rateIds())->toHaveCount(1);
});

it('az adó NEM a forintosított összegen számolódik — és ez KÉT FORINT különbség', function () {
    // Az előző változat 33,33 €-t használt, ahol a két sorrend történetesen
    // ugyanazt adja — vagyis a teszt zöld maradt volna akkor is, ha valaki
    // felcseréli őket. Egy őr, ami nem tud megbukni, dokumentáció.
    //
    // 10,01 € az első reális összeg, ahol a két kerekítés szétválik:
    //   helyes  : 10,01 € × 27% = 2,70 € → × 402,37 = 1 086 Ft
    //   fordítva: 10,01 € → 4 028 Ft   → × 27%     = 1 088 Ft
    $net = Money::of(1_001, new Currency('EUR', 2));
    $huf = new Currency('HUF', 0);

    $decision = app(TaxEngine::class)->determine(new TaxContext(
        customerCountry: 'HU',
        isBusiness: false,
        vatNumber: null,
        evidence: [
            new Evidence(EvidenceKind::BillingAddress, 'HU'),
            new Evidence(EvidenceKind::PaymentMethodCountry, 'HU'),
        ],
        amount: $net,
        suppliedOn: '2026-04-10',
    ));

    $fx = app(Fx::class);

    expect($decision->taxAmount->amountMinor)->toBe(270);

    $correct = $fx->convert($decision->taxAmount, $huf, '2026-04-10')->amount->amountMinor;

    expect($correct)->toBe(1_086);

    // A tiltott sorrend, kiszámolva: előbb forintosít, aztán adózik.
    $netInHuf = $fx->convert($net, $huf, '2026-04-10')->amount;
    $wrong = Rounding::halfUp($netInHuf->amountMinor, 2_700, 10_000);

    expect($wrong)->toBe(1_088)
        // A teszt lényege: a kettő NEM ugyanaz, tehát a fenti állítás mérhető.
        ->and($wrong)->not->toBe($correct);
});

it('árfolyam nélkül a forintosítás megtagad — az adó attól még eldől', function () {
    // A két modul függetlensége itt látszik: az adó megállapítása nem bukik el
    // azon, hogy egy árfolyam hiányzik, de a bizonylat nem állítható ki, amíg
    // a forintérték nincs meg. A kettő külön hiba, külön válasszal.
    $decision = app(TaxEngine::class)->determine(new TaxContext(
        customerCountry: 'HU',
        isBusiness: false,
        vatNumber: null,
        evidence: [
            new Evidence(EvidenceKind::BillingAddress, 'HU'),
            new Evidence(EvidenceKind::PaymentMethodCountry, 'HU'),
        ],
        amount: Money::of(10_000, new Currency('USD', 2)),
        suppliedOn: '2026-04-10',
    ));

    expect($decision->taxAmount->amountMinor)->toBe(2_700);

    expect(fn () => app(Fx::class)->convert(
        $decision->taxAmount,
        new Currency('HUF', 0),
        '2026-04-10',
    ))->toThrow(FxRateTooOld::class);
});

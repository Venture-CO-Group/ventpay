<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\CatalogueBrowse;
use App\Modules\Catalog\Domain\Contracts\PriceOverrides;
use App\Modules\Catalog\Domain\Contracts\PriceResolver;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\TaxBehavior;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * M7.4 (ADR 0008 1.): `prices.tax_behavior`, exclusive (default) or inclusive,
 * frozen with the published version; an override inherits its base price's.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->catalogue = app(Catalogue::class);
    $this->overrides = app(PriceOverrides::class);
    $this->resolver = app(PriceResolver::class);
    $this->eur = new Currency('EUR', 2);
    $this->huf = new Currency('HUF', 0);

    $this->draft = $this->catalogue->draftVersion($this->catalogue->createPlan('ventstudio', 'pro', 'Pro')->id);
});

it('az alapértelmezett viselkedés exclusive — a meglévő hívások nem változnak', function () {
    $price = $this->catalogue->addPrice($this->draft->id, $this->eur, 'month', PricingModel::Flat, Money::of(2_900, $this->eur));

    expect($price->taxBehavior)->toBe(TaxBehavior::Exclusive)
        ->and(DB::table('prices')->where('id', $price->id)->value('tax_behavior'))->toBe('exclusive');
});

it('az inclusive ár tárolódik, visszaolvasható, és auditált', function () {
    $price = $this->catalogue->addPrice($this->draft->id, $this->huf, 'month', PricingModel::Flat, Money::of(12_700, $this->huf), taxBehavior: TaxBehavior::Inclusive);
    $this->catalogue->publish($this->draft->id);

    expect($price->taxBehavior)->toBe(TaxBehavior::Inclusive)
        ->and($this->catalogue->priceFor($this->draft->id, 'HUF', 'month')->taxBehavior)->toBe(TaxBehavior::Inclusive)
        ->and(DB::table('audit_logs')->where('action', 'price.added')->where('resource_id', $price->id)->value('changes'))->toContain('inclusive');
});

it('az adatbázis csak a két értéket engedi, és a NOT NULL tartja', function () {
    $price = $this->catalogue->addPrice($this->draft->id, $this->eur, 'month', PricingModel::Flat, Money::of(2_900, $this->eur));

    $attempt = function (mixed $value) use ($price): bool {
        try {
            DB::transaction(fn () => DB::table('prices')->where('id', $price->id)->update(['tax_behavior' => $value]));

            return false;
        } catch (QueryException) {
            return true;
        }
    };

    expect($attempt('gross'))->toBeTrue()
        ->and($attempt(null))->toBeTrue()
        ->and($attempt('inclusive'))->toBeFalse();
});

it('a megjelentetett verzió ára viselkedésével együtt megváltoztathatatlan', function () {
    $price = $this->catalogue->addPrice($this->draft->id, $this->eur, 'month', PricingModel::Flat, Money::of(2_900, $this->eur));
    $this->catalogue->publish($this->draft->id);

    expect(fn () => DB::table('prices')->where('id', $price->id)->update(['tax_behavior' => 'inclusive']))->toThrow(QueryException::class);
});

it('a felülírás az alapár viselkedését örökli: inclusive alapár + ország-felülírás inclusive marad', function () {
    $price = $this->catalogue->addPrice($this->draft->id, $this->eur, 'month', PricingModel::PerUnit, Money::of(2_900, $this->eur), taxBehavior: TaxBehavior::Inclusive);
    $this->overrides->set($price->id, 'DE', Money::of(2_500, $this->eur));
    $this->catalogue->publish($this->draft->id);

    $de = $this->resolver->resolve($this->draft->id, 'EUR', 'month', 1, 'DE');
    $fr = $this->resolver->resolve($this->draft->id, 'EUR', 'month', 1, 'FR');

    expect($de->source->value)->toBe('override')
        ->and($de->price->amount?->amountMinor)->toBe(2_500)
        ->and($de->price->taxBehavior)->toBe(TaxBehavior::Inclusive)
        ->and($fr->price->taxBehavior)->toBe(TaxBehavior::Inclusive);
});

it('a böngésző-nézet is mutatja a viselkedést', function () {
    $this->catalogue->addPrice($this->draft->id, $this->eur, 'month', PricingModel::Flat, Money::of(2_900, $this->eur), taxBehavior: TaxBehavior::Inclusive);
    $this->catalogue->publish($this->draft->id);

    $plan = app(CatalogueBrowse::class)->plan($this->catalogue->version($this->draft->id)->planId);

    expect($plan->versions[0]->prices[0]->taxBehavior)->toBe('inclusive');
});

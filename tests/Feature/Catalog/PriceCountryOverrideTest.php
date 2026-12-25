<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\PriceOverrides;
use App\Modules\Catalog\Domain\Contracts\PriceResolver;
use App\Modules\Catalog\Domain\PlanVersionPublished;
use App\Modules\Catalog\Domain\PriceNotAvailable;
use App\Modules\Catalog\Domain\PriceOverrideRefused;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\Pricing\Tier;
use App\Modules\Catalog\Domain\ResolvedPrice;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * M7.3 (ADR 0008 3., 4.): country-level price overrides in the catalogue.
 *
 * The resolver is the ONE place a price is chosen: override, then the
 * currency's price. (The MNB fallback needs `fx_fallback_enabled`, which does
 * not exist yet — without it the answer is "no price", ADR 0008 4./4.)
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->catalogue = app(Catalogue::class);
    $this->overrides = app(PriceOverrides::class);
    $this->resolver = app(PriceResolver::class);

    $this->huf = new Currency('HUF', 0);
    $this->eur = new Currency('EUR', 2);

    $plan = $this->catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $this->draft = $this->catalogue->draftVersion($plan->id);
    $this->hufPrice = $this->catalogue->addPrice($this->draft->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $this->eurPrice = $this->catalogue->addPrice($this->draft->id, $this->eur, 'month', PricingModel::PerUnit, Money::of(2_900, $this->eur));
});

function override_publish(object $test): void
{
    $test->catalogue->publish($test->draft->id);
}

it('a felülírás az ország ára, a többi ország és a nincs-ország a deviza ára', function () {
    $this->overrides->set($this->eurPrice->id, 'DE', Money::of(2_500, $this->eur));
    override_publish($this);

    $de = $this->resolver->resolve($this->draft->id, 'EUR', 'month', 1, 'DE');
    $fr = $this->resolver->resolve($this->draft->id, 'EUR', 'month', 1, 'FR');
    $none = $this->resolver->resolve($this->draft->id, 'EUR', 'month', 1, null);

    expect($de)->toBeInstanceOf(ResolvedPrice::class)
        ->and($de->source->value)->toBe('override')
        ->and($de->price->amount?->amountMinor)->toBe(2_500)
        ->and($de->price->definition->amount?->amountMinor)->toBe(2_500)
        ->and($de->price->definition->model)->toBe(PricingModel::PerUnit)
        ->and($de->price->id)->toBe($this->eurPrice->id)
        ->and($de->country)->toBe('DE')
        ->and($de->overrideId)->not->toBeNull()
        ->and($fr->source->value)->toBe('currency')
        ->and($fr->price->amount?->amountMinor)->toBe(2_900)
        ->and($fr->overrideId)->toBeNull()
        ->and($fr->country)->toBeNull()
        ->and($none->source->value)->toBe('currency')
        ->and($none->price->amount?->amountMinor)->toBe(2_900);
});

it('a felülírás az ország ÉS a deviza ára — egy másik devizára nem hat', function () {
    $this->overrides->set($this->eurPrice->id, 'DE', Money::of(2_500, $this->eur));
    override_publish($this);

    $huf = $this->resolver->resolve($this->draft->id, 'HUF', 'month', 1, 'DE');

    expect($huf->source->value)->toBe('currency')->and($huf->price->amount?->amountMinor)->toBe(11_900);
});

it('nincs ár a devizában: PriceNotAvailable, fallback nélkül — a felülírás nem teremt árat', function () {
    $this->overrides->set($this->eurPrice->id, 'DE', Money::of(2_500, $this->eur));
    override_publish($this);

    expect(fn () => $this->resolver->resolve($this->draft->id, 'USD', 'month', 1, 'DE'))->toThrow(PriceNotAvailable::class)
        // The catch sites that existed before the resolver still catch it.
        ->and(fn () => $this->resolver->resolve($this->draft->id, 'USD', 'month', 1, null))->toThrow(InvalidArgumentException::class);
});

it('vázlat-verzióra nem old fel: a megjelentetés előtt nincs eladható ár', function () {
    expect(fn () => $this->resolver->resolve($this->draft->id, 'EUR', 'month', 1, 'DE'))->toThrow(InvalidArgumentException::class);
});

it('a set idempotens: ugyanaz az (ár, ország) egy sor, az utolsó összeg érvényes', function () {
    $first = $this->overrides->set($this->eurPrice->id, 'DE', Money::of(2_500, $this->eur));
    $again = $this->overrides->set($this->eurPrice->id, 'DE', Money::of(2_500, $this->eur));
    $changed = $this->overrides->set($this->eurPrice->id, 'DE', Money::of(2_400, $this->eur));

    expect(DB::table('price_country_overrides')->count())->toBe(1)
        ->and($again->id)->toBe($first->id)
        ->and($changed->id)->toBe($first->id)
        ->and($changed->amount->amountMinor)->toBe(2_400)
        ->and($this->overrides->forVersion($this->draft->id))->toHaveCount(1);
});

it('az írás auditált: set és remove', function () {
    $this->overrides->set($this->eurPrice->id, 'DE', Money::of(2_500, $this->eur));
    $this->overrides->remove($this->eurPrice->id, 'DE');

    $actions = DB::table('audit_logs')->whereIn('action', ['price_override.set', 'price_override.removed'])->orderBy('created_at')->pluck('action')->all();

    expect($actions)->toBe(['price_override.set', 'price_override.removed'])
        ->and(DB::table('price_country_overrides')->count())->toBe(0);
});

it('megjelentetett verzió árához nem szerkeszthető: se set, se remove', function () {
    $this->overrides->set($this->eurPrice->id, 'DE', Money::of(2_500, $this->eur));
    override_publish($this);

    expect(fn () => $this->overrides->set($this->eurPrice->id, 'AT', Money::of(2_000, $this->eur)))->toThrow(PlanVersionPublished::class)
        ->and(fn () => $this->overrides->set($this->eurPrice->id, 'DE', Money::of(1, $this->eur)))->toThrow(PlanVersionPublished::class)
        ->and(fn () => $this->overrides->remove($this->eurPrice->id, 'DE'))->toThrow(PlanVersionPublished::class);

    expect(DB::table('price_country_overrides')->count())->toBe(1);
});

it('az adatbázis is megtagadja a megjelentetett verzió felülírásának írását — nyers SQL-lel is', function () {
    $this->overrides->set($this->eurPrice->id, 'DE', Money::of(2_500, $this->eur));
    override_publish($this);

    $attempt = function (string $sql, array $bindings): string {
        try {
            DB::transaction(fn () => DB::statement($sql, $bindings));
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return 'no error';
    };

    expect($attempt(
        "insert into price_country_overrides (id, tenant_id, price_id, country, amount_minor, created_at, updated_at) values (?, ?, ?, 'AT', 1, now(), now())",
        [(string) Str::uuid(), $this->tenant->id, $this->eurPrice->id],
    ))->toBe('23514')
        ->and($attempt('update price_country_overrides set amount_minor = 1 where price_id = ?', [$this->eurPrice->id]))->toBe('23514')
        ->and($attempt('delete from price_country_overrides where price_id = ?', [$this->eurPrice->id]))->toBe('23514');
});

it('csak fix egységáron: sávos és mért árra, és más devizájú összegre elutasít', function () {
    $tiered = $this->catalogue->addPrice($this->draft->id, new Currency('USD', 2), 'month', PricingModel::TieredVolume, definition: PriceDefinition::tiered(
        PricingModel::TieredVolume, new Currency('USD', 2), [new Tier(null, 100, 0)],
    ));
    $metered = $this->catalogue->addPrice($this->draft->id, new Currency('GBP', 2), 'month', PricingModel::Metered, Money::of(1, new Currency('GBP', 2)), PriceDefinition::metered(Money::of(1, new Currency('GBP', 2)), 'calls'));

    expect(fn () => $this->overrides->set($tiered->id, 'DE', Money::of(1, new Currency('USD', 2))))->toThrow(PriceOverrideRefused::class)
        ->and(fn () => $this->overrides->set($metered->id, 'DE', Money::of(1, new Currency('GBP', 2))))->toThrow(PriceOverrideRefused::class)
        ->and(fn () => $this->overrides->set($this->eurPrice->id, 'DE', Money::of(100, $this->huf)))->toThrow(PriceOverrideRefused::class)
        ->and(DB::table('price_country_overrides')->count())->toBe(0);
});

it('ismeretlen ár azonosítója PriceOverrideRefused, nem általános kivétel', function () {
    expect(fn () => $this->overrides->set((string) Str::uuid(), 'DE', Money::of(1, $this->eur)))->toThrow(PriceOverrideRefused::class)
        ->and(fn () => $this->overrides->remove((string) Str::uuid(), 'DE'))->toThrow(PriceOverrideRefused::class);
});

it('az ország ISO-kód: kisbetűs normalizálódik, nem ország elutasított', function () {
    $ref = $this->overrides->set($this->eurPrice->id, 'de', Money::of(2_500, $this->eur));

    expect($ref->country)->toBe('DE')
        ->and(fn () => $this->overrides->set($this->eurPrice->id, 'ZZ', Money::of(1, $this->eur)))->toThrow(PriceOverrideRefused::class)
        ->and(fn () => $this->overrides->set($this->eurPrice->id, '10.0.0.1', Money::of(1, $this->eur)))->toThrow(PriceOverrideRefused::class);
});

it('a séma: egyedi (ár, ország), nagybetűs ország, nemnegatív összeg', function () {
    $this->overrides->set($this->eurPrice->id, 'DE', Money::of(2_500, $this->eur));

    $code = function (string $country, int $amount): string {
        try {
            DB::transaction(fn () => DB::insert(
                'insert into price_country_overrides (id, tenant_id, price_id, country, amount_minor, created_at, updated_at) values (?, ?, ?, ?, ?, now(), now())',
                [(string) Str::uuid(), $this->tenant->id, $this->eurPrice->id, $country, $amount],
            ));
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return 'no error';
    };

    expect($code('DE', 5))->toBe('23505')
        ->and($code('at', 5))->toBe('23514')
        ->and($code('AT', -1))->toBe('23514');
});

it('bérlő-szigorú: más bérlő nem látja, és nem írhat rá', function () {
    $this->overrides->set($this->eurPrice->id, 'DE', Money::of(2_500, $this->eur));
    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta Kft.', 'timezone' => 'UTC']);

    $this->context->bind($beta->id, Mode::Test);

    expect(DB::table('price_country_overrides')->count())->toBe(0)
        ->and(fn () => $this->overrides->set($this->eurPrice->id, 'AT', Money::of(1, $this->eur)))->toThrow(InvalidArgumentException::class);
});

it('mód-független: ugyanaz az ár látszik teszt- és éles világban (katalógus, ADR 0004)', function () {
    $this->overrides->set($this->eurPrice->id, 'DE', Money::of(2_500, $this->eur));
    override_publish($this);

    $this->context->bind($this->tenant->id, Mode::Live);

    expect($this->resolver->resolve($this->draft->id, 'EUR', 'month', 1, 'DE')->price->amount?->amountMinor)->toBe(2_500);
});

it('a feloldás nem N+1: tíz felülírás mellett is állandó számú lekérdezés', function () {
    foreach (['DE', 'AT', 'FR', 'IT', 'ES', 'NL', 'BE', 'PL', 'SK', 'RO'] as $i => $country) {
        $this->overrides->set($this->eurPrice->id, $country, Money::of(2_000 + $i, $this->eur));
    }
    override_publish($this);

    // One resolution first: the currency registry is read once per process.
    $this->resolver->resolve($this->draft->id, 'EUR', 'month', 1, 'AT');

    DB::enableQueryLog();
    $this->resolver->resolve($this->draft->id, 'EUR', 'month', 1, 'RO');
    $queries = count(DB::getQueryLog());
    DB::flushQueryLog();
    $this->resolver->resolve($this->draft->id, 'EUR', 'month', 1, 'DE');

    expect(count(DB::getQueryLog()))->toBe($queries)->and($queries)->toBeLessThanOrEqual(5);
});

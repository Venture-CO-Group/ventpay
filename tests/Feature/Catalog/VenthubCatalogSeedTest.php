<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A ventHub árulta katalógus (tulajdonosi döntés, 2026-12-27: a ventureco.app árai megerősítve): a ventSuite
 * csomagjai és az appok a `venthub` bérlőn, nettó EUR, havi és éves árral.
 */
function venthub_tenant(): Tenant
{
    return Tenant::query()->create(['slug' => 'venthub', 'name' => 'ventHub', 'timezone' => 'Europe/Budapest', 'default_currency' => 'HUF']);
}

/** @return list<array<string, string>> */
function venthub_rows(): array
{
    expect(Artisan::call('ventpay:seed-venthub-catalog', ['--json' => true]))->toBe(0);

    return json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
}

it('minden csomagból egy publikált verzió készül, havi és éves EUR árral, és a ventHub sorai ezekre mutatnak', function () {
    $tenant = venthub_tenant();
    $rows = venthub_rows();

    expect($rows)->toHaveCount(64)
        ->and(array_unique(array_column($rows, 'currency')))->toBe(['EUR']);

    app(TenantContext::class)->runFor($tenant->id, function () use ($rows) {
        $catalogue = app(Catalogue::class);
        $price = function (string $app, string $tier, string $interval) use ($rows, $catalogue): array {
            $row = array_values(array_filter($rows, fn ($r) => [$r['app'], $r['tier'], $r['interval']] === [$app, $tier, $interval]))[0];
            $price = $catalogue->priceFor($row['id'], 'EUR', $interval);

            return [$price->definition->model, $price->amount?->amountMinor, $row['unit'] ?? null];
        };

        // 449 € a month paid yearly is 5 388 € a year; paid monthly it is 539 €.
        expect($price('ventsuite', 'team', 'year'))->toBe([PricingModel::Flat, 538_800, null])
            ->and($price('ventsuite', 'team', 'month'))->toBe([PricingModel::Flat, 53_900, null])
            ->and($price('venttask', 'team', 'month'))->toBe([PricingModel::PerUnit, 800, 'person'])
            ->and($price('ventcookie', 'pro', 'year'))->toBe([PricingModel::PerUnit, 22_800, 'domain'])
            ->and($price('ventvault', 'personal', 'month'))->toBe([PricingModel::Flat, 400, null])
            ->and(DB::table('plans')->count())->toBe(32)
            ->and(DB::table('plan_versions')->whereNull('published_at')->count())->toBe(0);
    }, Mode::Test);
});

it('a ventWatch csomagjai a teljes korlátkészletet viszik (null = korlátlan, kapcsoló 0/1)', function () {
    $tenant = venthub_tenant();
    $rows = venthub_rows();
    // starter | growth | business; a kulcsok a ventWatch `Billing\Domain\Entitlement` enumjáé.
    $expected = [
        'topics.max' => [3, 10, 30],
        'mentions.monthly' => [10_000, 50_000, 250_000],
        'sources.tier' => [2, 3, 4],
        'social.owned.max' => [3, 10, 30],
        'social.reseller.enabled' => [0, 1, 1],
        'x.posts.monthly' => [0, 10_000, 50_000],
        'ai.tokens.monthly' => [100_000, 1_000_000, 5_000_000],
        'youtube.units.daily' => [0, 0, 0],
        'digests.daily.max' => [1, 3, 10],
        'crisis.enabled' => [0, 1, 1],
        'api.enabled' => [0, 1, 1],
        'client_accounts.max' => [0, 0, 3],
        'whitelabel.enabled' => [0, 0, 1],
        'retention.months' => [12, 24, 36],
        'backfill.months' => [0, 3, 12],
    ];
    ksort($expected);

    app(TenantContext::class)->runFor($tenant->id, function () use ($rows, $expected) {
        foreach (['starter', 'growth', 'business'] as $column => $tier) {
            $row = array_values(array_filter($rows, fn ($r) => [$r['app'], $r['tier']] === ['ventwatch', $tier]))[0];
            $features = app(Catalogue::class)->featuresFor($row['id']);
            ksort($features);

            expect($features)->toBe(array_map(fn (array $values): int => $values[$column], $expected));
        }
    }, Mode::Test);
});

it('idempotens: másodszor ugyanazokat a sorokat adja, új csomag és verzió nélkül', function () {
    $tenant = venthub_tenant();
    $first = venthub_rows();

    expect(venthub_rows())->toBe($first)
        ->and(app(TenantContext::class)->runFor($tenant->id, fn () => DB::table('plan_versions')->count(), Mode::Test))->toBe(32);
});

it('eltérő meglévő csomaghoz nem nyúl, és nem ad hiányos listát', function () {
    $tenant = venthub_tenant();
    app(TenantContext::class)->runFor($tenant->id, function () {
        $catalogue = app(Catalogue::class);
        $eur = app(Currencies::class)->get('EUR');
        $version = $catalogue->draftVersion($catalogue->createPlan('ventmail', 'starter', 'Starter')->id);
        $catalogue->addPrice($version->id, $eur, 'month', PricingModel::Flat, Money::of(9_900, $eur));
        $catalogue->publish($version->id);
    }, Mode::Test);

    expect(Artisan::call('ventpay:seed-venthub-catalog'))->toBe(1)
        ->and(Artisan::output())->toContain('ventmail/starter')->not->toContain('BILLING_PLANS_JSON');
});

it('bérlő nélkül nem hoz létre semmit', function () {
    $this->artisan('ventpay:seed-venthub-catalog')->assertFailed();

    expect(Tenant::query()->where('slug', 'venthub')->exists())->toBeFalse();
});

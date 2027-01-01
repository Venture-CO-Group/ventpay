<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A ventHub token-csomagjai: ventSign aláírás-csomagok és a ventStudio
 * AI-kreditje, nettó euróban (M6.11, M6.13, HUMAN-QUEUE #193).
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'venthub', 'name' => 'ventHub', 'timezone' => 'Europe/Budapest']);
    $this->inTenant = fn (Closure $do): mixed => app(TenantContext::class)->runFor($this->tenant->id, $do, Mode::Test);
    $this->rows = fn (): array => ($this->inTenant)(fn (): array => DB::table('token_packages as t')
        ->join('products as p', 'p.id', '=', 't.product_id')->join('token_package_prices as r', 'r.token_package_id', '=', 't.id')
        ->whereNotNull('t.published_at')->orderBy('p.key')->orderBy('t.token_count')
        ->get(['p.key as product', 't.token_count', 't.expires_after_days', 't.tax_rate_kind', 'r.amount_minor', 'r.currency'])
        ->map(fn (object $row): array => [$row->product, (int) $row->token_count, $row->expires_after_days, $row->tax_rate_kind, (int) $row->amount_minor, $row->currency])->all());
});

it('a termék csomagjai eladhatók lesznek, a leírt áron, és újrafuttatva nem változik semmi', function (string $product, array $expected) {
    $this->artisan('ventpay:seed-venthub-token-packages', ['product' => $product])->assertSuccessful();
    expect(($this->rows)())->toBe($expected);

    $this->artisan('ventpay:seed-venthub-token-packages', ['product' => $product])->assertSuccessful();
    expect(($this->rows)())->toBe($expected);
})->with([
    ['ventsign', [
        ['ventsign', 25, null, 'standard', 600, 'EUR'],
        ['ventsign', 100, null, 'standard', 1_900, 'EUR'],
        ['ventsign', 500, null, 'standard', 4_900, 'EUR'],
    ]],
    ['ventstudio', [
        ['ventstudio', 500, 365, 'standard', 900, 'EUR'],
        ['ventstudio', 2_500, 365, 'standard', 3_900, 'EUR'],
        ['ventstudio', 10_000, 365, 'standard', 12_900, 'EUR'],
    ]],
]);

it('próbafuttatásban nem ír; ismeretlen terméket nem fogad', function () {
    $this->artisan('ventpay:seed-venthub-token-packages', ['product' => 'ventsign', '--dry-run' => true])->expectsOutputToContain('would create')->assertSuccessful();
    $this->artisan('ventpay:seed-venthub-token-packages', ['product' => 'ventmail'])->assertFailed();

    expect(($this->inTenant)(fn (): int => DB::table('token_packages')->count()))->toBe(0);
});

it('az azonos feltételű piszkozatot közzéteszi', function () {
    ($this->inTenant)(fn () => app(TokenPackages::class)->create('ventsign', 'signatures_25', '25 signatures', 25, null, 'standard', Money::of(600, new Currency('EUR', 2))));

    $this->artisan('ventpay:seed-venthub-token-packages', ['product' => 'ventsign'])->assertSuccessful();
    expect(($this->rows)())->toHaveCount(3);
});

it('eltérő vagy leállított meglévő csomag mellett semmit nem ír, és hibával áll meg', function (string $name, int $tokens, int $cents, bool $stopped) {
    ($this->inTenant)(function () use ($name, $tokens, $cents, $stopped) {
        $packages = app(TokenPackages::class);
        $id = $packages->create('ventstudio', 'ai_credits_500', $name, $tokens, 365, 'standard', Money::of($cents, new Currency('EUR', 2)))->id;

        if ($stopped) {
            $packages->deactivate($id);
        }
    });

    $this->artisan('ventpay:seed-venthub-token-packages', ['product' => 'ventstudio'])->expectsOutputToContain('ventstudio/ai_credits_500')->assertFailed();
    expect(($this->rows)())->toBe([])->and(($this->inTenant)(fn (): int => DB::table('token_packages')->count()))->toBe(1);
})->with([
    'más ár' => ['500 AI credits', 500, 1_000, false],
    'más darabszám' => ['500 AI credits', 400, 900, false],
    'más név' => ['Visszatartott', 500, 900, false],
    'leállított piszkozat' => ['500 AI credits', 500, 900, true],
]);

it('ha a termék más adókulcs-fajtával árul, egyetlen csomag sem jön létre', function () {
    ($this->inTenant)(fn () => app(TokenPackages::class)->create('ventsign', 'egyedi', 'Egyedi', 5, null, 'reduced', Money::of(100, new Currency('EUR', 2))));

    $this->artisan('ventpay:seed-venthub-token-packages', ['product' => 'ventsign'])->expectsOutputToContain('Nothing was written')->assertFailed();
    expect(($this->inTenant)(fn (): int => DB::table('token_packages')->count()))->toBe(1);
});

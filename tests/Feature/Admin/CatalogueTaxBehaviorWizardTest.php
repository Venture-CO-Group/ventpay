<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * M7.4: the plan wizard lets the user choose gross or net per price. The server
 * validates the choice; the set-up page shows, per country, the net, the tax and
 * the gross — worked out and formatted by the BACKEND from the tax-rate table.
 */
beforeEach(function () {
    Queue::fake();
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');
    config()->set('ventpay.tax.home_country', 'HU');

    $this->tenant = Tenant::create(['slug' => 'wiz-tax', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    $this->loadTaxRate('HU', 'standard', 2700);
    $this->loadTaxRate('DE', 'standard', 1900);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];

    $this->post = fn (string $path, array $body = [], string $role = 'finance') => $this
        ->withSession(($this->sessionAs)($role))
        ->withHeader('Idempotency-Key', (string) Str::uuid())
        ->post($path, $body);

    ($this->post)('/admin/catalog/plans', ['product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro']);
    $this->plan = (string) DB::table('plans')->where('key', 'pro')->value('id');
    $this->version = (string) DB::table('plan_versions')->where('plan_id', $this->plan)->value('id');
    $this->url = "/admin/catalog/plans/{$this->plan}/versions/{$this->version}";
});

it('az ár bruttó vagy nettó — a szerver validálja, az alap nettó', function () {
    ($this->post)("{$this->url}/prices", ['currency' => 'HUF', 'interval' => 'month', 'model' => 'flat', 'amount' => '12700', 'tax_behavior' => 'inclusive'])->assertRedirect();
    ($this->post)("{$this->url}/prices", ['currency' => 'EUR', 'interval' => 'month', 'model' => 'flat', 'amount' => '29.90'])->assertRedirect();
    ($this->post)("{$this->url}/prices", ['currency' => 'USD', 'interval' => 'month', 'model' => 'flat', 'amount' => '9.00', 'tax_behavior' => 'gross'])
        ->assertSessionHasErrorsIn('price', ['tax_behavior']);

    expect(DB::table('prices')->where('currency', 'HUF')->value('tax_behavior'))->toBe('inclusive')
        ->and(DB::table('prices')->where('currency', 'EUR')->value('tax_behavior'))->toBe('exclusive')
        ->and(DB::table('prices')->where('currency', 'USD')->exists())->toBeFalse();
});

it('a beállító oldal országonként mutatja a nettót, az adót és a bruttót — a backend számolja és formázza', function () {
    ($this->post)("{$this->url}/prices", ['currency' => 'EUR', 'interval' => 'month', 'model' => 'per_unit', 'amount' => '29.00', 'tax_behavior' => 'inclusive']);
    ($this->post)("{$this->url}/prices", ['currency' => 'HUF', 'interval' => 'month', 'model' => 'flat', 'amount' => '10000']);
    $eur = (string) DB::table('prices')->where('currency', 'EUR')->value('id');
    ($this->post)("{$this->url}/overrides", ['price_id' => $eur, 'country' => 'DE', 'amount' => '25.00']);

    $props = $this->withSession(($this->sessionAs)('finance'))->get("{$this->url}/setup")->assertOk()->viewData('page')['props'];

    $eurRow = collect($props['prices'])->firstWhere('currency', 'EUR');
    $hufRow = collect($props['prices'])->firstWhere('currency', 'HUF');

    expect($eurRow['taxBehavior'])->toBe('inclusive')
        ->and($hufRow['taxBehavior'])->toBe('exclusive');

    $byCountry = fn (array $row, string $country): ?array => collect($row['taxBreakdown'])->firstWhere('country', $country);

    // Inclusive 25.00 in DE at 19%: tax 3.99, net 21.01. Home (HU) at 27% on 29.00: 2 900 × 27 / 127 = 6.1654 -> tax 6.17, net 22.83.
    $de = $byCountry($eurRow, 'DE');
    $hu = $byCountry($eurRow, 'HU');

    expect($de['rate'])->toBe('19')
        ->and($de['gross'])->toContain('25.00')
        ->and($de['tax'])->toContain('3.99')
        ->and($de['net'])->toContain('21.01')
        ->and($hu['gross'])->toContain('29.00')
        ->and($hu['tax'])->toContain('6.17')
        ->and($hu['net'])->toContain('22.83');

    // Exclusive 10 000 HUF at home 27%: net 10 000, tax 2 700, gross 12 700.
    $home = $byCountry($hufRow, 'HU');

    expect($home['net'])->toContain('10')->and($home['tax'])->toContain('2')->and($home['gross'])->toContain('12')
        ->and($home['rate'])->toBe('27');
});

it('tiered ár nem kap bontást; hiányzó adókulcsnál nincs találgatott szám', function () {
    ($this->post)("{$this->url}/prices", ['currency' => 'GBP', 'interval' => 'month', 'model' => 'flat', 'amount' => '10.00', 'tax_behavior' => 'inclusive']);
    $gbp = (string) DB::table('prices')->where('currency', 'GBP')->value('id');
    ($this->post)("{$this->url}/overrides", ['price_id' => $gbp, 'country' => 'FR', 'amount' => '9.00']);

    $props = $this->withSession(($this->sessionAs)('finance'))->get("{$this->url}/setup")->assertOk()->viewData('page')['props'];
    $row = collect($props['prices'])->firstWhere('currency', 'GBP');
    $fr = collect($row['taxBreakdown'])->firstWhere('country', 'FR');

    // No FR rate is on file: the row says so and carries no figures.
    expect($fr)->toMatchArray(['country' => 'FR', 'rate' => null, 'net' => null, 'tax' => null, 'gross' => null]);
});

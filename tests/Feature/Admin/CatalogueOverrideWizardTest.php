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
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * U7 / M7.3: the plan wizard's country-override step. The server validates it
 * (the screen only echoes the codes), the write is keyed and idempotent, and
 * the amount arrives as decimal text parsed with the CURRENCY's exponent.
 */
beforeEach(function () {
    Queue::fake();
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'wiz-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];

    $this->post = fn (string $path, array $body = [], string $role = 'finance', ?string $key = null) => $this
        ->withSession(($this->sessionAs)($role))
        ->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
        ->post($path, $body);

    ($this->post)('/admin/catalog/plans', ['product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro']);
    $this->plan = (string) DB::table('plans')->where('key', 'pro')->value('id');
    $this->version = (string) DB::table('plan_versions')->where('plan_id', $this->plan)->value('id');
    $this->url = "/admin/catalog/plans/{$this->plan}/versions/{$this->version}";

    ($this->post)("{$this->url}/prices", ['currency' => 'EUR', 'interval' => 'month', 'model' => 'per_unit', 'amount' => '29.90']);
    ($this->post)("{$this->url}/prices", ['currency' => 'HUF', 'interval' => 'month', 'model' => 'flat', 'amount' => '11900']);
    ($this->post)("{$this->url}/prices", ['currency' => 'USD', 'interval' => 'month', 'model' => 'metered', 'amount' => '1.00', 'meter_key' => 'calls']);
    $this->eur = (string) DB::table('prices')->where('currency', 'EUR')->value('id');
    $this->huf = (string) DB::table('prices')->where('currency', 'HUF')->value('id');
    $this->usd = (string) DB::table('prices')->where('currency', 'USD')->value('id');
});

it('a beállító oldal árai azonosítóval és felülírhatósági jelzéssel érkeznek, a felülírások formázva, országokkal', function () {
    ($this->post)("{$this->url}/overrides", ['price_id' => $this->eur, 'country' => 'DE', 'amount' => '24.50']);

    $props = $this->withSession(($this->sessionAs)('finance'))->get("{$this->url}/setup")->assertOk()->viewData('page')['props'];

    $eur = collect($props['prices'])->firstWhere('currency', 'EUR');
    $usd = collect($props['prices'])->firstWhere('currency', 'USD');

    expect($eur['id'])->toBe($this->eur)
        ->and($eur['overridable'])->toBeTrue()
        ->and($usd['overridable'])->toBeFalse()
        ->and($props['overrides'])->toHaveCount(1)
        ->and($props['overrides'][0])->toMatchArray(['priceId' => $this->eur, 'country' => 'DE'])
        ->and($props['overrides'][0]['amount'])->toBeString()->toContain('24')
        ->and($props['countries'])->toContain('DE', 'HU');
});

it('a felülírás lépés tizedes szöveget fogad, minor egységgé alakítja a deviza kitevőjével, auditál', function () {
    ($this->post)("{$this->url}/overrides", ['price_id' => $this->eur, 'country' => 'DE', 'amount' => '24.50'])->assertRedirect();
    ($this->post)("{$this->url}/overrides", ['price_id' => $this->huf, 'country' => 'AT', 'amount' => '9900'])->assertRedirect();

    $rows = DB::table('price_country_overrides')->orderBy('country')->get();

    expect($rows->pluck('amount_minor')->map(fn ($v) => (int) $v)->all())->toBe([9_900, 2_450])
        ->and($rows->pluck('country')->all())->toBe(['AT', 'DE'])
        ->and(DB::table('audit_logs')->where('action', 'price_override.set')->count())->toBe(2);
});

it('a lépés a szerveren validál: összeg-forma a deviza szerint, ország, ár-azonosító, sávos/mért ár', function () {
    $url = "{$this->url}/overrides";

    ($this->post)($url, ['price_id' => $this->eur, 'country' => 'DE', 'amount' => '24.505'])->assertSessionHasErrorsIn('override', ['amount']);
    ($this->post)($url, ['price_id' => $this->huf, 'country' => 'DE', 'amount' => '99.5'])->assertSessionHasErrorsIn('override', ['amount']);
    ($this->post)($url, ['price_id' => $this->eur, 'country' => 'ZZ', 'amount' => '1'])->assertSessionHasErrorsIn('override', ['country']);
    ($this->post)($url, ['price_id' => $this->eur, 'country' => '1.2.3.4', 'amount' => '1'])->assertSessionHasErrorsIn('override', ['country']);
    ($this->post)($url, ['price_id' => 'nem-uuid', 'country' => 'DE', 'amount' => '1'])->assertSessionHasErrorsIn('override', ['price_id']);
    ($this->post)($url, ['price_id' => $this->usd, 'country' => 'DE', 'amount' => '1'])->assertSessionHasErrorsIn('override', ['wizard' => 'invalid']);
    ($this->post)($url, ['price_id' => $this->eur, 'country' => 'DE', 'amount' => '-1'])->assertSessionHasErrorsIn('override', ['amount']);

    expect(DB::table('price_country_overrides')->count())->toBe(0);
});

it('az ismételt kulcs ugyanazt adja, és új kulccsal is ugyanaz a sor marad', function () {
    $key = (string) Str::uuid();
    $body = ['price_id' => $this->eur, 'country' => 'DE', 'amount' => '24.50'];

    ($this->post)("{$this->url}/overrides", $body, 'finance', $key);
    $again = ($this->post)("{$this->url}/overrides", $body, 'finance', $key);
    ($this->post)("{$this->url}/overrides", ['amount' => '24.00'] + $body);

    expect($again->headers->get('Idempotent-Replay'))->toBe('true')
        ->and(DB::table('price_country_overrides')->count())->toBe(1)
        ->and((int) DB::table('price_country_overrides')->value('amount_minor'))->toBe(2_400);
});

it('Idempotency-Key nélkül nincs írás, support nem írhat', function () {
    // The key set by the set-up requests sticks to the test case until flushed.
    $this->flushHeaders();

    $this->withSession(($this->sessionAs)('finance'))
        ->post("{$this->url}/overrides", ['price_id' => $this->eur, 'country' => 'DE', 'amount' => '1'])
        ->assertStatus(400);
    ($this->post)("{$this->url}/overrides", ['price_id' => $this->eur, 'country' => 'DE', 'amount' => '1'], 'support')->assertForbidden();

    expect(DB::table('price_country_overrides')->count())->toBe(0);
});

it('másik plan verziója alatt 404, és másik verzió ára nem címezhető', function () {
    ($this->post)('/admin/catalog/plans', ['product_key' => 'ventstudio', 'plan_key' => 'other', 'name' => 'Other']);
    $other = (string) DB::table('plans')->where('key', 'other')->value('id');
    $otherVersion = (string) DB::table('plan_versions')->where('plan_id', $other)->value('id');

    ($this->post)("/admin/catalog/plans/{$other}/versions/{$this->version}/overrides", ['price_id' => $this->eur, 'country' => 'DE', 'amount' => '1'])->assertNotFound();
    // The price belongs to ANOTHER version of this tenant: refused as an invalid step, nothing written.
    ($this->post)("/admin/catalog/plans/{$other}/versions/{$otherVersion}/overrides", ['price_id' => $this->eur, 'country' => 'DE', 'amount' => '1'])
        ->assertSessionHasErrorsIn('override', ['wizard' => 'invalid']);

    expect(DB::table('price_country_overrides')->count())->toBe(0);
});

it('a törlés lépés kulcsos, auditált, és a megjelentetett verzión nem megy', function () {
    ($this->post)("{$this->url}/overrides", ['price_id' => $this->eur, 'country' => 'DE', 'amount' => '24.50']);

    ($this->post)("{$this->url}/overrides/remove", ['price_id' => $this->eur, 'country' => 'DE'])->assertRedirect();
    expect(DB::table('price_country_overrides')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'price_override.removed')->count())->toBe(1);

    ($this->post)("{$this->url}/overrides", ['price_id' => $this->eur, 'country' => 'DE', 'amount' => '24.50']);
    ($this->post)("{$this->url}/publish");

    ($this->post)("{$this->url}/overrides", ['price_id' => $this->eur, 'country' => 'AT', 'amount' => '1'])
        ->assertSessionHasErrorsIn('override', ['wizard' => 'published']);
    ($this->post)("{$this->url}/overrides/remove", ['price_id' => $this->eur, 'country' => 'DE'])
        ->assertSessionHasErrorsIn('override', ['wizard' => 'published']);

    expect(DB::table('price_country_overrides')->count())->toBe(1);
});

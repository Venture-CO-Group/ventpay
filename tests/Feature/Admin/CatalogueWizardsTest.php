<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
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
 * A katalógus-varázslók (UI v2, U7): plan, kupon, token-csomag. Mindegyik a
 * MEGLÉVŐ Catalog Domain szerződéseket hívja; az írás `finance`-tól, auditált,
 * Idempotency-Key-es, és minden lépést a szerver validál. Összeg: tizedes
 * szöveg, a backend alakítja minor egységgé.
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

    $this->validate = fn (string $path, array $body = [], string $role = 'finance') => $this
        ->withSession(($this->sessionAs)($role))
        ->post($path, $body);

    // A plan with a draft version through the wizard's own first step.
    $this->draft = function (): array {
        ($this->post)('/admin/catalog/plans', ['product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro']);
        $plan = DB::table('plans')->where('key', 'pro')->first();
        $version = DB::table('plan_versions')->where('plan_id', $plan->id)->first();

        return [(string) $plan->id, (string) $version->id];
    };
});

// ---- plan ------------------------------------------------------------------

it('a plan-varázsló oldalai finance-tól olvashatók, support-nak tiltottak', function () {
    $this->withSession(($this->sessionAs)('finance'))->get('/admin/catalog/plans/new')->assertOk();
    $this->withSession(($this->sessionAs)('support'))->get('/admin/catalog/plans/new')->assertForbidden();
    $this->withSession(($this->sessionAs)('support'))->get('/admin/catalog/coupons/new')->assertForbidden();
    $this->withSession(($this->sessionAs)('support'))->get('/admin/catalog/token-packages/new')->assertForbidden();
});

it('az első lépés plant és vázlat-verziót hoz létre, auditálva, és a beállító oldalra visz', function () {
    $response = ($this->post)('/admin/catalog/plans', ['product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro']);

    $plan = DB::table('plans')->where('key', 'pro')->first();
    $version = DB::table('plan_versions')->where('plan_id', $plan->id)->first();

    expect($plan)->not->toBeNull()
        ->and((int) $version->version)->toBe(1)
        ->and($version->published_at)->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'plan.created')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'plan_version.drafted')->count())->toBe(1);

    $response->assertRedirect("/admin/catalog/plans/{$plan->id}/versions/{$version->id}/setup");
});

it('a plan-lépés a szerveren validál: kulcs-minta, kötelező név, duplikátum', function () {
    ($this->post)('/admin/catalog/plans', ['product_key' => 'Vent Studio', 'plan_key' => '', 'name' => ''])
        ->assertSessionHasErrorsIn('plan', ['product_key', 'plan_key', 'name']);

    expect(DB::table('plans')->count())->toBe(0);

    ($this->post)('/admin/catalog/plans', ['product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro']);
    ($this->post)('/admin/catalog/plans', ['product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro 2'])
        ->assertSessionHasErrorsIn('plan', ['wizard' => 'duplicate']);

    expect(DB::table('plans')->count())->toBe(1);
});

it('az ismételt kulcs ugyanazt a választ adja, és nem hoz létre második plant', function () {
    $key = (string) Str::uuid();
    $body = ['product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro'];

    $first = ($this->post)('/admin/catalog/plans', $body, 'finance', $key);
    $second = ($this->post)('/admin/catalog/plans', $body, 'finance', $key);

    expect($second->headers->get('Idempotent-Replay'))->toBe('true')
        ->and(DB::table('plans')->count())->toBe(1)
        ->and(DB::table('plan_versions')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'plan.created')->count())->toBe(1);

    // Ugyanaz a kulcs más kéréssel: ütközés.
    ($this->post)('/admin/catalog/plans', ['product_key' => 'ventstudio', 'plan_key' => 'other', 'name' => 'X'], 'finance', $key)
        ->assertStatus(422);
});

it('Idempotency-Key nélkül nincs írás, és support nem írhat', function () {
    $this->withSession(($this->sessionAs)('finance'))
        ->post('/admin/catalog/plans', ['product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro'])
        ->assertStatus(400);

    ($this->post)('/admin/catalog/plans', ['product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro'], 'support')->assertForbidden();
    ($this->post)('/admin/catalog/coupons', ['code' => 'X'], 'readonly')->assertForbidden();

    expect(DB::table('plans')->count())->toBe(0);
});

it('a beállító oldal a vázlatot, az árait és a deviza-opciókat adja', function () {
    [$plan, $version] = ($this->draft)();

    $props = $this->withSession(($this->sessionAs)('finance'))
        ->get("/admin/catalog/plans/{$plan}/versions/{$version}/setup")->assertOk()->viewData('page')['props'];

    expect($props['plan']['planKey'])->toBe('pro')
        ->and($props['version'])->toMatchArray(['id' => $version, 'version' => 1, 'published' => false])
        ->and($props['prices'])->toBe([])
        ->and(array_column($props['currencies'], 'code'))->toContain('HUF', 'EUR');
});

it('egy másik plan verziója nem nyitható meg az URL-ben', function () {
    [$plan, $version] = ($this->draft)();
    ($this->post)('/admin/catalog/plans', ['product_key' => 'ventstudio', 'plan_key' => 'other', 'name' => 'Other']);
    $other = (string) DB::table('plans')->where('key', 'other')->value('id');

    $this->withSession(($this->sessionAs)('finance'))->get("/admin/catalog/plans/{$other}/versions/{$version}/setup")->assertNotFound();
    ($this->post)("/admin/catalog/plans/{$other}/versions/{$version}/prices", ['currency' => 'HUF'])->assertNotFound();
});

it('az ár lépés tizedes szöveget fogad, a backend alakítja minor egységgé — float nélkül', function () {
    [$plan, $version] = ($this->draft)();

    ($this->post)("/admin/catalog/plans/{$plan}/versions/{$version}/prices", [
        'currency' => 'EUR', 'interval' => 'month', 'interval_count' => 1, 'model' => 'flat', 'amount' => '29.90',
    ])->assertRedirect();

    ($this->post)("/admin/catalog/plans/{$plan}/versions/{$version}/prices", [
        'currency' => 'HUF', 'interval' => 'year', 'model' => 'flat', 'amount' => '119000',
    ])->assertRedirect();

    $rows = DB::table('prices')->where('plan_version_id', $version)->orderBy('currency')->get();

    expect($rows->pluck('amount_minor')->map(fn ($v) => (int) $v)->all())->toBe([2_990, 119_000])
        ->and(DB::table('audit_logs')->where('action', 'price.added')->count())->toBe(2);
});

it('az ár lépés a szerveren validál: összeg-forma, modell-függő mezők, ismeretlen deviza', function () {
    [$plan, $version] = ($this->draft)();
    $url = "/admin/catalog/plans/{$plan}/versions/{$version}/prices";

    ($this->post)($url, ['currency' => 'EUR', 'interval' => 'month', 'model' => 'flat', 'amount' => '1.005'])
        ->assertSessionHasErrorsIn('price', ['amount']);
    ($this->post)($url, ['currency' => 'HUF', 'interval' => 'month', 'model' => 'flat', 'amount' => '119.5'])
        ->assertSessionHasErrorsIn('price', ['amount']);
    ($this->post)($url, ['currency' => 'ZZZ', 'interval' => 'month', 'model' => 'flat', 'amount' => '1'])
        ->assertSessionHasErrorsIn('price', ['currency']);
    ($this->post)($url, ['currency' => 'EUR', 'interval' => 'month', 'model' => 'package', 'amount' => '5'])
        ->assertSessionHasErrorsIn('price', ['package_size']);
    ($this->post)($url, ['currency' => 'EUR', 'interval' => 'month', 'model' => 'metered', 'amount' => '5'])
        ->assertSessionHasErrorsIn('price', ['meter_key']);
    ($this->post)($url, ['currency' => 'EUR', 'interval' => 'month', 'model' => 'tiered_graduated'])
        ->assertSessionHasErrorsIn('price', ['tiers']);
    ($this->post)($url, ['currency' => 'EUR', 'interval' => 'hour', 'model' => 'flat', 'amount' => '1'])
        ->assertSessionHasErrorsIn('price', ['interval']);

    expect(DB::table('prices')->count())->toBe(0);
});

it('a sávos ár a domain szabályain megy át: növekvő határok, csak az utolsó nyitott', function () {
    [$plan, $version] = ($this->draft)();
    $url = "/admin/catalog/plans/{$plan}/versions/{$version}/prices";

    ($this->post)($url, [
        'currency' => 'EUR', 'interval' => 'month', 'model' => 'tiered_graduated',
        'tiers' => [['up_to' => 10, 'unit_amount' => '5.00', 'flat_amount' => '10'], ['up_to' => null, 'unit_amount' => '2.50']],
    ])->assertRedirect();

    $tiers = DB::table('price_tiers')->orderBy('tier_order')->get();
    expect($tiers)->toHaveCount(2)
        ->and((int) $tiers[0]->unit_amount_minor)->toBe(500)
        ->and((int) $tiers[0]->flat_amount_minor)->toBe(1_000)
        ->and((int) $tiers[1]->unit_amount_minor)->toBe(250);

    ($this->post)($url, [
        'currency' => 'HUF', 'interval' => 'month', 'model' => 'tiered_volume',
        'tiers' => [['up_to' => null, 'unit_amount' => '5'], ['up_to' => 10, 'unit_amount' => '2']],
    ])->assertSessionHasErrorsIn('price', ['wizard' => 'invalid']);
});

it('ár nélküli verzió nem publikálható; ár után igen, és a publikált verzió befagy', function () {
    [$plan, $version] = ($this->draft)();

    ($this->post)("/admin/catalog/plans/{$plan}/versions/{$version}/publish")
        ->assertSessionHasErrorsIn('publish', ['wizard' => 'not_publishable']);
    expect(DB::table('plan_versions')->where('id', $version)->value('published_at'))->toBeNull();

    ($this->post)("/admin/catalog/plans/{$plan}/versions/{$version}/prices", ['currency' => 'HUF', 'interval' => 'month', 'model' => 'flat', 'amount' => '9900']);
    ($this->post)("/admin/catalog/plans/{$plan}/versions/{$version}/publish")->assertRedirect("/admin/catalog/plans/{$plan}");

    expect(DB::table('plan_versions')->where('id', $version)->value('published_at'))->not->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'plan_version.published')->count())->toBe(1);

    // Befagyott: újabb ár már nem kerülhet rá.
    ($this->post)("/admin/catalog/plans/{$plan}/versions/{$version}/prices", ['currency' => 'EUR', 'interval' => 'month', 'model' => 'flat', 'amount' => '1'])
        ->assertSessionHasErrorsIn('price', ['wizard' => 'published']);
    expect(DB::table('prices')->count())->toBe(1);

    // A beállító oldal a publikált verzióra a plan oldalára tereli.
    $this->withSession(($this->sessionAs)('finance'))->get("/admin/catalog/plans/{$plan}/versions/{$version}/setup")
        ->assertRedirect("/admin/catalog/plans/{$plan}");
});

it('a publikálás ismétlése ugyanazzal a kulccsal egyszer auditál', function () {
    [$plan, $version] = ($this->draft)();
    ($this->post)("/admin/catalog/plans/{$plan}/versions/{$version}/prices", ['currency' => 'HUF', 'interval' => 'month', 'model' => 'flat', 'amount' => '9900']);

    $key = (string) Str::uuid();
    ($this->post)("/admin/catalog/plans/{$plan}/versions/{$version}/publish", [], 'finance', $key);
    $again = ($this->post)("/admin/catalog/plans/{$plan}/versions/{$version}/publish", [], 'finance', $key);

    expect($again->headers->get('Idempotent-Replay'))->toBe('true')
        ->and(DB::table('audit_logs')->where('action', 'plan_version.published')->count())->toBe(1);
});

it('új verzió egy meglévő planra: a draftVersion szerződés, a következő számmal', function () {
    [$plan, $version] = ($this->draft)();
    ($this->post)("/admin/catalog/plans/{$plan}/versions/{$version}/prices", ['currency' => 'HUF', 'interval' => 'month', 'model' => 'flat', 'amount' => '9900']);
    ($this->post)("/admin/catalog/plans/{$plan}/versions/{$version}/publish");

    $response = ($this->post)("/admin/catalog/plans/{$plan}/versions");

    $v2 = DB::table('plan_versions')->where('plan_id', $plan)->where('version', 2)->first();
    expect($v2)->not->toBeNull();
    $response->assertRedirect("/admin/catalog/plans/{$plan}/versions/{$v2->id}/setup");

    ($this->post)("/admin/catalog/plans/{$plan}/versions", [], 'support')->assertForbidden();
});

// ---- coupon ----------------------------------------------------------------

it('a kupon-lépések külön-külön validálnak, és semmit nem írnak', function () {
    ($this->validate)('/admin/catalog/coupons/validate', ['step' => 'discount', 'kind' => 'percent', 'percent' => '0'])
        ->assertSessionHasErrorsIn('coupon', ['percent']);
    ($this->validate)('/admin/catalog/coupons/validate', ['step' => 'discount', 'kind' => 'amount', 'amount' => '5', 'currency' => ''])
        ->assertSessionHasErrorsIn('coupon', ['currency']);
    ($this->validate)('/admin/catalog/coupons/validate', ['step' => 'terms', 'duration' => 'repeating'])
        ->assertSessionHasErrorsIn('coupon', ['duration_in_periods']);

    ($this->validate)('/admin/catalog/coupons/validate', ['step' => 'discount', 'kind' => 'percent', 'percent' => '12.5'])->assertSessionHasNoErrors();
    ($this->validate)('/admin/catalog/coupons/validate', ['step' => 'terms', 'duration' => 'once'])->assertSessionHasNoErrors();
    ($this->validate)('/admin/catalog/coupons/validate', ['step' => 'review', 'code' => 'bad code'])->assertSessionHasErrorsIn('coupon', ['code']);

    expect(DB::table('coupons')->count())->toBe(0);
    ($this->validate)('/admin/catalog/coupons/validate', ['step' => 'discount'], 'support')->assertForbidden();
});

it('a százalékos kupon a tizedes százalékot bázisponttá alakítja a backenden', function () {
    ($this->post)('/admin/catalog/coupons', [
        'code' => 'SPRING_12', 'kind' => 'percent', 'percent' => '12.5',
        'duration' => 'repeating', 'duration_in_periods' => 3, 'max_redemptions' => 100, 'stackable' => true,
    ])->assertRedirect('/admin/catalog/coupons');

    $row = DB::table('coupons')->where('code', 'SPRING_12')->first();

    expect((int) $row->percent_bp)->toBe(1_250)
        ->and($row->amount_minor)->toBeNull()
        ->and((int) $row->duration_in_periods)->toBe(3)
        ->and(DB::table('audit_logs')->where('action', 'coupon.created')->count())->toBe(1);
});

it('az összegkupon tizedes összegét a deviza kitevőjével alakítja', function () {
    ($this->post)('/admin/catalog/coupons', [
        'code' => 'FIVER', 'kind' => 'amount', 'amount' => '5.00', 'currency' => 'EUR', 'duration' => 'once',
    ])->assertRedirect('/admin/catalog/coupons');

    $row = DB::table('coupons')->where('code', 'FIVER')->first();
    expect((int) $row->amount_minor)->toBe(500)->and($row->currency)->toBe('EUR');
});

it('a kupon írása validál: hibás kód, duplikátum, idegen plan, lejárat', function () {
    ($this->post)('/admin/catalog/coupons', ['code' => 'lower case', 'kind' => 'percent', 'percent' => '10', 'duration' => 'once'])
        ->assertSessionHasErrorsIn('coupon', ['code']);
    ($this->post)('/admin/catalog/coupons', ['code' => 'OK', 'kind' => 'percent', 'percent' => '100.01', 'duration' => 'once'])
        ->assertSessionHasErrorsIn('coupon', ['percent']);
    ($this->post)('/admin/catalog/coupons', ['code' => 'OK', 'kind' => 'percent', 'percent' => '10', 'duration' => 'once', 'plan_id' => (string) Str::uuid()])
        ->assertSessionHasErrorsIn('coupon', ['plan_id']);

    ($this->post)('/admin/catalog/coupons', ['code' => 'DUP', 'kind' => 'percent', 'percent' => '10', 'duration' => 'once']);
    ($this->post)('/admin/catalog/coupons', ['code' => 'DUP', 'kind' => 'percent', 'percent' => '20', 'duration' => 'once'])
        ->assertSessionHasErrorsIn('coupon', ['wizard' => 'duplicate']);

    expect(DB::table('coupons')->count())->toBe(1);
});

it('a kupon ismétlése ugyanazzal a kulccsal egy kupont hoz létre', function () {
    $key = (string) Str::uuid();
    $body = ['code' => 'ONCE', 'kind' => 'percent', 'percent' => '10', 'duration' => 'once'];

    ($this->post)('/admin/catalog/coupons', $body, 'finance', $key);
    $again = ($this->post)('/admin/catalog/coupons', $body, 'finance', $key);

    expect($again->headers->get('Idempotent-Replay'))->toBe('true')->and(DB::table('coupons')->count())->toBe(1);
});

// ---- token package ---------------------------------------------------------

it('a csomag-lépések külön-külön validálnak, és semmit nem írnak', function () {
    ($this->validate)('/admin/catalog/token-packages/validate', ['step' => 'identity', 'product_key' => 'X Y', 'package_key' => '', 'name' => ''])
        ->assertSessionHasErrorsIn('package', ['product_key', 'package_key', 'name']);
    ($this->validate)('/admin/catalog/token-packages/validate', ['step' => 'tokens', 'token_count' => 0, 'tax_rate_kind' => 'nope'])
        ->assertSessionHasErrorsIn('package', ['token_count', 'tax_rate_kind']);
    ($this->validate)('/admin/catalog/token-packages/validate', ['step' => 'price', 'amount' => '0'])
        ->assertSessionHasErrorsIn('package', ['amount']);
    ($this->validate)('/admin/catalog/token-packages/validate', ['step' => 'price', 'amount' => '1990'])->assertSessionHasNoErrors();

    expect(DB::table('token_packages')->count())->toBe(0);
});

it('a csomag vázlatként jön létre, auditálva; a publikálás külön, kérésre megy', function () {
    $body = [
        'product_key' => 'ventai', 'package_key' => 'pack_1k', 'name' => '1000 tokens', 'token_count' => 1_000,
        'expires_after_days' => 365, 'tax_rate_kind' => 'standard', 'amount' => '1990',
    ];

    ($this->post)('/admin/catalog/token-packages', $body)->assertRedirect('/admin/catalog/token-packages');

    $row = DB::table('token_packages')->where('key', 'pack_1k')->first();
    expect($row->published_at)->toBeNull()
        ->and((int) $row->token_count)->toBe(1_000)
        ->and(DB::table('audit_logs')->where('action', 'token_package.created')->count())->toBe(1);

    ($this->post)("/admin/catalog/token-packages/{$row->id}/publish")->assertRedirect('/admin/catalog/token-packages');
    expect(DB::table('token_packages')->where('id', $row->id)->value('published_at'))->not->toBeNull();

    // Befagyott: a második publikálás refuse-ol.
    ($this->post)("/admin/catalog/token-packages/{$row->id}/publish")->assertSessionHasErrorsIn('package', ['wizard' => 'published']);
});

it('a csomag a „rögtön publikálom” jelölővel egy kérésben jön létre és kerül forgalomba', function () {
    ($this->post)('/admin/catalog/token-packages', [
        'product_key' => 'ventai', 'package_key' => 'pack_2k', 'name' => '2000', 'token_count' => 2_000,
        'tax_rate_kind' => 'standard', 'amount' => '3490', 'publish' => true,
    ])->assertRedirect('/admin/catalog/token-packages');

    expect(DB::table('token_packages')->where('key', 'pack_2k')->value('published_at'))->not->toBeNull();
});

it('a csomag írása validál: csak az árult devizák, forint-tört nem fér, vegyes adókulcs-fajta, duplikátum', function () {
    $base = ['product_key' => 'ventai', 'package_key' => 'pack_1k', 'name' => 'P', 'token_count' => 10, 'tax_rate_kind' => 'standard', 'amount' => '1990'];

    ($this->post)('/admin/catalog/token-packages', ['amount' => '19.90'] + $base)->assertSessionHasErrorsIn('package', ['amount']);
    ($this->post)('/admin/catalog/token-packages', ['expires_after_days' => 0] + $base)->assertSessionHasErrorsIn('package', ['expires_after_days']);
    ($this->post)('/admin/catalog/token-packages', ['currency' => 'USD'] + $base)->assertSessionHasErrorsIn('package', ['currency']);
    ($this->post)('/admin/catalog/token-packages', ['currency' => 'EUR', 'amount' => '19.905'] + $base)->assertSessionHasErrorsIn('package', ['amount']);

    ($this->post)('/admin/catalog/token-packages', $base)->assertRedirect();
    ($this->post)('/admin/catalog/token-packages', ['package_key' => 'pack_2k', 'tax_rate_kind' => 'reduced'] + $base)
        ->assertSessionHasErrorsIn('package', ['wizard' => 'mixed_rate_kind']);
    ($this->post)('/admin/catalog/token-packages', ['name' => 'Again'] + $base)
        ->assertSessionHasErrorsIn('package', ['wizard' => 'duplicate']);

    expect(DB::table('token_packages')->count())->toBe(1);
});

it('eurós csomag: a varázsló felkínálja a devizát, és az összeget annak tizedeseivel olvassa', function () {
    $props = $this->withSession(($this->sessionAs)('finance'))->get('/admin/catalog/token-packages/new')->assertOk()->viewData('page')['props'];
    expect($props['currencies'])->toBe(['HUF', 'EUR']);

    ($this->validate)('/admin/catalog/token-packages/validate', ['step' => 'price', 'currency' => 'EUR', 'amount' => '19.90'])->assertSessionHasNoErrors();

    ($this->post)('/admin/catalog/token-packages', [
        'product_key' => 'ventstudio', 'package_key' => 'credits', 'name' => 'C', 'token_count' => 10,
        'tax_rate_kind' => 'standard', 'currency' => 'EUR', 'amount' => '19.90',
    ])->assertRedirect('/admin/catalog/token-packages');

    $price = DB::table('token_package_prices')->first();
    expect((int) $price->amount_minor)->toBe(1_990)->and($price->currency)->toBe('EUR');
});

it('a csomag ismétlése ugyanazzal a kulccsal egy csomagot hoz létre', function () {
    $key = (string) Str::uuid();
    $body = ['product_key' => 'ventai', 'package_key' => 'pack_1k', 'name' => 'P', 'token_count' => 10, 'tax_rate_kind' => 'standard', 'amount' => '1990'];

    ($this->post)('/admin/catalog/token-packages', $body, 'finance', $key);
    $again = ($this->post)('/admin/catalog/token-packages', $body, 'finance', $key);

    expect($again->headers->get('Idempotent-Replay'))->toBe('true')->and(DB::table('token_packages')->count())->toBe(1);
    expect(app(TokenPackages::class)->browse(null, 10)->packages)->toHaveCount(1);
});

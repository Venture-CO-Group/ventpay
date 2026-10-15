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
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

uses(RebuildsSchemaWithoutTransaction::class);

/**
 * A katalógus-varázslók írásai kivezetett bérlőn tilosak (az árak pénzmozgató
 * adatok, mint a többi admin-írás): RFC 7807, és semmi nem íródik. Külön fájl,
 * mert a kivezetés jelzőjét az OWNER kapcsolat írja, ami tranzakció nélküli
 * sémát kér.
 */
it('a kivezetett bérlőn a katalógus-írások tiltottak, és semmit nem írnak', function (string $path, array $body) {
    Queue::fake();
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $tenant = Tenant::create(['slug' => 'wizoff-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($tenant->id, Mode::Test);
    DB::connection('pgsql_owner')->table('tenants')->where('id', $tenant->id)->update(['offboarded_at' => now()]);

    $this->withSession([
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['finance']),
        AdminScope::SESSION_KEY => $tenant->id,
    ])->withHeader('Idempotency-Key', (string) Str::uuid())->post($path, $body)->assertStatus(409);

    expect(DB::table('coupons')->count() + DB::table('plans')->count() + DB::table('token_packages')->count())->toBe(0);
})->with([
    'plan' => ['/admin/catalog/plans', ['product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro']],
    'kupon' => ['/admin/catalog/coupons', ['code' => 'X', 'kind' => 'percent', 'percent' => '10', 'duration' => 'once']],
    'csomag' => ['/admin/catalog/token-packages', ['product_key' => 'ventai', 'package_key' => 'p', 'name' => 'P', 'token_count' => 1, 'tax_rate_kind' => 'standard', 'amount' => '100']],
]);

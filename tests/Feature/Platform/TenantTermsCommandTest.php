<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantTermsStore;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A bérlő saját ÁSZF-je (tulajdonosi döntés D5, 2026-10-26): cím, verzió és
 * elfogadó mondat bérlőnként; üresen a `VENTPAY_TERMS_URL` marad érvényben.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'vemoa', 'name' => 'Vemoa', 'timezone' => 'Europe/Budapest']);
});

function tenant_terms(string $tenantId): mixed
{
    return app(TenantContext::class)->runFor($tenantId, fn () => app(TenantTermsStore::class)->current(), Mode::Test);
}

it('rögzíti a bérlő ÁSZF-jét és auditálja', function () {
    $this->artisan('ventpay:set-tenant-terms', ['tenant' => 'vemoa', '--url' => 'https://vemoa.app/aszf', '--terms-version' => '2026-10-26'])
        ->assertSuccessful();

    $terms = tenant_terms($this->tenant->id);

    expect($terms->url)->toBe('https://vemoa.app/aszf')
        ->and($terms->version)->toBe('2026-10-26')
        ->and($terms->acceptanceText)->toBeNull();

    $audit = app(TenantContext::class)->runFor($this->tenant->id, fn () => DB::table('audit_logs')->where('action', 'tenant.terms_changed')->first(), Mode::Test);
    expect($audit)->not->toBeNull()->and($audit->changes)->toContain('https://vemoa.app/aszf');
});

it('felülírja, és --clear-rel visszaadja a globálisnak', function () {
    $this->artisan('ventpay:set-tenant-terms', ['tenant' => 'vemoa', '--url' => 'https://vemoa.app/aszf', '--terms-version' => '1'])->assertSuccessful();
    $this->artisan('ventpay:set-tenant-terms', ['tenant' => 'vemoa', '--url' => 'https://vemoa.app/aszf-2', '--terms-version' => '2'])->assertSuccessful();

    expect(tenant_terms($this->tenant->id)->version)->toBe('2');

    $this->artisan('ventpay:set-tenant-terms', ['tenant' => 'vemoa', '--clear' => true])->assertSuccessful();

    expect(tenant_terms($this->tenant->id))->toBeNull();
});

it('elutasítja a nem https címet, a hiányzó verziót, a :url nélküli mondatot és az ismeretlen bérlőt', function (array $args) {
    $this->artisan('ventpay:set-tenant-terms', $args)->assertFailed();

    expect(tenant_terms($this->tenant->id))->toBeNull();
})->with([
    'http' => [['tenant' => 'vemoa', '--url' => 'http://vemoa.app/aszf', '--terms-version' => '1']],
    'nem URL' => [['tenant' => 'vemoa', '--url' => 'javascript:alert(1)', '--terms-version' => '1']],
    'verzió nélkül' => [['tenant' => 'vemoa', '--url' => 'https://vemoa.app/aszf']],
    'rossz verzió' => [['tenant' => 'vemoa', '--url' => 'https://vemoa.app/aszf', '--terms-version' => 'a b']],
    ':url nélkül' => [['tenant' => 'vemoa', '--url' => 'https://vemoa.app/aszf', '--terms-version' => '1', '--text' => 'Elfogadom.']],
    'ismeretlen bérlő' => [['tenant' => 'nincs', '--url' => 'https://vemoa.app/aszf', '--terms-version' => '1']],
    'markdown-kitörés' => [['tenant' => 'vemoa', '--url' => 'https://a.hu/x)[y](https://evil.example', '--terms-version' => '1']],
    'túl hosszú mondat' => [['tenant' => 'vemoa', '--url' => 'https://vemoa.app/'.str_repeat('a', 300), '--terms-version' => '1', '--text' => ':url '.str_repeat('a', 990)]],
]);

it('a bérlő ÁSZF-je a többi bérlőnek nem látszik (RLS)', function () {
    $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'timezone' => 'UTC']);
    $this->artisan('ventpay:set-tenant-terms', ['tenant' => 'vemoa', '--url' => 'https://vemoa.app/aszf', '--terms-version' => '1'])->assertSuccessful();

    expect(tenant_terms($other->id))->toBeNull()
        ->and(app(TenantContext::class)->runFor($other->id, fn () => DB::table('tenant_terms')->count(), Mode::Test))->toBe(0);
});

it('az ÁSZF-csere auditsora mindkét világból látszik (az auditnapló közös)', function () {
    config()->set('ventpay.live.payments', true);

    $this->artisan('ventpay:set-tenant-terms', ['tenant' => 'vemoa', '--url' => 'https://vemoa.app/aszf', '--terms-version' => '1'])->assertSuccessful();

    $count = fn (Mode $mode) => app(TenantContext::class)->runFor($this->tenant->id, fn () => DB::table('audit_logs')->where('action', 'tenant.terms_changed')->count(), $mode);

    expect($count(Mode::Test))->toBe(1)->and($count(Mode::Live))->toBe(1);
});

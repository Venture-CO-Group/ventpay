<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantReturnOrigins;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\ReturnOrigin;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * A bérlő visszatérési címeinek engedélylistája (`tenant_return_urls`, Connect
 * V5a; ADR 0012 4., 7.; V4a security review S2; a #151 feltétel nélküli
 * előfeltétele). Világonként külön lista: az élő fizetés nem térhet vissza egy
 * staging-originre. Üres lista = minden visszatérési cím elutasítva, mindkét
 * világban.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'vemoa', 'name' => 'Vemoa', 'timezone' => 'Europe/Budapest']);
});

/** @return list<string> */
function return_origins(string $tenantId, Mode $mode = Mode::Test): array
{
    return app(TenantContext::class)->runFor(
        $tenantId,
        fn () => array_map(fn (ReturnOrigin $o): string => $o->value(), app(TenantReturnOrigins::class)->all()),
        $mode,
    );
}

function return_allowed(string $tenantId, string $url, Mode $mode = Mode::Test): bool
{
    return app(TenantContext::class)->runFor($tenantId, fn () => app(TenantReturnOrigins::class)->allows($url), $mode);
}

it('felveszi és elveszi az originöket, kanonikus alakban, auditálva', function () {
    $this->artisan('ventpay:set-tenant-return-urls', ['tenant' => 'vemoa', '--add' => ['https://Book.Vemoa.App/', 'com.vemoa.business://onboarding']])
        ->assertSuccessful();

    expect(return_origins($this->tenant->id))->toBe(['com.vemoa.business://onboarding', 'https://book.vemoa.app']);

    $this->artisan('ventpay:set-tenant-return-urls', ['tenant' => 'vemoa', '--remove' => ['https://book.vemoa.app']])->assertSuccessful();

    expect(return_origins($this->tenant->id))->toBe(['com.vemoa.business://onboarding']);

    $audits = app(TenantContext::class)->runFor($this->tenant->id, fn () => DB::table('audit_logs')
        ->where('action', 'tenant.return_urls_changed')->orderBy('created_at')->pluck('changes')->all(), Mode::Test);

    expect($audits)->toHaveCount(2)
        ->and($audits[0])->toContain('https://book.vemoa.app')
        ->and($audits[0])->toContain('test');
});

it('ugyanaz az origin kétszer felvéve egy sor, és az idegen origin elvétele nem hiba', function () {
    $this->artisan('ventpay:set-tenant-return-urls', ['tenant' => 'vemoa', '--add' => ['https://vemoa.app']])->assertSuccessful();
    $this->artisan('ventpay:set-tenant-return-urls', ['tenant' => 'vemoa', '--add' => ['https://vemoa.app:443']])->assertSuccessful();
    $this->artisan('ventpay:set-tenant-return-urls', ['tenant' => 'vemoa', '--remove' => ['https://other.app']])->assertSuccessful();

    expect(return_origins($this->tenant->id))->toBe(['https://vemoa.app']);
});

it('egy rossz bejegyzés az egész parancsot elutasítja, és semmit nem ír', function (array $add) {
    $this->artisan('ventpay:set-tenant-return-urls', ['tenant' => 'vemoa', '--add' => $add])->assertFailed();

    expect(return_origins($this->tenant->id))->toBe([])
        ->and(app(TenantContext::class)->runFor($this->tenant->id, fn () => DB::table('audit_logs')->where('action', 'tenant.return_urls_changed')->count(), Mode::Test))->toBe(0);
})->with([
    'http' => [['https://vemoa.app', 'http://vemoa.app']],
    'útvonal' => [['https://vemoa.app/booking']],
    'javascript' => [['javascript://vemoa.app']],
    'helyettesítő' => [['https://*.vemoa.app']],
]);

it('az ismeretlen bérlőt és az üres parancsot elutasítja', function () {
    $this->artisan('ventpay:set-tenant-return-urls', ['tenant' => 'nincs', '--add' => ['https://vemoa.app']])->assertFailed();
    $this->artisan('ventpay:set-tenant-return-urls', ['tenant' => 'vemoa'])->assertFailed();
});

it('legfeljebb húsz origin egy világban', function () {
    $many = array_map(fn (int $i): string => "https://a{$i}.vemoa.app", range(1, 21));

    $this->artisan('ventpay:set-tenant-return-urls', ['tenant' => 'vemoa', '--add' => $many])->assertFailed();

    expect(return_origins($this->tenant->id))->toBe([]);
});

it('világonként külön lista: a tesztvilág originje az élő világban nem érvényes', function () {
    $this->artisan('ventpay:set-tenant-return-urls', ['tenant' => 'vemoa', '--add' => ['https://staging.vemoa.app']])->assertSuccessful();
    $this->artisan('ventpay:set-tenant-return-urls', ['tenant' => 'vemoa', '--add' => ['https://vemoa.app'], '--live' => true])->assertSuccessful();

    expect(return_origins($this->tenant->id, Mode::Test))->toBe(['https://staging.vemoa.app'])
        ->and(return_origins($this->tenant->id, Mode::Live))->toBe(['https://vemoa.app'])
        ->and(return_allowed($this->tenant->id, 'https://staging.vemoa.app/ok', Mode::Live))->toBeFalse()
        ->and(return_allowed($this->tenant->id, 'https://vemoa.app/ok', Mode::Test))->toBeFalse();
});

it('a lista a többi bérlőnek nem látszik (RLS)', function () {
    $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'timezone' => 'UTC']);
    $this->artisan('ventpay:set-tenant-return-urls', ['tenant' => 'vemoa', '--add' => ['https://vemoa.app']])->assertSuccessful();

    expect(return_origins($other->id))->toBe([])
        ->and(return_allowed($other->id, 'https://vemoa.app/ok'))->toBeFalse()
        ->and(app(TenantContext::class)->runFor($other->id, fn () => DB::table('tenant_return_urls')->count(), Mode::Test))->toBe(0);
});

it('egy cím akkor engedett, ha az originje — séma, hoszt, port — pontosan a listán van', function (string $url, bool $allowed) {
    $this->artisan('ventpay:set-tenant-return-urls', ['tenant' => 'vemoa', '--add' => ['https://vemoa.app', 'com.vemoa.business://onboarding']])->assertSuccessful();

    expect(return_allowed($this->tenant->id, $url))->toBe($allowed);
})->with([
    ['https://vemoa.app/booking/1/paid?x=1', true],
    ['https://VEMOA.app:443/ok', true],
    ['com.vemoa.business://onboarding/done', true],
    ['https://vemoa.app:8443/ok', false],
    ['https://book.vemoa.app/ok', false],
    ['https://vemoa.app.evil.test/ok', false],
    ['https://vemoa.app@evil.test/ok', false],
    ['https://evil.test\\@vemoa.app/ok', false],
    ['http://vemoa.app/ok', false],
    ['com.vemoa.business://other', false],
]);

it('üres listával semmi nem engedett', function () {
    expect(return_allowed($this->tenant->id, 'https://vemoa.app/ok'))->toBeFalse();
});

it('a --list kiírja a világ listáját', function () {
    $this->artisan('ventpay:set-tenant-return-urls', ['tenant' => 'vemoa', '--add' => ['https://vemoa.app']])->assertSuccessful();

    $this->artisan('ventpay:set-tenant-return-urls', ['tenant' => 'vemoa', '--list' => true])
        ->expectsOutputToContain('https://vemoa.app')
        ->assertSuccessful();
});

it('review: az adatbázis is elutasítja a pont nélküli sémát és a böngésző-trambulint', function (string $origin) {
    expect(fn () => app(TenantContext::class)->runFor($this->tenant->id, fn () => DB::table('tenant_return_urls')->insert([
        'tenant_id' => $this->tenant->id, 'livemode' => false, 'origin' => $origin, 'created_at' => now(),
    ]), Mode::Test))->toThrow(QueryException::class);
})->with([['vemoa://onboarding'], ['x-safari-https.a://vemoa.app'], ['googlechrome.x://vemoa.app']]);

it('review: a lista és az auditsora egy tranzakció — ha az audit bukik, a lista sem változik', function () {
    $real = app(AuditLog::class);
    app()->instance(AuditLog::class, new class($real) implements AuditLog
    {
        public function __construct(private readonly AuditLog $inner) {}

        public function record(string $action, string $resourceType, ?string $resourceId, AuditActor $actor, ?array $changes = null): void
        {
            $this->inner->record($action, $resourceType, $resourceId, $actor, $changes);
        }

        public function recordChange(string $action, string $resourceType, ?string $resourceId, AuditActor $actor, array $before, array $after): void
        {
            throw new RuntimeException('audit down');
        }
    });

    expect(fn () => $this->artisan('ventpay:set-tenant-return-urls', ['tenant' => 'vemoa', '--add' => ['https://book.vemoa.app']])->run())
        ->toThrow(RuntimeException::class);
    expect(return_origins($this->tenant->id))->toBe([]);
});

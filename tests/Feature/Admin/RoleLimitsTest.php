<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\RoleLimits;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * U9 (ADR 0005): a szerepkör-limitek. Tenantonkénti, HUF-ban, egész
 * minor egységben; szerkeszteni csak az `owner` tud, auditálva, idempotencia-
 * kulccsal. Sor nélkül a limit 0 (fail-closed), az `owner`-nek sora sincs.
 */
beforeEach(function () {
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'lim-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->other = Tenant::create(['slug' => 'lim-beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role, ?string $tenantId = null): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $tenantId ?? $this->tenant->id,
    ];

    $this->set = fn (string $role, array $body, string $as = 'owner', ?string $key = null, ?string $tenantId = null) => $this
        ->withSession(($this->sessionAs)($as, $tenantId))
        ->withHeaders($key === '' ? [] : ['Idempotency-Key' => $key ?? (string) Str::uuid()])
        ->post("/admin/settings/role-limits/{$role}", $body);
});

it('az oldal csak az owneré, és a négy szerepkört listázza — sor nélkül 0-val', function () {
    $this->withSession(($this->sessionAs)('admin'))->get('/admin/settings/role-limits')->assertForbidden();

    $this->withSession(($this->sessionAs)('owner'))->get('/admin/settings/role-limits')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('RoleLimits')
            ->has('limits', 4)
            ->where('limits.0.role', 'admin')
            ->where('limits.0.perTransactionMinor', 0)
            ->where('limits.0.configured', false)
            ->where('currency', 'HUF')
            ->where('thresholdMinor', 100_000)
            ->etc());
});

it('az owner beállít egy limitet: auditálva, a régi és az új értékkel', function () {
    ($this->set)('finance', ['per_transaction_limit_minor' => 50_000, 'daily_limit_minor' => 120_000])->assertRedirect('/admin/settings/role-limits');

    $row = DB::table('role_limits')->where('role', 'finance')->first();
    expect((int) $row->per_transaction_limit_minor)->toBe(50_000)
        ->and((int) $row->daily_limit_minor)->toBe(120_000)
        ->and($row->currency)->toBe('HUF')
        ->and($row->updated_by_sub)->toBe('sso-anna')
        ->and($row->tenant_id)->toBe($this->tenant->id);

    $audit = DB::table('audit_logs')->where('action', 'role_limit.changed')->first();
    expect($audit->actor_id)->toBe('sso-anna')
        ->and($audit->resource_id)->toBe('finance')
        ->and(json_decode((string) $audit->changes, true))->toMatchArray(['per_transaction_limit_minor' => [0, 50_000]]);

    // Egy másik tenantot nem érint.
    expect(DB::table('role_limits')->where('tenant_id', $this->other->id)->count())->toBe(0);
});

it('nem owner nem írhat limitet (admin, finance sem)', function (string $role) {
    ($this->set)('finance', ['per_transaction_limit_minor' => 1, 'daily_limit_minor' => 1], $role)->assertForbidden();

    expect(DB::table('role_limits')->count())->toBe(0);
})->with(['admin', 'finance', 'support', 'readonly']);

it('az owner limitje nem szerkeszthető, és ismeretlen szerepkörnek sincs', function (string $role) {
    ($this->set)($role, ['per_transaction_limit_minor' => 1, 'daily_limit_minor' => 1])->assertNotFound();

    expect(DB::table('role_limits')->count())->toBe(0);
})->with(['owner', 'superuser']);

it('Idempotency-Key nélkül nincs írás', function () {
    ($this->set)('finance', ['per_transaction_limit_minor' => 1, 'daily_limit_minor' => 1], 'owner', '')->assertStatus(400);

    expect(DB::table('role_limits')->count())->toBe(0);
});

it('ugyanaz a kulcs egyszer ír és auditál', function () {
    $key = (string) Str::uuid();
    $body = ['per_transaction_limit_minor' => 40_000, 'daily_limit_minor' => 40_000];

    ($this->set)('support', $body, 'owner', $key)->assertRedirect();
    ($this->set)('support', $body, 'owner', $key)->assertRedirect();

    expect(DB::table('audit_logs')->where('action', 'role_limit.changed')->count())->toBe(1);
});

it('csak egész, nem negatív összeg — float, szöveg és napi < tranzakciós elutasítva', function (array $body) {
    ($this->set)('finance', $body)->assertSessionHasErrors();

    expect(DB::table('role_limits')->count())->toBe(0);
})->with([
    'float' => [['per_transaction_limit_minor' => 100.5, 'daily_limit_minor' => 500]],
    'string' => [['per_transaction_limit_minor' => 'sok', 'daily_limit_minor' => 500]],
    'negative' => [['per_transaction_limit_minor' => -1, 'daily_limit_minor' => 500]],
    'daily below per-transaction' => [['per_transaction_limit_minor' => 1_000, 'daily_limit_minor' => 999]],
    'missing daily' => [['per_transaction_limit_minor' => 1_000]],
    'beyond bigint' => [['per_transaction_limit_minor' => 1, 'daily_limit_minor' => '9223372036854775808']],
]);

it('a limit tenantonkénti: a másik tenant olvasása nem látja', function () {
    ($this->set)('finance', ['per_transaction_limit_minor' => 70_000, 'daily_limit_minor' => 70_000]);

    $context = app(TenantContext::class);
    $mine = $context->runFor($this->tenant->id, fn () => app(RoleLimits::class)->effective(['finance']), Mode::Test);
    $theirs = $context->runFor($this->other->id, fn () => app(RoleLimits::class)->effective(['finance']), Mode::Test);

    expect($mine->perTransactionMinor)->toBe(70_000)
        // Sor nélkül: 0, fail-closed.
        ->and($theirs->perTransactionMinor)->toBe(0)
        ->and($theirs->dailyMinor)->toBe(0);
});

it('több szerepkörnél a legmagasabb rangú szerepkör sora számít; az owner-nek nincs limitje', function () {
    $limits = app(RoleLimits::class);
    ($this->set)('admin', ['per_transaction_limit_minor' => 90_000, 'daily_limit_minor' => 90_000]);
    ($this->set)('finance', ['per_transaction_limit_minor' => 20_000, 'daily_limit_minor' => 20_000]);

    expect($limits->effective(['finance', 'admin'])->perTransactionMinor)->toBe(90_000)
        ->and($limits->effective(['finance'])->perTransactionMinor)->toBe(20_000)
        ->and($limits->effective(['owner', 'finance']))->toBeNull()
        // Ismeretlen vagy üres szerepkör: 0, soha nem "korlátlan".
        ->and($limits->effective([])->perTransactionMinor)->toBe(0)
        ->and($limits->effective(['wizard'])->perTransactionMinor)->toBe(0);
});

it('a napi számláló: egy nap, egy ember — a foglalás a limiten megáll, a felszabadítás visszaad', function () {
    $limits = app(RoleLimits::class);

    expect($limits->reserve('sso-anna', 60_000, 100_000))->toBeTrue()
        ->and($limits->reserve('sso-anna', 40_000, 100_000))->toBeTrue()
        ->and($limits->reserve('sso-anna', 1, 100_000))->toBeFalse()
        ->and($limits->usedToday('sso-anna'))->toBe(100_000)
        // Másik ember külön számol.
        ->and($limits->reserve('sso-bela', 100_000, 100_000))->toBeTrue();

    $limits->release('sso-anna', 40_000);

    expect($limits->usedToday('sso-anna'))->toBe(60_000)
        ->and($limits->reserve('sso-anna', 40_000, 100_000))->toBeTrue();
});

it('a napi számláló budapesti napra számol', function () {
    $limits = app(RoleLimits::class);
    Carbon::setTestNow('2026-10-14 21:30:00'); // UTC: 23:30 Budapest, 14-e

    $limits->reserve('sso-anna', 10, 100);
    expect(DB::table('role_limit_usages')->value('day'))->toBe('2026-10-14');

    Carbon::setTestNow('2026-10-14 22:30:00'); // UTC: 00:30 Budapest, 15-e
    expect($limits->usedToday('sso-anna'))->toBe(0);

    Carbon::setTestNow();
});

it('HUMAN-QUEUE #128: a napi alapérték 500 000 Ft, az új migráció csak a régi alapértéket emeli', function () {
    $now = now();
    $row = fn (string $tenantId, string $role, int $perTransaction, int $daily) => [
        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'role' => $role, 'currency' => 'HUF',
        'per_transaction_limit_minor' => $perTransaction, 'daily_limit_minor' => $daily,
        'created_at' => $now, 'updated_at' => $now,
    ];

    // Két tenant, mindkettő a régi alapértékkel; az egyiken az owner már átállított egyet.
    foreach ([$this->tenant, $this->other] as $tenant) {
        app(TenantContext::class)->bind($tenant->id, Mode::Test);
        DB::table('role_limits')->insert([
            $row($tenant->id, 'admin', 100_000, 100_000),
            $row($tenant->id, 'finance', 100_000, 100_000),
            $row($tenant->id, 'support', 40_000, 40_000),
            $row($tenant->id, 'readonly', 100_000, 250_000),
        ]);
    }

    (require base_path('database/migrations/2026_11_27_100000_raise_the_default_daily_role_limit.php'))->up();

    foreach ([$this->tenant, $this->other] as $tenant) {
        app(TenantContext::class)->bind($tenant->id, Mode::Test);
        $daily = DB::table('role_limits')->pluck('daily_limit_minor', 'role')->map(fn ($v) => (int) $v)->all();

        expect($daily)->toEqual(['admin' => 500_000, 'finance' => 500_000, 'support' => 40_000, 'readonly' => 250_000])
            ->and((int) DB::table('role_limits')->where('role', 'admin')->value('per_transaction_limit_minor'))->toBe(100_000);
    }
});

it('a beállítatlan szerepkör űrlapja az alapértéket ajánlja, a kikényszerített limit 0 marad', function () {
    $this->withSession(($this->sessionAs)('owner'))->get('/admin/settings/role-limits')
        ->assertInertia(fn (Assert $page) => $page
            ->where('defaultPerTransactionMinor', 100_000)
            ->where('defaultDailyMinor', 500_000)
            ->where('limits.0.dailyMinor', 0)
            ->where('limits.0.configured', false)
            ->etc());
});

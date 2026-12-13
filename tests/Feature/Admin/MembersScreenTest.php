<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\Contracts\MembershipAdmin;
use App\Modules\Identity\Domain\LastOwnerGuard;
use App\Modules\Identity\Domain\LastOwnerProtected;
use App\Modules\Identity\Domain\MemberChange;
use App\Modules\Identity\Domain\MemberReason;
use App\Modules\Identity\Domain\MemberRole;
use App\Modules\Identity\Domain\MembershipAdminUnavailable;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * U9 (ADR 0006): a taglista read-only tükör — az igazság a ventSSO. A tükör
 * nem ír; az üzemeltetői csapat írása a `/admin/team` (TeamScreenTest, v1.34.0).
 * Az utolsó owner védelme a ventSSO-nál (`owner_protected`) és a `LastOwnerGuard`-on áll.
 */
beforeEach(function () {
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'mem-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->other = Tenant::create(['slug' => 'mem-beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role, ?string $tenantId = null): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', 'anna@alpha.test', 'Anna', [$role]),
        AdminScope::SESSION_KEY => $tenantId ?? $this->tenant->id,
    ];

    $this->member = fn (string $tenantId, string $sub, array $roles, string $name = 'Tag') => app(TenantContext::class)->runFor($tenantId, fn () => DB::table('workspace_members')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'sso_sub' => $sub, 'email' => Str::slug($name).'@example.test',
        'name' => $name, 'roles' => json_encode($roles), 'last_seen_at' => '2026-10-14 09:00:00',
        'created_at' => now(), 'updated_at' => now(),
    ]), Mode::Test);
});

it('a lista az admin szerepkörtől látható, alatta nem (személyes adat)', function (string $role, int $status) {
    $this->withSession(($this->sessionAs)($role))->get('/admin/members')->assertStatus($status);
})->with([['owner', 200], ['admin', 200], ['finance', 403], ['support', 403], ['readonly', 403]]);

it('a tenant tagjait mutatja D2-címkékkel, a ventSSO-alanyt nem; másik tenant tagja nem látszik', function () {
    ($this->member)($this->tenant->id, 'sso-1', ['owner'], 'Olga');
    ($this->member)($this->tenant->id, 'sso-2', ['admin', 'finance'], 'Ádám');
    ($this->member)($this->tenant->id, 'sso-3', ['support'], 'Sára');
    ($this->member)($this->other->id, 'sso-9', ['owner'], 'Idegen');

    $page = $this->withSession(($this->sessionAs)('admin'))->get('/admin/members')
        ->assertOk()
        ->assertInertia(fn (Assert $p) => $p
            ->component('Members')
            ->has('members', 3)
            ->where('source', 'mirror')
            ->where('writable', false)
            ->etc())
        ->viewData('page')['props'];

    $byName = collect($page['members'])->keyBy('name');

    expect($byName['Olga']['roleLabels'])->toBe(['super_admin'])
        ->and($byName['Ádám']['roleLabels'])->toBe(['billing_admin'])
        ->and($byName['Sára']['roleLabels'])->toBe(['billing_viewer'])
        ->and($byName['Olga']['email'])->toBe('olga@example.test')
        ->and($byName['Olga']['lastSeenAt'])->toBe('2026-10-14')
        ->and($byName->has('Idegen'))->toBeFalse()
        ->and(json_encode($page))->not->toContain('sso-1')->not->toContain('sso_sub');
});

it('nincs írási végpont: meghívó, szerepkör, eltávolítás útvonal sem létezik', function () {
    foreach (['invite', 'role', 'remove', 'deactivate'] as $verb) {
        $this->withSession(($this->sessionAs)('owner'))->withHeader('Idempotency-Key', (string) Str::uuid())
            ->post("/admin/members/{$verb}", [])->assertStatus(404);
    }
    $this->withSession(($this->sessionAs)('owner'))->withHeader('Idempotency-Key', (string) Str::uuid())
        ->post('/admin/members', ['email' => 'x@example.test'])->assertStatus(405);
});

it('a tenant-váltás felveszi a belépő embert a tükörbe (idempotensen), a szerepköreivel', function () {
    $select = fn () => $this->withSession(['ventpay.admin.tenant' => $this->other->id] + ($this->sessionAs)('admin', $this->other->id))
        ->post('/admin/tenant', ['tenant' => $this->tenant->id]);

    $select()->assertRedirect('/admin');
    $select()->assertRedirect('/admin');

    $row = DB::table('workspace_members')->where('tenant_id', $this->tenant->id)->get();
    expect($row)->toHaveCount(1)
        ->and($row[0]->sso_sub)->toBe('sso-anna')
        ->and(json_decode((string) $row[0]->roles, true))->toBe(['admin'])
        // Csak a kötött tenantba.
        ->and(DB::table('workspace_members')->where('tenant_id', $this->other->id)->count())->toBe(0);
});

it('UTOLSÓ OWNER: a guard az ÉLŐ owner-listából számol, és megtagadja a lefokozást és az eltávolítást', function () {
    $guard = new LastOwnerGuard;

    // Az egyetlen owner.
    expect(fn () => $guard->assertDemotable(['sso-1'], 'sso-1', ['admin']))->toThrow(LastOwnerProtected::class)
        ->and(fn () => $guard->assertDemotable(['sso-1'], 'sso-1', []))->toThrow(LastOwnerProtected::class)
        // Üres élő lista: nem tudjuk, ki owner — megtagad (fail-closed).
        ->and(fn () => $guard->assertDemotable([], 'sso-1', ['admin']))->toThrow(LastOwnerProtected::class);

    // Van másik owner, vagy az owner szerepkör marad, vagy nem owner a célpont.
    $guard->assertDemotable(['sso-1', 'sso-2'], 'sso-1', ['admin']);
    $guard->assertDemotable(['sso-1'], 'sso-1', ['owner', 'finance']);
    $guard->assertDemotable(['sso-1'], 'sso-7', []);
    expect(true)->toBeTrue();
});

it('bekötés nélkül a MembershipAdmin null-implementáció: minden írás MembershipAdminUnavailable, az utolsó owner védelme előtt is', function () {
    foreach (['organization_id', 'client_id', 'client_secret'] as $key) {
        config()->set("ventpay.identity.membership.{$key}", null);
    }
    app()->forgetInstance(MembershipAdmin::class);

    $admin = app(MembershipAdmin::class);
    $change = new MemberChange('42', MemberReason::AccessReview, 'k');

    expect(fn () => $admin->invite('x@example.test', MemberRole::Admin, $change))->toThrow(MembershipAdminUnavailable::class)
        ->and(fn () => $admin->changeRole('11', MemberRole::Admin, $change))->toThrow(MembershipAdminUnavailable::class)
        ->and(fn () => $admin->deactivate('11', $change))->toThrow(MembershipAdminUnavailable::class)
        ->and(fn () => $admin->reactivate('11', $change))->toThrow(MembershipAdminUnavailable::class);
});

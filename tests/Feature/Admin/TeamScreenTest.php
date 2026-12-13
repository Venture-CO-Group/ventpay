<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\Contracts\MembershipAdmin;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\RefreshesSchema;
use Tests\Support\FakeVentSsoMemberApi as Api;

uses(RefreshesSchema::class);

/**
 * A ventPay üzemeltető szervezetének csapata (ventSSO v1.15 tagkezelő API,
 * HUMAN-QUEUE #126): lista, meghívás, szerepkör, deaktiválás, újraaktiválás.
 * owner/admin szerepkörnek; az írás ventSSO-ba megy `on_behalf_of`-fal és
 * `reason`-nel, a ventPay auditjába egy zárt okkóddal — szabad szöveg nélkül.
 */
beforeEach(function () {
    $this->withoutVite();
    $this->api = Api::install();

    $this->tenant = Tenant::create(['slug' => 'team-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role = 'admin', string $sub = '42'): array => [
        RequireAdminSession::SIGNED_IN_AT => time(),
        RequireAdminSession::SESSION_KEY => new SsoIdentity($sub, 'anna@alpha.test', 'Anna', [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];

    $this->post = fn (string $path, array $body = [], string $role = 'admin', ?string $key = null) => $this
        ->withSession(($this->sessionAs)($role))
        ->withHeaders(['Idempotency-Key' => $key ?? (string) Str::uuid()])
        ->post($path, $body);

    $this->audit = fn () => DB::table('audit_logs')->where('tenant_id', $this->tenant->id)->where('resource_type', 'operator_member')->orderBy('created_at')->get();
});

it('a csapat-oldal owner és admin szerepkörnek látszik, alatta nem (személyes adat)', function (string $role, int $status) {
    $this->api->answer(200, ['data' => [], 'meta' => ['last_page' => 1]]);

    $this->withSession(($this->sessionAs)($role))->get('/admin/team')->assertStatus($status);
})->with([['owner', 200], ['admin', 200], ['finance', 403], ['support', 403], ['readonly', 403]]);

it('a ventSSO tagjait mutatja; az owner sora nem kezelhető', function () {
    $this->api->answer(200, ['data' => [
        Api::member('11', 'owner', 'active', 'Olga'),
        Api::member('12', 'admin', 'active', 'Ádám'),
        Api::member('13', 'member', 'suspended', 'Sára'),
    ], 'meta' => ['last_page' => 1]]);

    $props = $this->withSession(($this->sessionAs)())->get('/admin/team')
        ->assertOk()
        ->assertInertia(fn (Assert $p) => $p
            ->component('Team')
            ->where('configured', true)
            ->where('unavailable', false)
            ->has('members', 3)
            ->has('reasons')
            ->etc())
        ->viewData('page')['props'];

    $byName = collect($props['members'])->keyBy('name');

    expect($byName['Olga']['canManage'])->toBeFalse()
        ->and($byName['Ádám']['canManage'])->toBeTrue()
        ->and($byName['Ádám']['id'])->toBe('12')
        ->and($byName['Sára']['status'])->toBe('suspended')
        ->and(array_column($props['reasons'], 'code'))->toContain('new_colleague');
});

it('nincs bekötve: a lap megjelenik, configured=false, üres lista, hívás nélkül', function () {
    config()->set('ventpay.identity.membership.client_secret', null);
    app()->forgetInstance(MembershipAdmin::class);

    $this->withSession(($this->sessionAs)())->get('/admin/team')
        ->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('configured', false)->where('members', [])->etc());

    expect($this->api->apiCalls())->toBe([]);
});

it('ha a ventSSO nem elérhető, a lap 200, unavailable=true — nem 500', function () {
    $this->api->answer(503);

    $this->withSession(($this->sessionAs)())->get('/admin/team')
        ->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('unavailable', true)->where('members', [])->etc());
});

it('meghívás: a belépett admin ventSSO-alanya megy on_behalf_of-ként, a reason zárt okból épül, és az audit egy sor', function () {
    $this->api->answer(201, ['data' => ['id' => '5', 'role' => 'admin', 'status' => 'pending', 'email_masked' => 'n***@example.test', 'expires_at' => null]]);

    ($this->post)('/admin/team/invitations', ['email' => 'new@example.test', 'role' => 'admin', 'reason' => 'new_colleague'], key: 'form-key-1')
        ->assertRedirect('/admin/team')
        ->assertSessionHas('teamWritten', 'invited');

    $call = $this->api->apiCalls()[0];
    expect($call->data())->toMatchArray(['email' => 'new@example.test', 'role' => 'admin', 'on_behalf_of' => 42])
        ->and(strlen($call->data()['reason']))->toBeGreaterThanOrEqual(3)
        // Derived from the form key, tenant, actor, operation and body — never the raw key (ventSSO caches refusals per key).
        ->and($call->header('Idempotency-Key')[0])->toMatch('/^[a-f0-9]{64}$/')->not->toBe('form-key-1');

    $rows = ($this->audit)();
    $changes = json_decode((string) $rows[0]->changes, true);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->action)->toBe('operator_member.invited')
        ->and($rows[0]->actor_type)->toBe('member')
        ->and($rows[0]->actor_id)->toBe('42')
        ->and($rows[0]->resource_id)->toBe('5')
        ->and($changes)->toMatchArray(['role' => 'admin', 'reason_code' => 'new_colleague'])
        // PII and free text stay out of the eight-year trail.
        ->and((string) $rows[0]->changes)->not->toContain('example.test')->not->toContain('new@');
});

it('szerepkör-váltás, deaktiválás, újraaktiválás: mind ventSSO-ba megy és auditált', function () {
    $this->api
        ->answer(200, ['data' => Api::member('12', 'admin')])
        ->answer(200, ['data' => Api::member('12', 'admin', 'suspended')])
        ->answer(200, ['data' => Api::member('12', 'admin', 'active')]);

    ($this->post)('/admin/team/members/12/role', ['role' => 'admin', 'reason' => 'role_review'])->assertRedirect('/admin/team')->assertSessionHas('teamWritten', 'role_changed');
    ($this->post)('/admin/team/members/12/deactivate', ['reason' => 'left_the_team'])->assertRedirect('/admin/team')->assertSessionHas('teamWritten', 'deactivated');
    ($this->post)('/admin/team/members/12/reactivate', ['reason' => 'returned'])->assertRedirect('/admin/team')->assertSessionHas('teamWritten', 'reactivated');

    $rows = ($this->audit)();

    expect($rows->pluck('action')->all())->toBe(['operator_member.role_changed', 'operator_member.deactivated', 'operator_member.reactivated'])
        ->and($rows->pluck('resource_id')->unique()->all())->toBe(['12']);

    [$patch, $deactivate, $reactivate] = $this->api->apiCalls();
    expect($patch->method())->toBe('PATCH')->and($patch->data()['on_behalf_of'])->toBe(42)
        ->and($deactivate->url())->toEndWith('/12/deactivate')
        ->and($reactivate->url())->toEndWith('/12/reactivate');
});

it('a ventSSO elutasítása: a képernyő kódot kap a „team” hibazsákban, és NINCS audit-sor', function (int $status, string $error, string $code) {
    $this->api->answer($status, ['error' => $error]);

    ($this->post)('/admin/team/members/12/deactivate', ['reason' => 'left_the_team'])
        ->assertRedirect('/admin/team')
        ->assertSessionHasErrorsIn('team', ['team' => $code]);

    expect(($this->audit)())->toHaveCount(0);
})->with([
    [409, 'owner_protected', 'owner_protected'],
    [409, 'member_suspended', 'member_suspended'],
    [409, 'organization_suspended', 'organization_suspended'],
    [404, 'not_found', 'not_found'],
]);

it('JSON-t kérő hívás RFC 7807 problémát kap a domain-kivételre', function (int $status, string $error, string $type) {
    $this->api->answer($status, ['error' => $error]);

    $response = $this->withSession(($this->sessionAs)())->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/admin/team/invitations', ['email' => 'a@example.test', 'role' => 'member', 'reason' => 'new_colleague']);

    $response->assertStatus($status)->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('type', 'https://ventpay.app/problems/'.$type)
        ->assertJsonPath('status', $status)
        ->assertJsonStructure(['type', 'title', 'status', 'detail', 'trace_id']);

    expect($response->getContent())->not->toContain('a@example.test');
})->with([
    [409, 'already_member', 'membership-already-member'],
    [409, 'member_suspended', 'membership-member-suspended'],
    [409, 'owner_protected', 'membership-owner-protected'],
    [404, 'not_found', 'membership-not-found'],
]);

it('nincs bekötve: az írás 503 problémát ad JSON-ra, hibakódot a képernyőre — és nincs audit', function () {
    config()->set('ventpay.identity.membership.client_secret', null);
    app()->forgetInstance(MembershipAdmin::class);

    $this->withSession(($this->sessionAs)())->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/admin/team/members/12/deactivate', ['reason' => 'left_the_team'])
        ->assertStatus(503)->assertJsonPath('type', 'https://ventpay.app/problems/membership-unavailable');

    ($this->post)('/admin/team/members/12/deactivate', ['reason' => 'left_the_team'])
        ->assertRedirect('/admin/team')->assertSessionHasErrorsIn('team', ['team' => 'unavailable']);

    expect(($this->audit)())->toHaveCount(0)->and($this->api->apiCalls())->toBe([]);
});

it('validáció: ismeretlen szerepkör, szabad szöveges ok, hibás e-mail — a ventSSO-t nem hívja', function (array $body) {
    ($this->post)('/admin/team/invitations', $body)->assertSessionHasErrors();

    expect($this->api->apiCalls())->toBe([])->and(($this->audit)())->toHaveCount(0);
})->with([
    'owner szerepkör' => [['email' => 'a@example.test', 'role' => 'owner', 'reason' => 'new_colleague']],
    'szabad szöveg' => [['email' => 'a@example.test', 'role' => 'member', 'reason' => 'Mert a főnök kérte, Nagy Péter']],
    'hibás e-mail' => [['email' => 'nem-email', 'role' => 'member', 'reason' => 'new_colleague']],
    'hiányzó ok' => [['email' => 'a@example.test', 'role' => 'member']],
]);

it('a tag-azonosító csak számjegy lehet az útvonalban', function () {
    ($this->post)('/admin/team/members/abc/deactivate', ['reason' => 'left_the_team'])->assertStatus(404);
    ($this->post)('/admin/team/members/1234567890123456789012/deactivate', ['reason' => 'left_the_team'])->assertStatus(404);

    expect($this->api->apiCalls())->toBe([]);
});

it('Idempotency-Key nélkül nincs írás', function () {
    $this->withSession(($this->sessionAs)())->post('/admin/team/members/12/deactivate', ['reason' => 'left_the_team'])->assertStatus(400);

    expect($this->api->apiCalls())->toBe([])->and(($this->audit)())->toHaveCount(0);
});

it('ugyanazzal a kulccsal újraküldve a második kérés nem ír újra (audit egy sor, ventSSO egy hívás)', function () {
    $this->api->answer(200, ['data' => Api::member('12', 'admin', 'suspended')]);

    ($this->post)('/admin/team/members/12/deactivate', ['reason' => 'left_the_team'], key: 'same-key')->assertRedirect('/admin/team');
    ($this->post)('/admin/team/members/12/deactivate', ['reason' => 'left_the_team'], key: 'same-key')->assertRedirect('/admin/team');

    expect($this->api->apiCalls())->toHaveCount(1)->and(($this->audit)())->toHaveCount(1);
});

it('az írás finance és az alatti szerepkörnek tiltott, és nem ér el a ventSSO-ig', function (string $role) {
    ($this->post)('/admin/team/members/12/deactivate', ['reason' => 'left_the_team'], role: $role)->assertStatus(403);

    expect($this->api->apiCalls())->toBe([]);
})->with(['finance', 'support', 'readonly']);

it('nem hoz létre helyi felhasználót: a workspace_members tábla érintetlen', function () {
    $before = DB::table('workspace_members')->count();
    $this->api->answer(200, ['data' => Api::member('12', 'admin')]);

    ($this->post)('/admin/team/members/12/role', ['role' => 'admin', 'reason' => 'role_review']);

    expect(DB::table('workspace_members')->count())->toBe($before);
});

// --- v1.34.0 review fixes -------------------------------------------------

it('egy elutasítás, majd javított újraküldés (más törzs, UGYANAZ a ventPay-kulcs) átmegy', function () {
    $this->api->answer(409, ['error' => 'already_member'])
        ->answer(201, ['data' => ['id' => '6', 'role' => 'member', 'status' => 'pending', 'email_masked' => null, 'expires_at' => null]]);

    ($this->post)('/admin/team/invitations', ['email' => 'wrong@example.test', 'role' => 'member', 'reason' => 'new_colleague'], key: 'form-key')
        ->assertSessionHasErrorsIn('team', ['team' => 'already_member']);
    // The same key with another body: ventSSO would say 422 idempotency_key_reused if the key were forwarded as is.
    ($this->post)('/admin/team/invitations', ['email' => 'right@example.test', 'role' => 'member', 'reason' => 'new_colleague'], key: 'form-key')
        ->assertSessionHas('teamWritten', 'invited');

    expect(($this->audit)())->toHaveCount(1);
});

it('elveszett válasz után ugyanazzal a form-kulccsal újraküldve siker, és pontosan egy audit-sor', function () {
    $this->api->answerThenLose(200, ['data' => Api::member('12', 'admin', 'suspended')]);

    ($this->post)('/admin/team/members/12/deactivate', ['reason' => 'left_the_team'], key: 'lost-key')
        ->assertSessionHasErrorsIn('team', ['team' => 'unavailable']);
    expect(($this->audit)())->toHaveCount(0);

    ($this->post)('/admin/team/members/12/deactivate', ['reason' => 'left_the_team'], key: 'lost-key')
        ->assertSessionHas('teamWritten', 'deactivated');

    expect(($this->audit)())->toHaveCount(1)->and($this->api->executed)->toBe(1);
});

it('busy után ugyanazzal a ventPay-kulccsal újraküldve a kérés átmegy (a ventSSO-kulcs nem ragad be)', function () {
    $this->api->answer(409, ['error' => 'busy'])->answer(200, ['data' => Api::member('12', 'admin', 'suspended')]);

    ($this->post)('/admin/team/members/12/deactivate', ['reason' => 'left_the_team'], key: 'retry-key')
        ->assertSessionHasErrorsIn('team', ['team' => 'busy']);
    ($this->post)('/admin/team/members/12/deactivate', ['reason' => 'left_the_team'], key: 'retry-key')
        ->assertSessionHas('teamWritten', 'deactivated');

    [$first, $second] = $this->api->apiCalls();
    expect($second->header('Idempotency-Key')[0])->not->toBe($first->header('Idempotency-Key')[0])
        ->and(($this->audit)())->toHaveCount(1);
});

it('deaktiválás és lefokozás után a képernyő jelzi, hogy a személy ventPay-munkamenete lejáratig él; más írás után nem', function (string $path, array $body, string $status, bool $notice) {
    $this->api->answer(200, ['data' => Api::member('12', $body['role'] ?? 'admin', $status)]);

    $response = ($this->post)($path, $body + ['reason' => 'left_the_team']);

    $notice ? $response->assertSessionHas('teamNotice', 'session_lingers') : $response->assertSessionMissing('teamNotice');
})->with([
    'deaktiválás' => ['/admin/team/members/12/deactivate', [], 'suspended', true],
    'lefokozás memberre' => ['/admin/team/members/12/role', ['role' => 'member'], 'active', true],
    'előléptetés adminra' => ['/admin/team/members/12/role', ['role' => 'admin'], 'active', false],
    'újraaktiválás' => ['/admin/team/members/12/reactivate', [], 'active', false],
]);

it('a jelzés és a munkamenet-óraszám a lap propjaiban', function () {
    $this->api->answer(200, ['data' => [], 'meta' => ['last_page' => 1]]);

    $this->withSession(['teamNotice' => 'session_lingers'] + ($this->sessionAs)())->get('/admin/team')
        ->assertInertia(fn (Assert $p) => $p->where('notice', 'session_lingers')->where('sessionHours', 10)->etc());
});

it('admin.tenant kontextus nélkül az írás elutasított, a ventSSO-hoz nem ér el', function () {
    $session = ($this->sessionAs)();
    unset($session[AdminScope::SESSION_KEY]);

    $this->withSession($session)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->post('/admin/team/members/12/deactivate', ['reason' => 'left_the_team'])->assertStatus(404);

    expect($this->api->apiCalls())->toBe([]);
});

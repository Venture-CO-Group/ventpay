<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A mentett nézetek (UI v2 U5): adminisztrátoronként, bérlő- és módkötötten;
 * a létrehozás, átnevezés és törlés írás — auditált, Idempotency-Key-es.
 */
beforeEach(function () {
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'view-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $subject = 'sso-anna', string $role = 'finance', ?Tenant $tenant = null): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity($subject, roles: [$role]),
        AdminScope::SESSION_KEY => ($tenant ?? $this->tenant)->id,
    ];

    $this->send = fn (string $method, string $uri, array $body = [], ?array $session = null, ?string $key = null) => $this
        ->withSession($session ?? ($this->sessionAs)())
        ->withHeaders($key === '' ? [] : ['Idempotency-Key' => $key ?? (string) Str::uuid()])
        ->json($method, $uri, $body);

    $this->create = fn (string $name = 'Elbukott', string $list = 'payments', array $params = ['state' => 'failed'], ?array $session = null) => ($this->send)(
        'POST', '/admin/views', ['list' => $list, 'name' => $name, 'params' => $params], $session,
    );
});

it('a nézet létrejön: normalizált szűrőkkel, a saját adminisztrátorhoz, a bérlő világában, auditálva', function () {
    $response = ($this->create)('Elbukott HUF', 'payments', ['currency' => 'HUF', 'state' => 'failed'])->assertCreated();

    $row = DB::table('admin_saved_views')->first();

    expect($row->admin_subject)->toBe('sso-anna')
        ->and($row->tenant_id)->toBe($this->tenant->id)
        ->and($row->livemode)->toBeFalse()
        ->and($row->list)->toBe('payments')
        // Fix kulcssorrend, bármi volt a bemeneté.
        ->and(array_keys(json_decode($row->params, true)))->toBe(['state', 'currency'])
        ->and($response->json('id'))->toBe($row->id);

    $audit = DB::table('audit_logs')->where('action', 'admin_saved_view.created')->first();

    // A nézet NEVE szabad szöveg: az auditba nem kerül, csak az azonosító és a lista.
    expect($audit->resource_id)->toBe($row->id)
        ->and(json_encode($audit))->not->toContain('Elbukott HUF');
});

it('a nézet ugyanaz a lista-oldalon: a saját nézetei jönnek, az aktív a szűrőé', function () {
    ($this->create)('Elbukott', 'payments', ['state' => 'failed'])->assertCreated();
    ($this->create)('Összes', 'payments', [])->assertCreated();

    $props = $this->withSession(($this->sessionAs)())->get('/admin/payments?state=failed')->assertOk()->viewData('page')['props'];

    expect(array_column($props['views'], 'name'))->toBe(['Elbukott', 'Összes'])
        ->and($props['activeViewId'])->toBe($props['views'][0]['id']);

    $none = $this->withSession(($this->sessionAs)())->get('/admin/payments?state=succeeded')->viewData('page')['props'];

    expect($none['activeViewId'])->toBeNull();
});

it('a nézet Idempotency-Key nélkül elutasított; ugyanazzal a kulccsal egyszer jön létre', function () {
    ($this->send)('POST', '/admin/views', ['list' => 'payments', 'name' => 'X', 'params' => []], null, '')->assertStatus(400);

    expect(DB::table('admin_saved_views')->count())->toBe(0);

    $key = (string) Str::uuid();
    ($this->send)('POST', '/admin/views', ['list' => 'payments', 'name' => 'X', 'params' => []], null, $key)->assertCreated();
    ($this->send)('POST', '/admin/views', ['list' => 'payments', 'name' => 'X', 'params' => []], null, $key)->assertCreated();

    expect(DB::table('admin_saved_views')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'admin_saved_view.created')->count())->toBe(1);
});

it('az érvénytelen nézet elutasított: ismeretlen kulcs, rossz érték, rossz lista, rossz név', function (array $body) {
    ($this->send)('POST', '/admin/views', $body)->assertUnprocessable();

    expect(DB::table('admin_saved_views')->count())->toBe(0);
})->with([
    'ismeretlen kulcs' => [['list' => 'payments', 'name' => 'X', 'params' => ['q' => 'a']]],
    'rossz állapot' => [['list' => 'payments', 'name' => 'X', 'params' => ['state' => 'nincs']]],
    'rossz lista' => [['list' => 'ledger', 'name' => 'X', 'params' => []]],
    'üres név' => [['list' => 'payments', 'name' => '', 'params' => []]],
    'vezérlő a névben' => [['list' => 'payments', 'name' => "a\nb", 'params' => []]],
    'túl hosszú név' => [['list' => 'payments', 'name' => str_repeat('a', 81), 'params' => []]],
]);

it('ugyanazzal a névvel nem lehet két nézet a listán, de másik listán igen', function () {
    ($this->create)('Közös')->assertCreated();
    ($this->create)('Közös')->assertUnprocessable();
    ($this->create)('Közös', 'documents', [])->assertCreated();
});

it('a nézetek száma listánként korlátos', function () {
    config()->set('ventpay.lists.saved_views_max', 2);

    ($this->create)('A')->assertCreated();
    ($this->create)('B')->assertCreated();
    ($this->create)('C')->assertUnprocessable();
});

it('csak olyan lista nézete menthető, amit a szerepkör megnyithat', function () {
    ($this->create)('X', 'customers', [], ($this->sessionAs)('sso-pista', 'finance'))->assertCreated();
    ($this->create)('Y', 'payments', [], ($this->sessionAs)('sso-pista', 'support'))->assertForbidden();
});

it('más adminisztrátor nézetét nem látod, nem nevezed át és nem törlöd — ugyanaz a 404, mint a nemlétezőé', function () {
    $id = ($this->create)('Annáé')->json('id');
    $pista = ($this->sessionAs)('sso-pista');

    expect(array_column($this->withSession($pista)->get('/admin/payments')->viewData('page')['props']['views'], 'id'))->toBe([]);

    ($this->send)('PATCH', "/admin/views/{$id}", ['name' => 'Elvéve'], $pista)->assertNotFound();
    ($this->send)('DELETE', "/admin/views/{$id}", [], $pista)->assertNotFound();
    ($this->send)('DELETE', '/admin/views/'.Str::uuid(), [], $pista)->assertNotFound();

    expect(DB::table('admin_saved_views')->where('id', $id)->value('name'))->toBe('Annáé');
});

it('egy másik bérlő nézetét még ugyanazzal a subjecttel sem éred el (RLS)', function () {
    $id = ($this->create)('Alpha nézete')->json('id');

    $beta = Tenant::create(['slug' => 'view-beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);

    ($this->send)('DELETE', "/admin/views/{$id}", [], ($this->sessionAs)('sso-anna', 'finance', $beta))->assertNotFound();

    $props = $this->withSession(($this->sessionAs)('sso-anna', 'finance', $beta))->get('/admin/payments')->viewData('page')['props'];

    expect($props['views'])->toBe([])
        ->and(DB::table('admin_saved_views')->where('id', $id)->exists())->toBeTrue();
});

it('a másik világ nézetei nem látszanak', function () {
    ($this->create)('Teszt-világ')->assertCreated();

    $live = $this->withSession(($this->sessionAs)() + [AdminScope::MODE_SESSION_KEY => 'live'])->get('/admin/payments')->viewData('page')['props'];

    expect($live['views'])->toBe([]);
});

it('a saját nézet átnevezhető és törölhető, auditálva — a név nélkül', function () {
    $id = ($this->create)('Régi')->json('id');

    ($this->send)('PATCH', "/admin/views/{$id}", ['name' => 'Új név'])->assertOk();
    expect(DB::table('admin_saved_views')->where('id', $id)->value('name'))->toBe('Új név');

    ($this->send)('DELETE', "/admin/views/{$id}")->assertOk();
    expect(DB::table('admin_saved_views')->count())->toBe(0);

    expect(DB::table('audit_logs')->whereIn('action', ['admin_saved_view.renamed', 'admin_saved_view.deleted'])->count())->toBe(2)
        ->and(json_encode(DB::table('audit_logs')->get()))->not->toContain('Új név');
});

it('az átnevezés egy már használt névre 422, nem 404', function () {
    ($this->create)('Egy')->assertCreated();
    $id = ($this->create)('Kettő')->json('id');

    ($this->send)('PATCH', "/admin/views/{$id}", ['name' => 'Egy'])->assertUnprocessable();
});

<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Az értesítési központ (U3): a riasztások, amik eddig csak a logba mentek,
 * az operátor harangjába is eljutnak. Tenant- és módkötött, lekérdezéssel
 * olvasott (Reverb: M7), olvasottnak jelölés idempotencia-kulccsal és audittal.
 */
beforeEach(function () {
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'ntf-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role = 'readonly', ?string $tenantId = null, ?string $mode = null): array => array_filter([
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $tenantId ?? $this->tenant->id,
        AdminScope::MODE_SESSION_KEY => $mode,
    ], fn ($v) => $v !== null);

    $this->alarm = fn (string $name = 'payment.outcome_unknown') => app(Outbox::class)
        ->record(new OutboxEvent($name, ['payment_id' => (string) Str::uuid()]));

    $this->post = fn (string $uri, string $role = 'readonly', ?string $key = null) => $this
        ->withSession(($this->sessionAs)($role))
        ->withHeaders($key === '' ? [] : ['Idempotency-Key' => $key ?? (string) Str::uuid()])
        ->postJson($uri);
});

it('a riadó-listán szereplő outbox-esemény értesítést hoz létre, a világában', function () {
    ($this->alarm)('payment.outcome_unknown');

    $row = DB::table('admin_notifications')->first();

    expect($row->kind)->toBe('payment.outcome_unknown')
        ->and($row->tenant_id)->toBe($this->tenant->id)
        ->and($row->livemode)->toBeFalse()
        ->and($row->read_at)->toBeNull()
        ->and($row->source_id)->toBe(DB::table('outbox_events')->value('id'));
});

it('a hétköznapi esemény nem hoz létre értesítést', function () {
    ($this->alarm)('payment.succeeded');

    expect(DB::table('admin_notifications')->count())->toBe(0);
});

it('a deduplikált riadó egyetlen értesítést ad', function () {
    $event = new OutboxEvent('payment.outcome_unknown', ['payment_id' => 'x']);

    app(Outbox::class)->recordOnce($event, 'payment.outcome_unknown:x');
    app(Outbox::class)->recordOnce($event, 'payment.outcome_unknown:x');

    expect(DB::table('admin_notifications')->count())->toBe(1);
});

it('a lista legújabbal kezd, megmondja az olvasatlanok számát, és szabad szöveget nem visz', function () {
    ($this->alarm)('payment.outcome_unknown');
    ($this->alarm)('payment.money_after_close');
    DB::table('admin_notifications')->where('kind', 'payment.outcome_unknown')->update(['created_at' => now()->subHour()]);

    $json = $this->withSession(($this->sessionAs)())->getJson('/admin/notifications')->assertOk()->json();

    expect($json['unread'])->toBe(2)
        ->and(array_column($json['notifications'], 'kind'))->toBe(['payment.money_after_close', 'payment.outcome_unknown'])
        ->and(array_keys($json['notifications'][0]))->toBe(['id', 'kind', 'at', 'read']);
});

it('más tenant és a másik világ értesítése nem látszik', function () {
    $other = Tenant::create(['slug' => 'ntf-beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->runFor($other->id, fn () => ($this->alarm)(), Mode::Test);
    app(TenantContext::class)->runFor($this->tenant->id, fn () => ($this->alarm)('payment.money_after_close'), Mode::Live);

    $json = $this->withSession(($this->sessionAs)())->getJson('/admin/notifications')->assertOk()->json();

    expect($json)->toBe(['unread' => 0, 'notifications' => []]);

    $live = $this->withSession(($this->sessionAs)('readonly', null, 'live'))->getJson('/admin/notifications')->json();

    expect(array_column($live['notifications'], 'kind'))->toBe(['payment.money_after_close']);
});

it('olvasottnak jelölhető: a szám csökken, audit marad, és kulcs nélkül nincs írás', function () {
    ($this->alarm)();
    $id = (string) DB::table('admin_notifications')->value('id');

    ($this->post)("/admin/notifications/{$id}/read", 'readonly', '')->assertStatus(400);
    expect(DB::table('admin_notifications')->whereNotNull('read_at')->count())->toBe(0);

    ($this->post)("/admin/notifications/{$id}/read")->assertNoContent();

    expect(DB::table('admin_notifications')->where('id', $id)->value('read_at'))->not->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'admin_notification.read')->where('resource_id', $id)->count())->toBe(1);

    $json = $this->withSession(($this->sessionAs)())->getJson('/admin/notifications')->json();
    expect($json['unread'])->toBe(0)->and($json['notifications'][0]['read'])->toBeTrue();
});

it('az újra olvasottnak jelölés nem módosítja az első időpontot', function () {
    ($this->alarm)();
    $id = (string) DB::table('admin_notifications')->value('id');

    ($this->post)("/admin/notifications/{$id}/read")->assertNoContent();
    $first = DB::table('admin_notifications')->where('id', $id)->value('read_at');
    $this->travel(5)->minutes();
    ($this->post)("/admin/notifications/{$id}/read")->assertNoContent();

    expect(DB::table('admin_notifications')->where('id', $id)->value('read_at'))->toBe($first);
});

it('mind olvasott: csak a kötött tenant és világ olvasatlanjait érinti', function () {
    ($this->alarm)();
    ($this->alarm)('payment.money_after_close');
    $other = Tenant::create(['slug' => 'ntf-gamma', 'name' => 'Gamma', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->runFor($other->id, fn () => ($this->alarm)(), Mode::Test);

    ($this->post)('/admin/notifications/read-all')->assertNoContent();

    $left = app(TenantContext::class)->runFor($other->id, fn () => DB::table('admin_notifications')->whereNull('read_at')->count(), Mode::Test);

    expect(DB::table('admin_notifications')->whereNull('read_at')->count())->toBe(0)
        ->and($left)->toBe(1);
});

it('más tenant értesítését nem lehet olvasottnak jelölni: 404', function () {
    $other = Tenant::create(['slug' => 'ntf-delta', 'name' => 'Delta', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->runFor($other->id, fn () => ($this->alarm)(), Mode::Test);
    $foreign = app(TenantContext::class)->runFor($other->id, fn () => (string) DB::table('admin_notifications')->value('id'), Mode::Test);

    ($this->post)("/admin/notifications/{$foreign}/read")->assertNotFound();
    ($this->post)('/admin/notifications/nem-uuid/read')->assertNotFound();

    $still = app(TenantContext::class)->runFor($other->id, fn () => DB::table('admin_notifications')->whereNull('read_at')->count(), Mode::Test);
    expect($still)->toBe(1);
});

it('identitás nélkül sem olvasni, sem írni nem lehet; szerepkör nélkül 403', function () {
    // A GET a belépésre irányít (a kliens ezt kijelentkezésnek olvassa), az írás 401.
    $this->getJson('/admin/notifications')->assertRedirect();
    $this->postJson('/admin/notifications/read-all')->assertStatus(401);

    $this->withSession(($this->sessionAs)('guest'))->getJson('/admin/notifications')->assertForbidden();
});

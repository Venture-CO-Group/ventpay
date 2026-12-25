<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Dunning\Domain\DunningCustomerNotice;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\NotificationCatalogue;
use App\Modules\Platform\Domain\Contracts\NotificationSettings;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * U10: az értesítési mátrix, a sablonváltozó-kontraktus, az előnézet és a
 * ventMail deep link. A ventPay itt semmit nem renderel és sablont nem szerkeszt.
 */
beforeEach(function () {
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'notif-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];

    $this->post = fn (string $event, string $role, array $body = ['enabled' => false], ?string $key = null) => $this
        ->withSession(($this->sessionAs)($role))
        ->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
        ->post("/admin/customer-notifications/{$event}", $body);
});

it('a mátrix listázza az eseményt, a sablonkulcsot és hogy be van-e kapcsolva (alapból igen)', function () {
    $this->withSession(($this->sessionAs)('admin'))->get('/admin/customer-notifications')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('CustomerNotifications')
            ->has('notifications', 2)
            ->where('notifications.0.event', 'dunning.customer_action_required')
            ->where('notifications.0.audience', 'customer')
            ->where('notifications.0.template', 'ventpay.dunning.customer_action_required')
            // The subject lives in ventMail's template (v1.6.3), not in ventPay.
            ->where('notifications.0.subject', null)
            ->where('notifications.0.enabled', true)
            ->where('notifications.0.variables.0.name', 'billing_document_id')
            ->where('notifications.0.variables.1.nullable', true)
            ->etc());
});

it('az előnézet a küldendő payload — nem renderelt levél', function () {
    $this->withSession(($this->sessionAs)('admin'))->get('/admin/customer-notifications')
        ->assertInertia(fn (Assert $page) => $page
            ->where('notifications.0.preview.template', 'ventpay.dunning.customer_action_required')
            ->where('notifications.0.preview.variables.failure_code', 'card_declined')
            ->missing('notifications.0.preview.body')
            ->missing('notifications.0.preview.html')
            ->etc());
});

it('a ventMail deep link a ventMail tárolt-sablon képernyőjére mutat, a sablon nevével; üresen nincs link (#127)', function () {
    config()->set('ventpay.mail.ventmail.templates_url', '');
    $this->withSession(($this->sessionAs)('admin'))->get('/admin/customer-notifications')
        ->assertInertia(fn (Assert $page) => $page->where('notifications.0.templateUrl', null)->etc());

    // ventMail: `GET /stored-templates?template=<name>` — the name is the stable,
    // workspace-unique key, and ventMail offers no rename.
    config()->set('ventpay.mail.ventmail.templates_url', 'https://mail.example/');
    config()->set('ventpay.mail.ventmail.workspace', '');
    $this->withSession(($this->sessionAs)('admin'))->get('/admin/customer-notifications')
        ->assertInertia(fn (Assert $page) => $page
            ->where('notifications.0.templateUrl', 'https://mail.example/stored-templates?template=ventpay.dunning.customer_action_required')
            ->etc());

    // The workspace, when configured, is named — ventMail switches to it.
    config()->set('ventpay.mail.ventmail.workspace', '0193a1d2-0000-7000-8000-00000000abcd');
    $this->withSession(($this->sessionAs)('admin'))->get('/admin/customer-notifications')
        ->assertInertia(fn (Assert $page) => $page
            ->where('notifications.0.templateUrl', 'https://mail.example/stored-templates?template=ventpay.dunning.customer_action_required&workspace=0193a1d2-0000-7000-8000-00000000abcd')
            ->etc());
});

it('a tulajdonos kikapcsol egy értesítést — auditálva, a kapcsolt állapot a mátrixban látszik', function () {
    ($this->post)('dunning.customer_action_required', 'owner')->assertRedirect('/admin/customer-notifications');

    $row = DB::table('notification_settings')->first();
    expect($row->enabled)->toBeFalse()->and($row->livemode)->toBeFalse()
        ->and(DB::table('audit_logs')->where('action', 'notification_settings.changed')->count())->toBe(1);

    $this->withSession(($this->sessionAs)('admin'))->get('/admin/customer-notifications')
        ->assertInertia(fn (Assert $page) => $page->where('notifications.0.enabled', false)->etc());

    expect(app(NotificationSettings::class)->isEnabled('dunning.customer_action_required'))->toBeFalse();
});

it('ugyanaz az érték újraírása nem auditál kétszer, és nem hoz létre második sort', function () {
    ($this->post)('dunning.customer_action_required', 'owner');
    ($this->post)('dunning.customer_action_required', 'owner');

    expect(DB::table('notification_settings')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'notification_settings.changed')->count())->toBe(1);
});

it('ugyanaz az Idempotency-Key nem ír újra', function () {
    $key = (string) Str::uuid();
    ($this->post)('dunning.customer_action_required', 'owner', ['enabled' => false], $key);
    ($this->post)('dunning.customer_action_required', 'owner', ['enabled' => false], $key);

    expect(DB::table('audit_logs')->where('action', 'notification_settings.changed')->count())->toBe(1);
});

it('csak a tulajdonos írhat — az admin sem', function (string $role) {
    ($this->post)('dunning.customer_action_required', $role)->assertForbidden();

    expect(DB::table('notification_settings')->count())->toBe(0);
})->with(['admin', 'finance', 'support', 'readonly']);

it('olvasni az admin is tud, a finance nem', function () {
    $this->withSession(($this->sessionAs)('admin'))->get('/admin/customer-notifications')->assertOk();
    $this->withSession(($this->sessionAs)('finance'))->get('/admin/customer-notifications')->assertForbidden();
});

it('Idempotency-Key nélkül nincs írás', function () {
    $this->withSession(($this->sessionAs)('owner'))
        ->post('/admin/customer-notifications/dunning.customer_action_required', ['enabled' => false])
        ->assertStatus(400);
});

it('ismeretlen esemény és hiányzó érték elutasítva, nem ír', function () {
    ($this->post)('nope.nothing', 'owner')->assertSessionHasErrorsIn('notification-nope.nothing', 'notification');
    ($this->post)('dunning.customer_action_required', 'owner', [])->assertSessionHasErrorsIn('notification-dunning.customer_action_required', 'enabled');

    expect(DB::table('notification_settings')->count())->toBe(0);
});

it('a beállítás módonként külön él: a teszt-kikapcsolás az élesre nem hat', function () {
    ($this->post)('dunning.customer_action_required', 'owner');

    app(TenantContext::class)->bind($this->tenant->id, Mode::Live);

    expect(app(NotificationSettings::class)->isEnabled('dunning.customer_action_required'))->toBeTrue();
});

it('egy idegen tenant beállítását nem látja', function () {
    ($this->post)('dunning.customer_action_required', 'owner');

    $other = Tenant::create(['slug' => 'notif-beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($other->id, Mode::Test);

    expect(app(NotificationSettings::class)->isEnabled('dunning.customer_action_required'))->toBeTrue();
});

/*
 * A SABLONVÁLTOZÓ-KONTRAKTUS: a dokumentált változók pontosan a payload kulcsai.
 * A payloadot ugyanaz a builder állítja elő, amit a küldő használ.
 */
it('minden értesítés dokumentált változói egyenlők a küldött payload kulcsaival, típusra is', function () {
    $definitions = app(NotificationCatalogue::class)->all();

    expect($definitions)->not->toBeEmpty();

    foreach ($definitions as $definition) {
        $documented = array_map(fn ($v) => $v->name, $definition->variables);
        $sent = array_keys($definition->sample);

        expect($documented)->toEqualCanonicalizing($sent, $definition->event);

        foreach ($definition->variables as $variable) {
            $value = $definition->sample[$variable->name];
            expect($variable->example)->not->toBe('');

            if ($value === null) {
                expect($variable->nullable)->toBeTrue($definition->event.'.'.$variable->name);

                continue;
            }

            $type = match (true) {
                is_int($value) => 'integer',
                is_bool($value) => 'boolean',
                default => 'string',
            };
            expect($variable->type)->toBe($type, $definition->event.'.'.$variable->name);
        }
    }
});

it('az értesítés payloadja pontosan az, amit a dunning küldő ad a ventMailnek', function () {
    $message = DunningCustomerNotice::message('a@example.test', 'doc-1', null, 'k', 'customer:1');

    expect(array_keys($message->data))->toEqualCanonicalizing(
        array_map(fn ($v) => $v->name, (new DunningCustomerNotice)->notifications()[0]->variables),
    )->and($message->template)->toBe(DunningCustomerNotice::TEMPLATE);
});

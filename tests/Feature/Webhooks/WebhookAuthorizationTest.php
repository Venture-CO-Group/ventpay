<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Authorization\NotAllowed;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Http\Problem\ProblemRenderer;
use App\Modules\Platform\Infrastructure\Audit\RoleAuthorization;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Domain\Contracts\OutboundAddresses;
use App\Modules\Webhooks\Domain\Contracts\WebhookDeadLetter;
use App\Modules\Webhooks\Domain\Contracts\WebhookEndpoints;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\AllowsAnyOutboundAddress;

uses(RefreshesSchema::class);

/**
 * HUMAN-QUEUE #58: a webhook-kontraktusok MÖGÖTT van a szerepkör-ellenőrzés,
 * nem egy képernyőn — különben a második hívó megint kimarad belőle.
 *
 * Végpont regisztrálása, kikapcsolása, kézbesítés újraküldése: `admin`.
 * Aláírókulcs forgatása és kiolvasása: `owner`. A rendszer (parancs, job)
 * átmegy; egy szolgáltatás-kliens semmit nem ér el.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'wh-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    config()->set('ventpay.webhooks.signing_secret', 'ventpay-test-platform-signing-secret-0001');
    // A címőrt a saját tesztje méri; ez a szerepkörökről szól.
    app()->instance(OutboundAddresses::class, new AllowsAnyOutboundAddress);
    $this->endpoints = app(WebhookEndpoints::class);
    $this->actors = app(CurrentActor::class);

    // A rendszerként regisztrált végpont, amin a többit mérjük.
    $this->endpoint = $this->endpoints->register('https://hooks.example.com/ventpay', ['subscription.created']);
});

afterEach(fn () => app(CurrentActor::class)->forget());

function as_member(string ...$roles): void
{
    app(CurrentActor::class)->bind(AuditActor::member('sso-person'), $roles);
}

it('a rendszer minden műveletet elvégezhet — a parancsot futtató úgyis a platform titkait tartja', function () {
    $this->endpoints->rotateSecret($this->endpoint->id);
    expect($this->endpoints->revealSigningKey($this->endpoint->id, 'operátor'))->toBeString()->not->toBeEmpty();
    $this->endpoints->setCustomerRefPrefix($this->endpoint->id, 'ventcookie', 'operátor');
    $this->endpoints->deactivate($this->endpoint->id);
});

it('regisztrálni és kikapcsolni admin kell — a finance nem elég', function () {
    as_member('finance');

    expect(fn () => $this->endpoints->register('https://hooks.example.com/b', ['subscription.created']))->toThrow(NotAllowed::class)
        ->and(fn () => $this->endpoints->deactivate($this->endpoint->id))->toThrow(NotAllowed::class);

    as_member('admin');

    expect($this->endpoints->register('https://hooks.example.com/c', ['subscription.created'])->url)->toBe('https://hooks.example.com/c');
    $this->endpoints->deactivate($this->endpoint->id);
});

it('az előtag módosítása admin kell — a finance nem elég, a szolgáltatás-kliens sem ér el semmit', function () {
    as_member('finance');

    expect(fn () => $this->endpoints->setCustomerRefPrefix($this->endpoint->id, 'ventcookie', 'Anna'))->toThrow(NotAllowed::class);

    app(CurrentActor::class)->bind(AuditActor::serviceClient('ventsign'));

    expect(fn () => $this->endpoints->setCustomerRefPrefix($this->endpoint->id, 'ventcookie', 'Anna'))->toThrow(NotAllowed::class);

    as_member('admin');

    $this->endpoints->setCustomerRefPrefix($this->endpoint->id, 'ventcookie', 'Anna');

    expect($this->endpoints->find($this->endpoint->id)->customerRefPrefix)->toBe('ventcookie');
});

it('kulcsot forgatni és kiolvasni csak az owner — az admin sem', function () {
    as_member('admin');

    expect(fn () => $this->endpoints->rotateSecret($this->endpoint->id))->toThrow(NotAllowed::class)
        ->and(fn () => $this->endpoints->revealSigningKey($this->endpoint->id, 'Anna'))->toThrow(NotAllowed::class);

    as_member('owner');

    $this->endpoints->rotateSecret($this->endpoint->id);
    expect($this->endpoints->revealSigningKey($this->endpoint->id, 'Anna'))->toBeString();

    // A kiolvasás a nyomban: ki kérte — a kulcs maga soha. Immár csak
    // hivatkozás a nyomban (HUMAN-QUEUE #72, #95 c kiterjesztése): a szöveg
    // a `reasons` táblában, a nyom csak a `read_by_ref`-et viszi.
    $key = $this->endpoints->revealSigningKey($this->endpoint->id, 'Anna');
    $read = DB::table('audit_logs')->where('action', 'webhook_endpoint.key_read')->latest('created_at')->first();
    $changes = json_decode((string) $read->changes, true);

    expect($read)->not->toBeNull()
        ->and($changes)->not->toHaveKey('read_by')
        ->and((string) $read->changes)->not->toContain('Anna')
        ->and((string) $read->changes)->not->toContain($key)
        ->and(app(Reasons::class)->find($changes['read_by_ref']))->toBe('Anna')
        // `reasons.action` az AUDIT sor saját action-je (koordinátori NIT).
        ->and(DB::table('reasons')->where('id', $changes['read_by_ref'])->value('action'))
        ->toBe('webhook_endpoint.key_read');
});

it('egy SIKERTELEN audit-írás a kulcs-kiolvasásnál sem hagy árva indoklást — egy tranzakcióban történik (koordinátori SHOULD 3)', function () {
    as_member('owner');

    app()->instance(AuditLog::class, new class implements AuditLog
    {
        public function record(string $action, string $resourceType, ?string $resourceId, AuditActor $actor, ?array $changes = null): void
        {
            if ($action === 'webhook_endpoint.key_read') {
                throw new RuntimeException('simulated audit failure');
            }
        }

        public function recordChange(string $action, string $resourceType, ?string $resourceId, AuditActor $actor, array $before, array $after): void {}
    });
    // `WebhookEndpoints` is `scoped`: already resolved once in `beforeEach`
    // with the REAL `AuditLog` built in. Forgetting it is what makes the
    // next resolution see the fake.
    app()->forgetInstance(WebhookEndpoints::class);

    $before = DB::table('reasons')->count();

    expect(fn () => app(WebhookEndpoints::class)->revealSigningKey($this->endpoint->id, 'Anna'))
        ->toThrow(RuntimeException::class);

    // No orphan: the `reasons` row goes down with the same transaction the
    // failed audit write does, the same way `setCustomerRefPrefix()`'s own
    // rollback test already proves for itself.
    expect(DB::table('reasons')->count())->toBe($before);
});

it('a kézbesítés újraküldése admin', function () {
    as_member('support');

    expect(fn () => app(WebhookDeadLetter::class)->resend('00000000-0000-0000-0000-000000000000'))->toThrow(NotAllowed::class);
});

it('szolgáltatás-kliens semmit nem ér el', function () {
    app(CurrentActor::class)->bind(AuditActor::serviceClient('ventsign'), ['owner']);

    expect(fn () => $this->endpoints->register('https://hooks.example.com/d', ['subscription.created']))->toThrow(NotAllowed::class)
        ->and(fn () => $this->endpoints->revealSigningKey($this->endpoint->id, 'x'))->toThrow(NotAllowed::class);
});

it('a tiltás 403 Problem-válasz, nem 500', function () {
    $request = Request::create('/v1/anything', 'POST', server: ['HTTP_ACCEPT' => 'application/json']);
    $response = ProblemRenderer::render(NotAllowed::operation('webhook_endpoint.register', 'admin'), $request);

    expect($response?->getStatusCode())->toBe(403);
});

it('webes kérésben a KÖTETLEN actor nem a rendszer — egy képernyő, ami elfelejt kötni, nem megy át', function () {
    $web = Mockery::mock(Application::class);
    $web->shouldReceive('runningInConsole')->andReturn(false);
    $authorization = new RoleAuthorization(app(CurrentActor::class), $web);

    app(CurrentActor::class)->forget();

    expect(fn () => $authorization->require('admin', 'webhook_endpoint.register'))->toThrow(NotAllowed::class);
});

it('az admin munkamenet a személyt a szerepköreivel köti, és a kérés végén elengedi', function () {
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');
    Route::middleware(['web', 'admin.session:readonly'])->get('/admin/__actor_probe', function () {
        $actors = app(CurrentActor::class);

        return response()->json(['type' => $actors->actor()->type, 'roles' => $actors->roles()]);
    });

    $this->withSession([RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['finance'])])
        ->get('/admin/__actor_probe')
        ->assertOk()
        ->assertJson(['type' => 'member', 'roles' => ['finance']]);

    expect(app(CurrentActor::class)->actor()->type)->toBe('system');
});

it('egy képernyőről elutasított művelet 403, nem 500', function () {
    Route::middleware('web')->get('/__refused_probe', fn () => throw NotAllowed::operation('webhook_endpoint.register', 'admin'));

    $this->get('/__refused_probe')->assertForbidden();
});

it('a kulcs-kiolvasás auditsora a SZEMÉLYT rögzíti actorként, nem csak a bemondott nevet', function () {
    as_member('owner');
    $this->endpoints->revealSigningKey($this->endpoint->id, 'Anna');

    $read = DB::table('audit_logs')->where('action', 'webhook_endpoint.key_read')->latest('created_at')->first();

    expect($read->actor_type)->toBe('member')->and($read->actor_id)->toBe('sso-person');
});

it('az újraküldés adminnal átmegy az őrön; szolgáltatás-kliensnek nem', function () {
    as_member('admin');

    // Az őr után a kézbesítés keresése: egy nem létező azonosító már NEM
    // jogosultsági hiba.
    $refused = false;

    try {
        app(WebhookDeadLetter::class)->resend('00000000-0000-0000-0000-000000000000');
    } catch (NotAllowed) {
        $refused = true;
    } catch (Throwable) {
        // Past the guard: the delivery is looked up, and it does not exist.
    }

    expect($refused)->toBeFalse();

    app(CurrentActor::class)->bind(AuditActor::serviceClient('ventsign'));
    expect(fn () => app(WebhookDeadLetter::class)->resend('00000000-0000-0000-0000-000000000000'))->toThrow(NotAllowed::class);
});

it('szerepkör nélküli vagy ismeretlen szerepkörű személy semmit nem ér el', function (array $roles) {
    as_member(...$roles);

    expect(fn () => $this->endpoints->register('https://hooks.example.com/e', ['subscription.created']))->toThrow(NotAllowed::class);
})->with([[[]], [['billing-admin']]]);

it('az első (v1) kulcsot admin is kiolvashatja (ADR 0003 §2 lépés 6 kivétele) — a finance nem, a rotált kulcsot ő sem', function () {
    as_member('finance');
    expect(fn () => $this->endpoints->revealFirstSigningKey($this->endpoint->id))->toThrow(NotAllowed::class);

    as_member('admin');
    $key = $this->endpoints->revealFirstSigningKey($this->endpoint->id);
    expect($key)->toBeString()->not->toBeEmpty();

    as_member('owner');
    expect($this->endpoints->revealSigningKey($this->endpoint->id, 'Anna'))->toBe($key); // ugyanaz, amíg v1

    $read = DB::table('audit_logs')->where('action', 'webhook_endpoint.first_key_read')->latest('created_at')->first();
    expect($read)->not->toBeNull()
        // No free-text `read_by` (NIT, packet 2 review): the bound audit
        // actor already records who, so the trail carries only the version
        // — redacted on the way in regardless, `secret_version` matching
        // `AuditRedaction`'s own "secret" substring rule.
        ->and(json_decode((string) $read->changes, true))->toBe(['secret_version' => '[redacted]'])
        ->and((string) $read->changes)->not->toContain($key)
        ->and((string) $read->changes)->not->toContain('Anna');

    as_member('owner');
    $this->endpoints->rotateSecret($this->endpoint->id);

    as_member('admin');
    expect(fn () => $this->endpoints->revealFirstSigningKey($this->endpoint->id))
        ->toThrow(InvalidArgumentException::class);
});

it('a kulcs-parancs kiírja a kulcsot, és a kiolvasás a nyomban', function () {
    $this->artisan('ventpay:webhook-key', ['tenant' => $this->tenant->id, 'endpoint' => $this->endpoint->id, '--actor' => 'ops-anna'])
        ->expectsOutputToContain('Signing key (hex, use as-is): ')
        ->assertSuccessful();

    expect(DB::table('audit_logs')->where('action', 'webhook_endpoint.key_read')->where('resource_id', $this->endpoint->id)->count())->toBe(1);
});

it('--actor 500 karakternél hosszabb esetén tiszta hibával utasít el, nem egy Postgres-kivétellel (koordinátori NIT)', function () {
    $this->artisan('ventpay:webhook-key', [
        'tenant' => $this->tenant->id, 'endpoint' => $this->endpoint->id, '--actor' => str_repeat('a', 501),
    ])
        ->expectsOutputToContain('--actor must be at most 500 characters')
        ->assertFailed();

    expect(DB::table('audit_logs')->where('action', 'webhook_endpoint.key_read')->count())->toBe(0)
        ->and(DB::table('reasons')->count())->toBe(0);
});

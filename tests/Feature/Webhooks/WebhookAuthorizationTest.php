<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Authorization\NotAllowed;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Http\Problem\ProblemRenderer;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Domain\Contracts\OutboundAddresses;
use App\Modules\Webhooks\Domain\Contracts\WebhookDeadLetter;
use App\Modules\Webhooks\Domain\Contracts\WebhookEndpoints;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
    app(TenantContext::class)->bind($this->tenant->id);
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

it('kulcsot forgatni és kiolvasni csak az owner — az admin sem', function () {
    as_member('admin');

    expect(fn () => $this->endpoints->rotateSecret($this->endpoint->id))->toThrow(NotAllowed::class)
        ->and(fn () => $this->endpoints->revealSigningKey($this->endpoint->id, 'Anna'))->toThrow(NotAllowed::class);

    as_member('owner');

    $this->endpoints->rotateSecret($this->endpoint->id);
    expect($this->endpoints->revealSigningKey($this->endpoint->id, 'Anna'))->toBeString();

    // A kiolvasás a nyomban: ki kérte — a kulcs maga soha.
    $read = DB::table('audit_logs')->where('action', 'webhook_endpoint.key_read')->latest('created_at')->first();
    expect($read)->not->toBeNull()
        ->and((string) $read->changes)->toContain('Anna')
        ->and((string) $read->changes)->not->toContain($this->endpoints->revealSigningKey($this->endpoint->id, 'Anna'));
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

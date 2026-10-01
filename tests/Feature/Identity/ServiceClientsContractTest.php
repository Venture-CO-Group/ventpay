<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Identity\Domain\CredentialStatus;
use App\Modules\Identity\Domain\ServiceClientAlreadyRegistered;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Authorization\NotAllowed;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * `Identity\Domain\Contracts\ServiceClients` — wizard packet 1 (ADR 0003 §2).
 *
 * This is the contract the wizard's `client_registered` step will call; no
 * wizard or HTTP route exists yet, so this test calls it directly, the same
 * shape `WebhookAuthorizationTest` uses for `WebhookEndpoints`.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'sc-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id);
    $this->clients = app(ServiceClients::class);
});

afterEach(fn () => app(CurrentActor::class)->forget());

function sc_as_member(string ...$roles): void
{
    app(CurrentActor::class)->bind(AuditActor::member('sso-person'), $roles);
}

it('adminnal regisztrálható egy kliens, pending_ventsso állapotban', function () {
    sc_as_member('admin');

    $client = $this->clients->register(
        clientId: 'ventcookie',
        name: 'ventCookie',
        scopes: ['subscriptions.read', 'entitlements.read'],
        customerRefPrefix: 'ventcookie',
        planAllowList: null,
        actor: 'Anna',
    );

    expect($client->clientId)->toBe('ventcookie')
        ->and($client->scopes)->toBe(['subscriptions.read', 'entitlements.read'])
        ->and($client->customerRefPrefix)->toBe('ventcookie')
        ->and($client->planAllowList)->toBeNull()
        ->and($client->credentialStatus)->toBe(CredentialStatus::PendingVentsso)
        ->and($client->isRevoked())->toBeFalse();

    expect($this->clients->find('ventcookie')->credentialStatus)->toBe(CredentialStatus::PendingVentsso);
});

it('finance nem regisztrálhat klienst — admin kell', function () {
    sc_as_member('finance');

    expect(fn () => $this->clients->register('x', 'X', ['tokens.read'], null, null, 'Anna'))
        ->toThrow(NotAllowed::class);
});

it('a catalog.write és a reporting.read scope-hoz owner kell, admin nem elég', function (string $scope) {
    sc_as_member('admin');

    expect(fn () => $this->clients->register('x', 'X', [$scope], null, null, 'Anna'))
        ->toThrow(NotAllowed::class);

    sc_as_member('owner');

    $client = $this->clients->register('x', 'X', [$scope], null, null, 'Anna');
    expect($client->scopes)->toBe([$scope]);
})->with(['catalog.write', 'reporting.read']);

it('ismeretlen scope-ot elutasít', function () {
    sc_as_member('owner');

    expect(fn () => $this->clients->register('x', 'X', ['payments.write'], null, null, 'Anna'))
        ->toThrow(InvalidArgumentException::class);
});

it('érvénytelen előtagot elutasít', function () {
    sc_as_member('admin');

    expect(fn () => $this->clients->register('x', 'X', [], 'VentCookie', null, 'Anna'))
        ->toThrow(InvalidArgumentException::class);
});

it('üres plan-engedélylistát elutasít — null vagy nem üres lista', function () {
    sc_as_member('admin');

    expect(fn () => $this->clients->register('x', 'X', [], null, [], 'Anna'))
        ->toThrow(InvalidArgumentException::class);
});

it('érvénytelen plan-kulcsot elutasít az engedélylistában', function () {
    sc_as_member('admin');

    expect(fn () => $this->clients->register('x', 'X', [], null, ['Pro Plan'], 'Anna'))
        ->toThrow(InvalidArgumentException::class);
});

it('ugyanazt a client_id-t kétszer nem lehet regisztrálni ebben a bérlőben', function () {
    sc_as_member('admin');

    $this->clients->register('dup', 'Dup', [], null, null, 'Anna');

    expect(fn () => $this->clients->register('dup', 'Dup 2', [], null, null, 'Anna'))
        ->toThrow(ServiceClientAlreadyRegistered::class);
});

it('minden regisztráció auditálva van', function () {
    sc_as_member('admin');

    $this->clients->register('audited', 'Audited', ['tokens.read'], 'audited', ['pro'], 'Anna');

    $row = DB::table('audit_logs')->where('action', 'service_client.registered')->first();

    expect($row)->not->toBeNull()
        ->and((string) $row->changes)->toContain('audited')
        ->and((string) $row->changes)->toContain('Anna');
});

it('visszavonáshoz admin kell, és rögzíti a revoked_at-ot', function () {
    sc_as_member('admin');
    $this->clients->register('revme', 'Rev', [], null, null, 'Anna');

    sc_as_member('finance');
    expect(fn () => $this->clients->revoke('revme', 'reason-ref-1', 'Anna'))->toThrow(NotAllowed::class);

    sc_as_member('admin');
    $this->clients->revoke('revme', 'reason-ref-1', 'Anna');

    expect($this->clients->find('revme')->isRevoked())->toBeTrue();

    $row = DB::table('audit_logs')->where('action', 'service_client.revoked')->first();
    expect((string) $row->changes)->toContain('reason-ref-1');
});

it('ismeretlen klienst visszavonni nem lehet', function () {
    sc_as_member('admin');

    expect(fn () => $this->clients->revoke('nope', 'r', 'Anna'))->toThrow(InvalidArgumentException::class);
});

it('a hitelesítő attesztálásához owner kell, admin nem elég', function () {
    sc_as_member('admin');
    $this->clients->register('attestme', 'Attest', [], null, null, 'Anna');

    expect(fn () => $this->clients->attestCredential('attestme', 'owner-anna'))->toThrow(NotAllowed::class);

    sc_as_member('owner');
    $this->clients->attestCredential('attestme', 'owner-anna');

    expect($this->clients->find('attestme')->credentialStatus)->toBe(CredentialStatus::Active);
});

it('az attesztálás idempotens — másodszor nem ír új audit sort', function () {
    sc_as_member('admin');
    $this->clients->register('idem', 'Idem', [], null, null, 'Anna');

    sc_as_member('owner');
    $this->clients->attestCredential('idem', 'owner-anna');
    $this->clients->attestCredential('idem', 'owner-anna');

    expect(DB::table('audit_logs')->where('action', 'service_client.credential_attested')->count())->toBe(1);
});

it('a rendszer minden műveletet elvégezhet', function () {
    $client = $this->clients->register('sys', 'Sys', ['tokens.read', 'catalog.write'], null, null, 'system');
    expect($client->clientId)->toBe('sys');

    $this->clients->attestCredential('sys', 'system');
    $this->clients->revoke('sys', 'r', 'system');
});

it('szolgáltatás-kliens semmit nem ér el', function () {
    app(CurrentActor::class)->bind(AuditActor::serviceClient('ventsign'), ['owner']);

    expect(fn () => $this->clients->register('x', 'X', [], null, null, 'Anna'))->toThrow(NotAllowed::class);
});

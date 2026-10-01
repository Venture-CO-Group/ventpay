<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Identity\Domain\CredentialStatus;
use App\Modules\Identity\Domain\CustomerRefPrefixTaken;
use App\Modules\Identity\Domain\ServiceClientAlreadyRegistered;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Authorization\NotAllowed;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

/**
 * A published plan, for the allow-list tests — the list holds plan ids
 * (uuid), never keys (B1).
 */
function sc_plan_id(string $productKey = 'ventstudio', string $planKey = 'pro'): string
{
    return app(Catalogue::class)->createPlan($productKey, $planKey, ucfirst($planKey))->id;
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

    expect(fn () => $this->clients->register('x', 'X', ['tokens.read'], 'x', null, 'Anna'))
        ->toThrow(NotAllowed::class);
});

it('a catalog.write és a reporting.read scope-hoz owner kell, admin nem elég', function (string $scope) {
    sc_as_member('admin');

    expect(fn () => $this->clients->register('x', 'X', [$scope], 'x', null, 'Anna'))
        ->toThrow(NotAllowed::class);

    sc_as_member('owner');

    $client = $this->clients->register('x', 'X', [$scope], 'x', null, 'Anna');
    expect($client->scopes)->toBe([$scope]);
})->with(['catalog.write', 'reporting.read']);

it('ismeretlen scope-ot elutasít', function () {
    sc_as_member('owner');

    expect(fn () => $this->clients->register('x', 'X', ['payments.write'], 'x', null, 'Anna'))
        ->toThrow(InvalidArgumentException::class);
});

it('érvénytelen előtagot elutasít', function () {
    sc_as_member('admin');

    expect(fn () => $this->clients->register('x', 'X', [], 'VentCookie', null, 'Anna'))
        ->toThrow(InvalidArgumentException::class);
});

it('üres sztring előtagot elutasít — a kontraktus a null-t a típusrendszerrel zárja ki (PR #97 review)', function () {
    // A `customerRefPrefix` a wizard packet 1 óta kötelező (SHOULD #4); a PR
    // #97 review óta a kontraktus is `string`, nem `?string` — egy `null`
    // hívás a PHP saját típusellenőrzésén bukik el, nem egy domain-kivételen,
    // tehát itt nincs mit tesztelni rajta. Ami marad: egy ÜRES sztring,
    // amire a formátum-ellenőrzés ad InvalidArgumentException-t.
    sc_as_member('admin');

    expect(fn () => $this->clients->register('x', 'X', [], '', null, 'Anna'))
        ->toThrow(InvalidArgumentException::class);
});

it('üres nevet elutasít', function () {
    sc_as_member('admin');

    expect(fn () => $this->clients->register('x', '  ', [], 'x', null, 'Anna'))
        ->toThrow(InvalidArgumentException::class);
});

it('256 karakternél hosszabb nevet elutasít', function () {
    sc_as_member('admin');

    expect(fn () => $this->clients->register('x', str_repeat('a', 256), [], 'x', null, 'Anna'))
        ->toThrow(InvalidArgumentException::class);
});

it('üres plan-engedélylistát elutasít — null vagy nem üres lista', function () {
    sc_as_member('admin');

    expect(fn () => $this->clients->register('x', 'X', [], 'x', [], 'Anna'))
        ->toThrow(InvalidArgumentException::class);
});

it('plan-KULCSOT (nem id-t) elutasít az engedélylistában — a lista plan id, nem kulcs (B1)', function () {
    sc_as_member('admin');

    expect(fn () => $this->clients->register('x', 'X', [], 'x', ['pro'], 'Anna'))
        ->toThrow(InvalidArgumentException::class);
});

it('ismeretlen plan-id-t elutasít az engedélylistában — a bérlőben nem létező plan (B1)', function () {
    sc_as_member('admin');

    expect(fn () => $this->clients->register('x', 'X', [], 'x', [(string) Str::uuid()], 'Anna'))
        ->toThrow(InvalidArgumentException::class);
});

it('valódi, ebben a bérlőben létező plan-id-kat elfogad az engedélylistában', function () {
    sc_as_member('admin');

    $proId = sc_plan_id('ventstudio', 'pro');

    $client = $this->clients->register('x', 'X', [], 'x', [$proId], 'Anna');

    expect($client->planAllowList)->toBe([$proId]);
});

it('két termék saját "pro" plan-je KÜLÖNBÖZŐ id — az egyik engedélyezése nem nyitja meg a másikat (B1)', function () {
    sc_as_member('admin');

    $proOfA = sc_plan_id('product-a', 'pro');
    $proOfB = sc_plan_id('product-b', 'pro');

    expect($proOfA)->not->toBe($proOfB);

    $client = $this->clients->register('x', 'X', [], 'x', [$proOfA], 'Anna');

    expect($client->planAllowList)->toBe([$proOfA])
        ->and($client->planAllowList)->not->toContain($proOfB);
});

it('ugyanazt a client_id-t kétszer nem lehet regisztrálni ebben a bérlőben', function () {
    sc_as_member('admin');

    $this->clients->register('dup', 'Dup', [], 'dup-a', null, 'Anna');

    expect(fn () => $this->clients->register('dup', 'Dup 2', [], 'dup-b', null, 'Anna'))
        ->toThrow(ServiceClientAlreadyRegistered::class);
});

it('ugyanazt az előtagot két kliens nem veheti fel ebben a bérlőben (SHOULD #4)', function () {
    sc_as_member('admin');

    $this->clients->register('first', 'First', [], 'shared', null, 'Anna');

    expect(fn () => $this->clients->register('second', 'Second', [], 'shared', null, 'Anna'))
        ->toThrow(CustomerRefPrefixTaken::class);
});

it('egy VISSZAVONT kliens felszabadítja az előtagját (owner decision, 2026-10-01)', function () {
    sc_as_member('admin');

    $this->clients->register('first', 'First', [], 'released', null, 'Anna');
    $this->clients->revoke('first', 'reason-ref', 'Anna');

    // Ugyanaz az előtag most már szabad — a visszavont sor nem foglalja
    // tovább.
    $second = $this->clients->register('second', 'Second', [], 'released', null, 'Anna');

    expect($second->customerRefPrefix)->toBe('released');
});

it('prefixIsLive csak az ÉLŐ (nem visszavont) klienst látja', function () {
    sc_as_member('admin');

    expect($this->clients->prefixIsLive('checked'))->toBeFalse();

    $this->clients->register('live-check', 'Live', [], 'checked', null, 'Anna');
    expect($this->clients->prefixIsLive('checked'))->toBeTrue();

    $this->clients->revoke('live-check', 'reason-ref', 'Anna');
    expect($this->clients->prefixIsLive('checked'))->toBeFalse();
});

it('prefixIsLive a JÖVŐBELI revoked_at-ot is nem-élőnek olvassa — ugyanaz a predikátum, mint a parciális indexé (NIT, packet 2 review 2. kör)', function () {
    sc_as_member('admin');

    $this->clients->register('future-revoked', 'Future', [], 'future-checked', null, 'Anna');

    // `ServiceClient::isRevoked()` a jövőbeli `revoked_at`-ot MÉG nem
    // visszavontnak olvassa — de a `service_clients_tenant_customer_ref_
    // prefix_unique` parciális index `revoked_at is null`-ra szűr, tehát ez
    // a sor MÁR nem véd semmit az adatbázis szintjén. `prefixIsLive()`-nek
    // ugyanezt kell mondania, különben egy másik hívó pont — ami nem a
    // wizardon át, hanem közvetlenül a `register()`-t hívja — két "élő"
    // klienst is bejegyezhetne ugyanarra az előtagra.
    DB::table('service_clients')->where('client_id', 'future-revoked')->update(['revoked_at' => now()->addDay()]);

    expect($this->clients->find('future-revoked')->isRevoked())->toBeFalse();
    expect($this->clients->prefixIsLive('future-checked'))->toBeFalse();

    // És az adatbázis maga is szabadnak tartja — egy második regisztráció
    // ugyanarra az előtagra átmegy.
    $second = $this->clients->register('second-future', 'Second', [], 'future-checked', null, 'Anna');
    expect($second->customerRefPrefix)->toBe('future-checked');
});

it('minden regisztráció auditálva van', function () {
    sc_as_member('admin');

    $this->clients->register('audited', 'Audited', ['tokens.read'], 'audited', null, 'Anna');

    $row = DB::table('audit_logs')->where('action', 'service_client.registered')->first();

    expect($row)->not->toBeNull()
        ->and((string) $row->changes)->toContain('audited');
});

it('a "requested_by" szabad szöveg NEM kerül az auditba — a kötött audit-actor már rögzíti, ki tette (SHOULD #8)', function () {
    sc_as_member('admin');

    $this->clients->register('noreq', 'No Req', [], 'noreq', null, 'a very distinctive free text marker');

    $row = DB::table('audit_logs')->where('action', 'service_client.registered')->first();

    expect((string) $row->changes)->not->toContain('a very distinctive free text marker')
        ->and((string) $row->changes)->not->toContain('requested_by');
});

it('visszavonáshoz admin kell, és rögzíti a revoked_at-ot', function () {
    sc_as_member('admin');
    $this->clients->register('revme', 'Rev', [], 'revme', null, 'Anna');

    sc_as_member('finance');
    expect(fn () => $this->clients->revoke('revme', 'reason-ref-1', 'Anna'))->toThrow(NotAllowed::class);

    sc_as_member('admin');
    $this->clients->revoke('revme', 'reason-ref-1', 'Anna');

    expect($this->clients->find('revme')->isRevoked())->toBeTrue();

    $row = DB::table('audit_logs')->where('action', 'service_client.revoked')->first();
    expect((string) $row->changes)->toContain('reason-ref-1');
});

it('a visszavonás idempotens — másodszor nem ír új audit sort, és a revoked_at nem változik (SHOULD #3)', function () {
    sc_as_member('admin');
    $this->clients->register('revidem', 'Rev Idem', [], 'revidem', null, 'Anna');

    $this->clients->revoke('revidem', 'reason-ref-1', 'Anna');
    $firstRevokedAt = (string) DB::table('service_clients')->where('client_id', 'revidem')->value('revoked_at');

    // Egy másodperc múlva: ha a második hívás felülírná, az időbélyeg ezt
    // elárulná.
    sleep(1);
    $this->clients->revoke('revidem', 'reason-ref-2', 'Anna');

    $secondRevokedAt = (string) DB::table('service_clients')->where('client_id', 'revidem')->value('revoked_at');

    expect($secondRevokedAt)->toBe($firstRevokedAt)
        ->and(DB::table('audit_logs')->where('action', 'service_client.revoked')->count())->toBe(1);
});

it('ismeretlen klienst visszavonni nem lehet', function () {
    sc_as_member('admin');

    expect(fn () => $this->clients->revoke('nope', 'r', 'Anna'))->toThrow(InvalidArgumentException::class);
});

it('a hitelesítő attesztálásához owner kell, admin nem elég', function () {
    sc_as_member('admin');
    $this->clients->register('attestme', 'Attest', [], 'attestme', null, 'Anna');

    expect(fn () => $this->clients->attestCredential('attestme', 'owner-anna'))->toThrow(NotAllowed::class);

    sc_as_member('owner');
    $this->clients->attestCredential('attestme', 'owner-anna');

    expect($this->clients->find('attestme')->credentialStatus)->toBe(CredentialStatus::Active);
});

it('az attesztálás idempotens — másodszor nem ír új audit sort', function () {
    sc_as_member('admin');
    $this->clients->register('idem', 'Idem', [], 'idem', null, 'Anna');

    sc_as_member('owner');
    $this->clients->attestCredential('idem', 'owner-anna');
    $this->clients->attestCredential('idem', 'owner-anna');

    expect(DB::table('audit_logs')->where('action', 'service_client.credential_attested')->count())->toBe(1);
});

it('egy VISSZAVONT kliens hitelesítőjét nem lehet attesztálni (SHOULD #3)', function () {
    sc_as_member('admin');
    $this->clients->register('revoked-attest', 'Revoked Attest', [], 'revoked-attest', null, 'Anna');
    $this->clients->revoke('revoked-attest', 'r', 'Anna');

    sc_as_member('owner');
    expect(fn () => $this->clients->attestCredential('revoked-attest', 'owner-anna'))
        ->toThrow(InvalidArgumentException::class);
});

it('a rendszer minden műveletet elvégezhet', function () {
    $client = $this->clients->register('sys', 'Sys', ['tokens.read', 'catalog.write'], 'sys', null, 'system');
    expect($client->clientId)->toBe('sys');

    $this->clients->attestCredential('sys', 'system');
    $this->clients->revoke('sys', 'r', 'system');
});

it('szolgáltatás-kliens semmit nem ér el', function () {
    app(CurrentActor::class)->bind(AuditActor::serviceClient('ventsign'), ['owner']);

    expect(fn () => $this->clients->register('x', 'X', [], 'x', null, 'Anna'))->toThrow(NotAllowed::class);
});

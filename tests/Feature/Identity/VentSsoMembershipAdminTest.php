<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Contracts\MembershipAdmin;
use App\Modules\Identity\Domain\MemberChange;
use App\Modules\Identity\Domain\MemberReason;
use App\Modules\Identity\Domain\MemberRole;
use App\Modules\Identity\Domain\MembershipAdminUnavailable;
use App\Modules\Identity\Domain\MembershipRefusal;
use App\Modules\Identity\Domain\MembershipRefused;
use App\Modules\Identity\Infrastructure\Sso\AuditedMembershipAdmin;
use App\Modules\Identity\Infrastructure\Sso\NullMembershipAdmin;
use App\Modules\Identity\Infrastructure\Sso\VentSsoMembershipAdmin;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\Support\FakeVentSsoMemberApi as Api;

/**
 * A ventSSO tagkezelő API (v1.15) adaptere: client_credentials token, `reason`
 * és `on_behalf_of` minden íráson, a hibakódok domain-kivételek. Külső hívás
 * nincs — a ventSSO-t `Http::fake` játssza.
 */
beforeEach(function () {
    $this->api = Api::install();
    $this->change = fn (string $actor = '42', ?string $key = 'key-1') => new MemberChange($actor, MemberReason::NewColleague, $key);
    $this->admin = fn (): MembershipAdmin => app(VentSsoMembershipAdmin::class);
});

it('a konfigurált környezetben a szerződés a ventSSO adapterre oldódik, különben null driverre', function () {
    expect(app(MembershipAdmin::class)->isConfigured())->toBeTrue();

    config()->set('ventpay.identity.membership.client_secret', null);
    app()->forgetInstance(MembershipAdmin::class);

    expect(app(MembershipAdmin::class)->isConfigured())->toBeFalse();
});

it('a tagokat members:read tokennel, client_secret_basic-kel és a resource-szal listázza', function () {
    $this->api->answer(200, ['data' => [Api::member('11', 'admin'), Api::member('12', 'owner', 'active', 'Olga')], 'meta' => ['last_page' => 1]]);

    $members = ($this->admin)()->members();

    expect($members)->toHaveCount(2)
        ->and($members[0]->userId)->toBe('11')
        ->and($members[0]->role)->toBe('admin')
        ->and($members[1]->role)->toBe('owner')
        ->and($members[1]->name)->toBe('Olga');

    $token = $this->api->tokenCalls()[0];
    expect($token['grant_type'])->toBe('client_credentials')
        ->and($token['scope'])->toBe('members:read')
        ->and($token['resource'])->toBe('https://sso.example/api/admin/v1')
        ->and($token->hasHeader('Authorization', 'Basic '.base64_encode('members-client:members-secret')))->toBeTrue();

    $call = $this->api->apiCalls()[0];
    expect($call->method())->toBe('GET')
        ->and($call->url())->toStartWith(Api::API)
        ->and($call->hasHeader('Authorization', 'Bearer svc-token-1'))->toBeTrue();
});

it('végigmegy az oldalakon, és megáll az utolsónál', function () {
    $this->api
        ->answer(200, ['data' => [Api::member('11')], 'meta' => ['current_page' => 1, 'last_page' => 2]])
        ->answer(200, ['data' => [Api::member('12')], 'meta' => ['current_page' => 2, 'last_page' => 2]]);

    expect(array_map(fn ($m) => $m->userId, ($this->admin)()->members()))->toBe(['11', '12'])
        ->and($this->api->apiCalls())->toHaveCount(2)
        ->and($this->api->apiCalls()[1]->url())->toContain('page=2');
});

it('a tokent gyorsítótárazza: két hívás, egy kibocsátás; az olvasás és az írás tokenje külön hatókörű', function () {
    $this->api->answer(200, ['data' => []])->answer(200, ['data' => []])
        ->answer(201, ['data' => ['id' => '5', 'role' => 'member', 'status' => 'pending', 'email_masked' => 'u***@example.test', 'expires_at' => null]]);

    ($this->admin)()->members();
    ($this->admin)()->members();
    expect($this->api->tokensIssued)->toBe(1);

    ($this->admin)()->invite('new@example.test', MemberRole::Member, ($this->change)());
    expect($this->api->tokensIssued)->toBe(2)
        ->and($this->api->tokenCalls()[1]['scope'])->toBe('members:write');
});

it('a gyorsítótárba nem kerül nyers token', function () {
    $this->api->answer(200, ['data' => []]);
    ($this->admin)()->members();

    $dump = json_encode(Cache::getStore() instanceof ArrayStore ? (fn () => $this->storage)->call(Cache::getStore()) : []);

    // The entry is there (the test can fail), and it is ciphertext.
    expect($dump)->toContain('ventpay:members:token:')->not->toContain('svc-token-1');
});

it('a meghívás reason-nel, on_behalf_of-fal (egész szám) és Idempotency-Key-jel megy, e-mail nélkül a válaszban', function () {
    $this->api->answer(201, ['data' => ['id' => '5', 'role' => 'admin', 'status' => 'pending', 'email_masked' => 'n***@example.test', 'expires_at' => '2026-12-20T10:00:00+00:00']]);

    $invitation = ($this->admin)()->invite('new@example.test', MemberRole::Admin, ($this->change)('42', 'key-abc'));

    $call = $this->api->apiCalls()[0];
    expect($call->method())->toBe('POST')
        ->and($call->url())->toBe(Api::API)
        ->and($call->header('Idempotency-Key')[0])->toMatch('/^[a-f0-9]{64}$/')->not->toBe('key-abc')
        ->and($call->hasHeader('Authorization', 'Bearer svc-token-1'))->toBeTrue()
        ->and($call->data())->toMatchArray(['email' => 'new@example.test', 'role' => 'admin', 'on_behalf_of' => 42])
        ->and($call->data()['reason'])->toBeString()->and(strlen($call->data()['reason']))->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(500)
        ->and($invitation->id)->toBe('5')
        ->and($invitation->emailMasked)->toBe('n***@example.test');
});

it('a szerepkör-váltás PATCH, a deaktiválás és az újraaktiválás POST — mind reason-nel és on_behalf_of-fal', function () {
    $this->api
        ->answer(200, ['data' => Api::member('11', 'admin')])
        ->answer(200, ['data' => Api::member('11', 'admin', 'suspended')])
        ->answer(200, ['data' => Api::member('11', 'admin', 'active')]);

    $changed = ($this->admin)()->changeRole('11', MemberRole::Admin, ($this->change)());
    $off = ($this->admin)()->deactivate('11', ($this->change)());
    $on = ($this->admin)()->reactivate('11', ($this->change)());

    [$patch, $deactivate, $reactivate] = $this->api->apiCalls();

    expect($patch->method())->toBe('PATCH')->and($patch->url())->toBe(Api::API.'/11')->and($patch->data())->toMatchArray(['role' => 'admin', 'on_behalf_of' => 42])
        ->and($deactivate->method())->toBe('POST')->and($deactivate->url())->toBe(Api::API.'/11/deactivate')->and($deactivate->data())->toHaveKeys(['reason', 'on_behalf_of'])
        ->and($reactivate->url())->toBe(Api::API.'/11/reactivate')->and($reactivate->data())->toHaveKeys(['reason', 'on_behalf_of'])
        ->and($changed->role)->toBe('admin')->and($off->status)->toBe('suspended')->and($on->status)->toBe('active');
});

it('a választ a ventSSO-ból olvassa vissza, nem a kérésből', function () {
    $this->api->answer(200, ['data' => Api::member('11', 'member', 'active', 'Szerver-név')]);

    expect(($this->admin)()->changeRole('11', MemberRole::Admin, ($this->change)())->name)->toBe('Szerver-név');
});

it('on_behalf_of nélkül nem ír: a nem számjegyű ventSSO-alany nem küldhető, a hívás el sem indul', function (string $actor) {
    expect(fn () => ($this->admin)()->deactivate('11', ($this->change)($actor)))
        ->toThrow(fn (MembershipRefused $e) => expect($e->refusal)->toBe(MembershipRefusal::ActorUnknown));

    expect($this->api->apiCalls())->toBe([]);
})->with(['user-42', '', '0', '4 2', '-1']);

it('a nem számjegyű tag-azonosítóval nem épít útvonalat (útvonal-befecskendezés)', function (string $id) {
    expect(fn () => ($this->admin)()->deactivate($id, ($this->change)()))
        ->toThrow(fn (MembershipRefused $e) => expect($e->refusal)->toBe(MembershipRefusal::NotFound));

    expect($this->api->apiCalls())->toBe([]);
})->with(['../organizations', '11/reactivate', '1;2', '', 'abc']);

it('a ventSSO hibakódjait domain-kivételekre képezi', function (int $status, array $body, MembershipRefusal $expected) {
    $this->api->answer($status, $body);

    expect(fn () => ($this->admin)()->deactivate('11', ($this->change)()))
        ->toThrow(fn (MembershipRefused $e) => expect($e->refusal)->toBe($expected)->and($e->getMessage())->toBe($expected->value));
})->with([
    'owner_protected' => [409, ['error' => 'owner_protected'], MembershipRefusal::OwnerProtected],
    'member_suspended' => [409, ['error' => 'member_suspended'], MembershipRefusal::MemberSuspended],
    'already_member' => [409, ['error' => 'already_member'], MembershipRefusal::AlreadyMember],
    'invitation_pending' => [409, ['error' => 'invitation_pending'], MembershipRefusal::InvitationPending],
    'organization_suspended' => [409, ['error' => 'organization_suspended'], MembershipRefusal::OrganizationSuspended],
    'not_active' => [409, ['error' => 'not_active'], MembershipRefusal::NotActive],
    'not_suspended' => [409, ['error' => 'not_suspended'], MembershipRefusal::NotSuspended],
    'busy' => [409, ['error' => 'busy'], MembershipRefusal::Busy],
    'ismeretlen 409' => [409, ['error' => 'something_new'], MembershipRefusal::Conflict],
    'not_found' => [404, ['error' => 'not_found'], MembershipRefusal::NotFound],
    'on_behalf_of nem admin' => [422, ['message' => 'x', 'errors' => ['on_behalf_of' => ['The on_behalf_of user must be an active admin or owner of the organization.']]], MembershipRefusal::ActorNotAuthorised],
    'last_owner' => [422, ['error' => 'last_owner'], MembershipRefusal::LastOwner],
    'egyéb 422' => [422, ['message' => 'x', 'errors' => ['reason' => ['too short']]], MembershipRefusal::Invalid],
    'rate_limited' => [429, ['error' => 'rate_limited'], MembershipRefusal::RateLimited],
]);

it('a 429 Retry-After értékét átadja a kivételben', function () {
    $this->api->answer(429, ['error' => 'rate_limited'], ['Retry-After' => '30']);

    expect(fn () => ($this->admin)()->invite('a@example.test', MemberRole::Member, ($this->change)()))
        ->toThrow(fn (MembershipRefused $e) => expect($e->retryAfter)->toBe(30));
});

it('a hiba üzenete sosem hordoz e-mail-címet, titkot vagy tokent', function () {
    $this->api->answer(409, ['error' => 'already_member', 'detail' => 'new@example.test members-secret svc-token-1']);

    try {
        ($this->admin)()->invite('new@example.test', MemberRole::Member, ($this->change)());
        $this->fail('A kivétel elmaradt.');
    } catch (MembershipRefused $e) {
        expect($e->getMessage().$e->getTraceAsString())->not->toContain('new@example.test')->not->toContain('members-secret')->not->toContain('svc-token-1');
    }
});

it('401-re egyszer új tokent kér és újrapróbál; a második 401 elérhetetlenség', function () {
    $this->api->answer(401, ['error' => 'unauthenticated'])->answer(200, ['data' => [Api::member()], 'meta' => ['last_page' => 1]]);

    expect(($this->admin)()->members())->toHaveCount(1)
        ->and($this->api->tokensIssued)->toBe(2);

    $this->api->answer(401)->answer(401);
    Cache::flush();

    expect(fn () => ($this->admin)()->members())->toThrow(MembershipAdminUnavailable::class);
});

it('a 403 (hiányzó hatókör), az 5xx, a hálózati hiba és a token-elutasítás elérhetetlenség, nem „elutasítás"', function (callable $arrange) {
    $arrange($this->api);

    expect(fn () => ($this->admin)()->members())->toThrow(MembershipAdminUnavailable::class);
})->with([
    '403' => [fn (Api $api) => $api->answer(403, ['error' => 'insufficient_scope'])],
    '500' => [fn (Api $api) => $api->answer(500)],
    '503' => [fn (Api $api) => $api->answer(503)],
    'token 401' => [function (Api $api) {
        $api->tokenStatuses = [401];
    }],
    'token 500' => [function (Api $api) {
        $api->tokenStatuses = [500];
    }],
]);

it('hálózati hibára (ConnectionException) elérhetetlenséget jelez', function () {
    $this->api->connectionFails();

    expect(fn () => ($this->admin)()->members())->toThrow(MembershipAdminUnavailable::class);
});

it('az API URL a kibocsátóból épül', function () {
    $this->api->answer(200, ['data' => [], 'meta' => ['last_page' => 1]]);
    ($this->admin)()->members();

    expect($this->api->apiCalls()[0]->url())->toStartWith('https://sso.example/api/admin/v1/service/organizations/7/members');
});

it('a szervezet azonosítója csak számjegy lehet: ami nem az, azzal nem indul hívás', function (string $org) {
    config()->set('ventpay.identity.membership.organization_id', $org);
    app()->forgetInstance(MembershipAdmin::class);

    expect(app(MembershipAdmin::class)->isConfigured())->toBeFalse();
})->with(['7/../1', 'abc', ' ', '7 ']);

// --- v1.34.0 review fixes -------------------------------------------------

/** The Idempotency-Key header of the Nth member-API call. */
function sent_key(Api $api, int $index = 0): string
{
    return $api->apiCalls()[$index]->header('Idempotency-Key')[0];
}

it('a ventSSO-nak származtatott kulcs megy: 64 hex, nem a nyers ventPay-kulcs, és a törzstől, az actortól, a művelettől függ', function () {
    $this->api->answer(200, ['data' => Api::member('11', 'admin', 'suspended')])->answer(200, ['data' => Api::member('11', 'admin', 'suspended')])
        ->answer(200, ['data' => Api::member('11', 'admin', 'suspended')])->answer(200, ['data' => Api::member('11', 'admin', 'active')]);

    ($this->admin)()->deactivate('11', ($this->change)('42', 'form-key'));
    ($this->admin)()->deactivate('11', ($this->change)('42', 'form-key'));
    ($this->admin)()->deactivate('11', ($this->change)('43', 'form-key'));
    ($this->admin)()->reactivate('11', ($this->change)('42', 'form-key'));

    $keys = array_map(fn ($i) => sent_key($this->api, $i), [0, 1, 2, 3]);

    expect($keys[0])->toMatch('/^[a-f0-9]{64}$/')->not->toBe('form-key')
        ->and($keys[1])->toBe($keys[0])        // a success replay is the same key
        ->and($keys[2])->not->toBe($keys[0])   // another actor
        ->and($keys[3])->not->toBe($keys[0]);  // another operation
});

it('más törzs (javított újraküldés) más kulcsot ad, ugyanazzal a ventPay-kulccsal is', function () {
    $this->api->answer(409, ['error' => 'already_member'])
        ->answer(201, ['data' => ['id' => '5', 'role' => 'member', 'status' => 'pending', 'email_masked' => null, 'expires_at' => null]]);

    try {
        ($this->admin)()->invite('wrong@example.test', MemberRole::Member, ($this->change)());
    } catch (MembershipRefused) {
    }
    $invitation = ($this->admin)()->invite('right@example.test', MemberRole::Member, ($this->change)());

    expect($invitation->id)->toBe('5')->and(sent_key($this->api, 1))->not->toBe(sent_key($this->api, 0));
});

it('egy elutasítás után ugyanaz a kérés új kulcsot kap: a ventSSO 24 órára cache-eli a 404/409/422-t, a busy újrapróbálás nem ragad be', function () {
    $this->api->answer(409, ['error' => 'busy'])->answer(200, ['data' => Api::member('11', 'admin', 'suspended')]);

    expect(fn () => ($this->admin)()->deactivate('11', ($this->change)('42', 'same-form-key')))->toThrow(MembershipRefused::class);
    $member = ($this->admin)()->deactivate('11', ($this->change)('42', 'same-form-key'));

    expect($member->status)->toBe('suspended')->and(sent_key($this->api, 1))->not->toBe(sent_key($this->api, 0));
});

it('a bérlő is a kulcs része', function () {
    $this->api->answer(200, ['data' => Api::member('11')])->answer(200, ['data' => Api::member('11')]);

    app(TenantContext::class)->bind('11111111-1111-4111-8111-111111111111', Mode::Test);
    ($this->admin)()->deactivate('11', ($this->change)());
    app(TenantContext::class)->bind('22222222-2222-4222-8222-222222222222', Mode::Test);
    ($this->admin)()->deactivate('11', ($this->change)());

    expect(sent_key($this->api, 1))->not->toBe(sent_key($this->api, 0));
});

it('az idempotency_key_reused külön kódot kap, nem általános érvénytelenséget', function (string $error) {
    $this->api->answer(422, ['error' => $error]);

    expect(fn () => ($this->admin)()->deactivate('11', ($this->change)()))
        ->toThrow(fn (MembershipRefused $e) => expect($e->refusal)->toBe(MembershipRefusal::IdempotencyKeyReused));
})->with(['idempotency_key_reused', 'invalid_idempotency_key']);

it('az API-cím felülírása csak a kibocsátóéval azonos eredetű lehet, különben nincs hívás', function (string $override) {
    config()->set('ventpay.identity.membership.api_url', $override);

    expect(fn () => ($this->admin)()->members())->toThrow(MembershipAdminUnavailable::class);
    expect($this->api->apiCalls())->toBe([])->and($this->api->tokenCalls())->toBe([]);
})->with([
    'más gazda' => 'https://evil.example/api/admin/v1',
    'más port' => 'https://sso.example:8443/api/admin/v1',
    'más séma' => 'http://sso.example/api/admin/v1',
    'altartomány' => 'https://sso.example.evil.test/api/admin/v1',
    'userinfo trükk' => 'https://sso.example@evil.example/api/admin/v1',
    'nem URL' => 'not a url',
]);

it('az azonos eredetű felülírás (gazdanév kisbetűvel/nagybetűvel, alapértelmezett port) működik', function (string $override) {
    config()->set('ventpay.identity.membership.api_url', $override);
    $this->api->answer(200, ['data' => [], 'meta' => ['last_page' => 1]]);

    expect(($this->admin)()->members())->toBe([]);
})->with(['https://sso.example/api/admin/v1', 'https://SSO.example:443/api/admin/v1/']);

it('a gyár az eltérő eredetű felülírásnál null drivert ad, és figyelmeztetést naplóz', function () {
    config()->set('ventpay.identity.membership.api_url', 'https://evil.example/api/admin/v1');
    app()->forgetInstance(MembershipAdmin::class);
    Log::spy();

    expect(app(MembershipAdmin::class)->isConfigured())->toBeFalse();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m) => str_contains($m, 'VENTSSO_ADMIN_API_URL'))->once();
});

it('sem a token-, sem az API-hívás nem követ átirányítást', function () {
    $this->api->answer(200, ['data' => [], 'meta' => ['last_page' => 1]]);
    ($this->admin)()->members();

    expect($this->api->redirectOptions)->not->toBeEmpty()->each->toBeFalse();
});

it('a client_secret_basic nyersen megy, nem urlencode-olva: a ventSSO league/oauth2-server-e nem urldecode-ol', function () {
    config()->set('ventpay.identity.membership.client_id', 'cli.ent_1-~');
    config()->set('ventpay.identity.membership.client_secret', 'S.e~c-r_et9');
    $this->api->answer(200, ['data' => [], 'meta' => ['last_page' => 1]]);

    ($this->admin)()->members();

    expect($this->api->tokenCalls()[0]->hasHeader('Authorization', 'Basic '.base64_encode('cli.ent_1-~:S.e~c-r_et9')))->toBeTrue();
});

it('az e-mail-cím #[SensitiveParameter]: nem kerül stack trace-be', function (string $class) {
    $parameter = (new ReflectionMethod($class, 'invite'))->getParameters()[0];

    expect($parameter->getName())->toBe('email')
        ->and(array_map(fn ($a) => $a->getName(), $parameter->getAttributes()))->toContain(SensitiveParameter::class);
})->with([VentSsoMembershipAdmin::class, NullMembershipAdmin::class, AuditedMembershipAdmin::class]);

it('elveszett válasz (timeout, a ventSSO már alkalmazta): az újrapróbálás UGYANAZT a kulcsot küldi, a ventSSO az eredeti sikert játssza vissza, és egyszer fut', function () {
    $this->api->answerThenLose(200, ['data' => Api::member('11', 'admin', 'suspended')]);

    expect(fn () => ($this->admin)()->deactivate('11', ($this->change)('42', 'form-key')))->toThrow(MembershipAdminUnavailable::class);
    $member = ($this->admin)()->deactivate('11', ($this->change)('42', 'form-key'));

    expect($member->status)->toBe('suspended')
        ->and($this->api->sentKeys)->toHaveCount(2)->and($this->api->sentKeys[1])->toBe($this->api->sentKeys[0])
        ->and($this->api->executed)->toBe(1);
});

it('az 5xx-et a ventSSO nem tárolja: ugyanazzal a kulccsal az újrapróbálás lefut', function () {
    $this->api->answer(503)->answer(200, ['data' => Api::member('11', 'admin', 'suspended')]);

    expect(fn () => ($this->admin)()->deactivate('11', ($this->change)('42', 'form-key')))->toThrow(MembershipAdminUnavailable::class);

    expect(($this->admin)()->deactivate('11', ($this->change)('42', 'form-key'))->status)->toBe('suspended')
        ->and(sent_key($this->api, 1))->toBe(sent_key($this->api, 0))
        ->and($this->api->executed)->toBe(2);
});

<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Contracts\ServiceTokenVerifier;
use App\Modules\Identity\Domain\InvalidServiceToken;
use App\Modules\Identity\Infrastructure\Sso\DevServiceTokenVerifier;
use App\Modules\Identity\Infrastructure\Sso\VentSsoServiceTokenVerifier;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RefreshesSchema;
use Tests\Support\FakeVentSso;

uses(RefreshesSchema::class);

/**
 * The production service-token path (Vemoa M3.4, 2026-10-23): a ventSSO
 * `client_credentials` access token for the ventPay resource, verified
 * against ventSSO's published keys — signature, `iss`, `aud`, `exp`/`nbf`
 * with a small leeway — and resolved to a service client row through its
 * `tenant_id` claim. The row stays the ceiling for every scope, and a
 * revoked or unattested client is refused on every request (HUMAN-QUEUE
 * #80 (c)).
 */
beforeEach(function () {
    $this->sso = FakeVentSso::install();
    $this->context = app(TenantContext::class);

    $this->tenant = Tenant::create(['slug' => 'svc-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
    $this->client = active_service_client([
        'client_id' => 'vemoa-client',
        'name' => 'Vemoa',
        'scopes' => ['subscriptions.read', 'subscriptions.write', 'entitlements.read', 'invoices.read', 'catalog.read'],
        'customer_ref_prefix' => 'vemoa',
    ]);
    $this->context->forget();

    $this->verifier = app(ServiceTokenVerifier::class);
});

it('egy konfigurált kibocsátóval a ventSSO-ellenőrző a kötés, nem a fejlesztői', function () {
    expect($this->verifier)->toBeInstanceOf(VentSsoServiceTokenVerifier::class);
});

it('egy érvényes ventSSO service tokent feloldja a kliensre, a ventpay: névtérből a saját scope-jaira', function () {
    $identity = $this->verifier->verify($this->sso->serviceToken([
        'tenant_id' => $this->tenant->id,
        'scopes' => ['ventpay:subscriptions.read', 'ventpay:invoices.read'],
    ]));

    expect($identity->clientId)->toBe('vemoa-client')
        ->and($identity->tenantId)->toBe($this->tenant->id)
        ->and($identity->scopes)->toBe(['subscriptions.read', 'invoices.read'])
        ->and($identity->livemode)->toBeFalse();
});

it('a `scope` szöveges alakot (RFC 9068) is érti', function () {
    $identity = $this->verifier->verify($this->sso->serviceToken([
        'tenant_id' => $this->tenant->id,
        'scopes' => null,
        'scope' => 'ventpay:entitlements.read ventpay:catalog.read',
    ]));

    expect($identity->scopes)->toBe(['entitlements.read', 'catalog.read']);
});

it('a token nem kaphat többet, mint a kliens sora — a sor a plafon', function () {
    $identity = $this->verifier->verify($this->sso->serviceToken([
        'tenant_id' => $this->tenant->id,
        'scopes' => ['ventpay:subscriptions.read', 'ventpay:reporting.read', 'ventpay:catalog.write'],
    ]));

    expect($identity->scopes)->toBe(['subscriptions.read']);
});

it('scope nélküli token semmit sem kap — nem a kliens teljes halmazát', function () {
    $identity = $this->verifier->verify($this->sso->serviceToken([
        'tenant_id' => $this->tenant->id,
        'scopes' => [],
    ]));

    expect($identity->scopes)->toBe([]);
});

it('elutasítja', function (array|Closure $claims) {
    // Időfüggő esetek zárásként: a dataset a fájl betöltésekor értékelődik
    // ki, és egy teljes futásban percekkel a teszt előtt — egy beégetett
    // `time() + 120` addigra a múltban van.
    $claims = $claims instanceof Closure ? $claims() : $claims;
    $claims = array_map(fn (mixed $v): mixed => $v === '@tenant' ? $this->tenant->id : $v, $claims);

    expect(fn () => $this->verifier->verify($this->sso->serviceToken($claims)))
        ->toThrow(InvalidServiceToken::class);
})->with([
    'idegen kibocsátó' => [['tenant_id' => '@tenant', 'iss' => 'https://evil.example']],
    'kibocsátó nélkül' => [['tenant_id' => '@tenant', 'iss' => null]],
    'idegen audience (a ventSSO saját kliense)' => [['tenant_id' => '@tenant', 'aud' => 'client-uuid']],
    'egy másik erőforrásnak szóló token' => [['tenant_id' => '@tenant', 'aud' => 'https://api.ventmail.app']],
    'lejárt, a türelmi időn túl' => [fn () => ['tenant_id' => '@tenant', 'iat' => time() - 1000, 'nbf' => time() - 1000, 'exp' => time() - 31]],
    'még nem érvényes, a türelmi időn túl' => [fn () => ['tenant_id' => '@tenant', 'nbf' => time() + 120]],
    'lejárat nélkül' => [['tenant_id' => '@tenant', 'exp' => null]],
    'tenant_id nélkül' => [[]],
    'nem uuid tenant_id' => [['tenant_id' => 'alpha']],
    'ismeretlen kliens' => [['tenant_id' => '@tenant', 'sub' => 'someone-else']],
    'felhasználói token (szám sub)' => [['tenant_id' => '@tenant', 'sub' => '42']],
    'ügynök tokenje (act)' => [['tenant_id' => '@tenant', 'act' => ['sub' => 'agent-1', 'client_kind' => 'agent']]],
    'eltérő client_id és sub' => [['tenant_id' => '@tenant', 'client_id' => 'other']],
]);

it('a türelmi időn belül lejárt token még átmegy (óraeltérés)', function () {
    $identity = $this->verifier->verify($this->sso->serviceToken([
        'tenant_id' => $this->tenant->id,
        'iat' => time() - 1000,
        'nbf' => time() - 1000,
        'exp' => time() - 10,
    ]));

    expect($identity->clientId)->toBe('vemoa-client');
});

it('egy idegen kulccsal aláírt tokent elutasít', function () {
    expect(fn () => $this->verifier->verify($this->sso->serviceToken(['tenant_id' => $this->tenant->id], foreignKey: true)))
        ->toThrow(InvalidServiceToken::class);
});

it('a nyilvános kulccsal HS256-ban aláírt tokent elutasít (alg-csere)', function () {
    $token = $this->sso->hs256Token([
        'iss' => FakeVentSso::ISSUER,
        'aud' => FakeVentSso::RESOURCE,
        'sub' => 'vemoa-client',
        'tenant_id' => $this->tenant->id,
        'exp' => time() + 900,
        'scopes' => ['ventpay:subscriptions.read'],
    ]);

    expect(fn () => $this->verifier->verify($token))->toThrow(InvalidServiceToken::class);
});

it('alg=none tokent elutasít', function () {
    $b64 = fn (array $v): string => rtrim(strtr(base64_encode((string) json_encode($v)), '+/', '-_'), '=');
    $token = $b64(['alg' => 'none', 'typ' => 'JWT']).'.'.$b64([
        'iss' => FakeVentSso::ISSUER, 'aud' => FakeVentSso::RESOURCE, 'sub' => 'vemoa-client',
        'tenant_id' => $this->tenant->id, 'exp' => time() + 900, 'scopes' => ['ventpay:subscriptions.read'],
    ]).'.';

    expect(fn () => $this->verifier->verify($token))->toThrow(InvalidServiceToken::class);
});

it('a fejlesztői tokent a ventSSO-ellenőrző nem fogadja el', function () {
    $dev = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'vemoa-client', 'tenant_id' => $this->tenant->id, 'scope' => 'subscriptions.read',
    ]));

    expect(fn () => $this->verifier->verify($dev))->toThrow(InvalidServiceToken::class);
});

it('kulcsforgatás után az új kulcsot egy JWKS-újralekéréssel megtalálja', function () {
    // Az első token betölti és gyorsítótárazza a régi kulcsot.
    $this->verifier->verify($this->sso->serviceToken(['tenant_id' => $this->tenant->id]));

    $this->sso->rotate();

    $identity = $this->verifier->verify($this->sso->serviceToken(['tenant_id' => $this->tenant->id]));

    expect($identity->clientId)->toBe('vemoa-client');
    expect(collect(Http::recorded())->filter(
        fn (array $pair): bool => str_ends_with($pair[0]->url(), '/.well-known/jwks.json')
    ))->toHaveCount(2);
});

it('a JWKS-t gyorsítótárazza: két kérés egy letöltés', function () {
    $this->verifier->verify($this->sso->serviceToken(['tenant_id' => $this->tenant->id]));
    $this->verifier->verify($this->sso->serviceToken(['tenant_id' => $this->tenant->id]));

    expect(collect(Http::recorded())->filter(
        fn (array $pair): bool => $pair[0] instanceof Request && str_ends_with($pair[0]->url(), '/.well-known/jwks.json')
    ))->toHaveCount(1);
});

it('visszavont vagy nem attesztált kliens tokenjét elutasítja — minden kérésnél, nem csak a lejáratkor', function (array $change) {
    $token = $this->sso->serviceToken(['tenant_id' => $this->tenant->id]);
    $this->verifier->verify($token);

    $this->context->runFor($this->tenant->id, fn () => $this->client->update($change), Mode::Test);

    expect(fn () => $this->verifier->verify($token))->toThrow(InvalidServiceToken::class);
})->with([
    'visszavonva' => [['revoked_at' => now()]],
    'függőben' => [['credential_status' => 'pending_ventsso']],
]);

it('végponttól végpontig: érvényes token 200, a scope hiánya 403, rossz token 401', function () {
    $good = $this->sso->serviceToken(['tenant_id' => $this->tenant->id, 'scopes' => ['ventpay:catalog.read']]);
    $noScope = $this->sso->serviceToken(['tenant_id' => $this->tenant->id, 'scopes' => ['ventpay:entitlements.read']]);
    $bad = $this->sso->serviceToken(['tenant_id' => $this->tenant->id, 'scopes' => ['ventpay:catalog.read']], foreignKey: true);

    test()->withHeaders(['Authorization' => 'Bearer '.$good])->getJson('/v1/catalog/plans')->assertOk();
    test()->withHeaders(['Authorization' => 'Bearer '.$noScope])->getJson('/v1/catalog/plans')->assertForbidden();
    test()->withHeaders(['Authorization' => 'Bearer '.$bad])->getJson('/v1/catalog/plans')->assertUnauthorized();
});

it('ha a ventSSO nem érhető el, a kérés 401 — zárva hibázik, nem nyitva', function () {
    $this->sso->goDown();
    cache()->flush();

    $token = $this->sso->serviceToken(['tenant_id' => $this->tenant->id, 'scopes' => ['ventpay:catalog.read']]);

    test()->withHeaders(['Authorization' => 'Bearer '.$token])->getJson('/v1/catalog/plans')->assertUnauthorized();
});

it('kibocsátó nélkül a fejlesztői ellenőrző a kötés, és élesben (production) mindent elutasít', function () {
    config()->set('ventpay.family.ventsso_issuer', '');
    config()->set('ventpay.identity.dev_tokens', true);
    app()->forgetInstance(ServiceTokenVerifier::class);

    $verifier = app(ServiceTokenVerifier::class);
    expect($verifier)->toBeInstanceOf(DevServiceTokenVerifier::class);

    $dev = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'vemoa-client', 'tenant_id' => $this->tenant->id, 'scope' => 'subscriptions.read',
    ]));

    app()->detectEnvironment(fn () => 'production');

    try {
        expect(fn () => $verifier->verify($dev))->toThrow(InvalidServiceToken::class);
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
});

it('egy órásnál hosszabb élettartamú tokent elutasít', function () {
    expect(fn () => $this->verifier->verify($this->sso->serviceToken([
        'tenant_id' => $this->tenant->id,
        'exp' => time() + 7200,
    ])))->toThrow(InvalidServiceToken::class);
});

it('egy kitalált kid percenként egyszer kér új JWKS-t, és nem zárja ki a valódi rotációt', function () {
    $this->verifier->verify($this->sso->serviceToken(['tenant_id' => $this->tenant->id]));

    $forged = function (string $kid): string {
        $b64 = fn (array $v): string => rtrim(strtr(base64_encode((string) json_encode($v)), '+/', '-_'), '=');

        return $b64(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $kid]).'.'.$b64(['sub' => 'x']).'.'.$b64(['sig']);
    };

    // Ugyanaz a kitalált kid kétszer: egy újralekérés, nem kettő.
    foreach ([1, 2] as $ignored) {
        expect(fn () => $this->verifier->verify($forged('invented')))->toThrow(InvalidServiceToken::class);
    }

    $fetches = fn (): int => collect(Http::recorded())->filter(
        fn (array $pair): bool => str_ends_with($pair[0]->url(), '/.well-known/jwks.json')
    )->count();

    expect($fetches())->toBe(2);

    // A valódi rotáció a saját kid-jével még újra tud kérni.
    $this->sso->rotate();
    expect($this->verifier->verify($this->sso->serviceToken(['tenant_id' => $this->tenant->id]))->clientId)->toBe('vemoa-client')
        ->and($fetches())->toBe(3);
});

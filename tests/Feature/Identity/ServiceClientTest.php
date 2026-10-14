<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Contracts\ServiceTokenVerifier;
use App\Modules\Identity\Domain\InvalidServiceToken;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->verifier = app(ServiceTokenVerifier::class);

    $this->alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);

    $this->context->bind($this->alpha->id, Mode::Test);
    $this->client = active_service_client([
        'client_id' => 'ventos',
        'name' => 'ventOS reporting',
        'scopes' => ['reporting.read', 'entitlements.read'],
    ]);
    $this->context->forget();
});

/**
 * A Null verifier fejlesztői tokenje: a ventSSO-ig ez a seam.
 *
 * @param  array<string, mixed>  $overrides
 */
function service_client_token(array $overrides = []): string
{
    return 'dev.'.base64_encode((string) json_encode(array_merge([
        'aud' => 'ventpay',
        'azp' => 'ventos',
        'tenant_id' => null,
        'scope' => 'reporting.read entitlements.read',
    ], $overrides)));
}

it('érvényes token feloldja a service klienst a scope-jaival', function () {
    $identity = $this->verifier->verify(service_client_token(['tenant_id' => $this->alpha->id]));

    expect($identity->clientId)->toBe('ventos')
        ->and($identity->tenantId)->toBe($this->alpha->id)
        ->and($identity->allows('reporting.read'))->toBeTrue()
        ->and($identity->allows('entitlements.read'))->toBeTrue();
});

it('a nem adott scope-ot elutasítja', function () {
    $identity = $this->verifier->verify(service_client_token(['tenant_id' => $this->alpha->id]));

    expect($identity->allows('payments.write'))->toBeFalse()
        ->and($identity->allows('reporting'))->toBeFalse()
        ->and($identity->allows('reporting.read.extra'))->toBeFalse();
});

it('a tokenben kért scope nem lehet több, mint amit a kliens kapott', function () {
    // A token kérhet többet; a kliensre rögzített halmaz a plafon.
    $identity = $this->verifier->verify(service_client_token([
        'tenant_id' => $this->alpha->id,
        'scope' => 'reporting.read payments.write',
    ]));

    expect($identity->allows('payments.write'))->toBeFalse()
        ->and($identity->allows('reporting.read'))->toBeTrue()
        ->and($identity->scopes)->toBe(['reporting.read']);
});

it('idegen audience esetén elutasít', function () {
    expect(fn () => $this->verifier->verify(service_client_token([
        'tenant_id' => $this->alpha->id,
        'aud' => 'ventmail',
    ])))->toThrow(InvalidServiceToken::class);
});

it('ismeretlen kliens esetén elutasít', function () {
    expect(fn () => $this->verifier->verify(service_client_token([
        'tenant_id' => $this->alpha->id,
        'azp' => 'idegen',
    ])))->toThrow(InvalidServiceToken::class);
});

it('visszavont kliens esetén elutasít', function () {
    $this->context->runFor($this->alpha->id, fn () => $this->client->update(['revoked_at' => now()]), Mode::Test);

    expect(fn () => $this->verifier->verify(service_client_token(['tenant_id' => $this->alpha->id])))
        ->toThrow(InvalidServiceToken::class);
});

it('egy FÜGGŐBEN LÉVŐ (pending_ventsso) hitelesítő nem tud hitelesíteni — SHOULD #3', function () {
    // `register()` mindig `pending_ventsso`-val indít; ez a fixture ugyanazt
    // közvetlenül állítja be, hogy a `DevServiceTokenVerifier` saját
    // ellenőrzését mérje, a regisztráció mellékhatásaitól függetlenül.
    $this->context->runFor(
        $this->alpha->id,
        fn () => $this->client->update(['credential_status' => 'pending_ventsso']), Mode::Test
    );

    expect(fn () => $this->verifier->verify(service_client_token(['tenant_id' => $this->alpha->id])))
        ->toThrow(InvalidServiceToken::class);
});

it('visszavonás UTÁN a következő kérés 401 — végponttól végpontig', function () {
    // Nem a kontraktust hívja közvetlenül, hanem egy valódi /v1 kérést küld:
    // a kódnak azt kell bizonyítania, hogy a visszavonás a TELJES útvonalon
    // érvényesül, a tenant-feloldáson át a válaszig.
    $this->context->runFor($this->alpha->id, fn () => $this->client->update(['revoked_at' => now()]), Mode::Test);

    $token = service_client_token(['tenant_id' => $this->alpha->id]);

    test()->withHeaders(['Authorization' => 'Bearer '.$token])
        ->getJson('/v1/catalog/plans')
        ->assertStatus(401);
});

it('tenant nélküli token esetén elutasít', function () {
    expect(fn () => $this->verifier->verify(service_client_token()))
        ->toThrow(InvalidServiceToken::class);
});

it('értelmezhetetlen token esetén elutasít', function (string $token) {
    expect(fn () => $this->verifier->verify($token))->toThrow(InvalidServiceToken::class);
})->with([
    'empty' => '',
    'garbage' => 'not-a-token',
    'wrong prefix' => 'bearer.eyJhIjoxfQ==',
    'not json' => 'dev.'.'bm90IGpzb24=',
]);

it('a kliens táblája nem tárol titkot', function () {
    // A sémát kérdezzük, nem a modell memóriabeli attribútumait: az utóbbi
    // akkor is zöld marad, ha holnap valaki client_secret oszlopot ad hozzá.
    $columns = array_map(
        fn (object $c): string => (string) $c->column_name,
        DB::select(
            "select column_name from information_schema.columns
             where table_schema = 'public' and table_name = 'service_clients'"
        )
    );

    foreach ($columns as $column) {
        expect($column)->not->toContain('secret')
            ->and($column)->not->toContain('password')
            ->and($column)->not->toContain('token');
    }
});

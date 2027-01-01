<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Specifikáció 16: a token-végpontok, és a ventSign kanonikus esete —
 * **1 lezárt aláírás = 1 token.**
 *
 * A fogyasztás bejelentője egy másik szolgáltatás, ami újrapróbál. A végpont
 * ezért kétféle kulcsot ismer: a platformét (ugyanaz a KÉRÉS ugyanazt a
 * választ kapja) és a domainét (ugyanaz az ALÁÍRÁS egyszer kerül pénzbe,
 * akárhány kérésből is).
 */
beforeEach(function () {
    Queue::fake();

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    active_service_client([
        'customer_ref_prefix' => 'ventsign', 'client_id' => 'ventsign',
        'name' => 'ventSign',
        'scopes' => ['tokens.read', 'tokens.write'],
    ]);

    $this->customer = app(Customers::class)->create('Aláíró Kft.', null, 'ventsign:tenant_7')->id;

    $wallet = app(TokenWallets::class)->open($this->customer, 'ventsign');
    app(TokenWallets::class)->purchase($wallet->id, 100, 'pkg:starter');

    $this->context->forget();
});

function token_token(string $tenantId, string $scope = 'tokens.read tokens.write'): string
{
    return 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay',
        'azp' => 'ventsign',
        'tenant_id' => $tenantId,
        'scope' => $scope,
    ]));
}

/**
 * @param  array<string, mixed>  $payload
 */
function post_tokens(string $uri, array $payload, string $tenantId, ?string $key = null): TestResponse
{
    return test()->withHeaders([
        'Authorization' => 'Bearer '.token_token($tenantId),
        'Idempotency-Key' => $key ?? (string) Str::uuid(),
    ])->postJson($uri, $payload);
}

it('az egyenleg lekérdezhető', function () {
    $this->withHeaders(['Authorization' => 'Bearer '.token_token($this->tenant->id)])
        ->getJson('/v1/tokens/balance?customer_ref=ventsign:tenant_7&product=ventsign')
        ->assertOk()
        ->assertJsonPath('balance', 100)
        ->assertJsonPath('product', 'ventsign');
});

it('EGY lezárt aláírás EGY token — végponttól végpontig', function () {
    post_tokens('/v1/tokens/consume', [
        'customer_ref' => 'ventsign:tenant_7',
        'product' => 'ventsign',
        'consumption_key' => 'ventsign:envelope_9f3a',
    ], $this->tenant->id)
        ->assertOk()
        ->assertJsonPath('tokens', 1)
        ->assertJsonPath('balance_after', 99);
});

it('ugyanaz az ALÁÍRÁS más kéréssel sem kerül kétszer pénzbe', function () {
    // Külön Idempotency-Key, tehát a platform szintjén két KÜLÖNBÖZŐ kérés —
    // a domain szintjén viszont ugyanaz az aláírás.
    $payload = [
        'customer_ref' => 'ventsign:tenant_7',
        'product' => 'ventsign',
        'consumption_key' => 'ventsign:envelope_9f3a',
    ];

    post_tokens('/v1/tokens/consume', $payload, $this->tenant->id)->assertOk();
    $second = post_tokens('/v1/tokens/consume', $payload, $this->tenant->id)->assertOk();

    // A bérlőt a kérés middleware-e köti be; a teszt saját lekérdezése a
    // beforeEach `forget()`-je után kötés nélkül futna, és az RLS helyesen
    // semmit nem mutatna.
    $this->context->bind($this->tenant->id, Mode::Test);

    expect($second->json('balance_after'))->toBe(99)
        ->and(DB::table('token_transactions')->where('kind', 'consumption')->count())->toBe(1);
});

it('ugyanaz a KÉRÉS ugyanazt a választ kapja', function () {
    $key = (string) Str::uuid();
    $payload = [
        'customer_ref' => 'ventsign:tenant_7',
        'product' => 'ventsign',
        'consumption_key' => 'ventsign:envelope_b',
    ];

    $first = post_tokens('/v1/tokens/consume', $payload, $this->tenant->id, $key);
    $second = post_tokens('/v1/tokens/consume', $payload, $this->tenant->id, $key);

    expect($second->json('movement_id'))->toBe($first->json('movement_id'));
});

it('kulcs NÉLKÜL nincs fogyasztás', function () {
    post_tokens('/v1/tokens/consume', [
        'customer_ref' => 'ventsign:tenant_7',
        'product' => 'ventsign',
    ], $this->tenant->id)->assertStatus(422);
});

it('a FEDEZETLEN fogyasztás 409, nem 500', function () {
    // A hívó appnak ez döntési pont: blokkol vagy vásárlást ajánl. Egy 500
    // arra tanítaná, hogy a ventPay hibázott.
    post_tokens('/v1/tokens/consume', [
        'customer_ref' => 'ventsign:tenant_7',
        'product' => 'ventsign',
        'tokens' => 500,
        'consumption_key' => 'ventsign:envelope_c',
    ], $this->tenant->id)
        ->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/insufficient-tokens');
});

it('a vásárlás növeli az egyenleget', function () {
    post_tokens('/v1/tokens/purchase', [
        'customer_ref' => 'ventsign:tenant_7',
        'product' => 'ventsign',
        'tokens' => 50,
        'reference' => 'pkg:extra',
    ], $this->tenant->id)
        ->assertStatus(201)
        ->assertJsonPath('balance', 150);
});

it('ISMERETLEN ügyfélre 404', function () {
    post_tokens('/v1/tokens/consume', [
        'customer_ref' => 'ventsign:nincs',
        'product' => 'ventsign',
        'consumption_key' => 'ventsign:envelope_d',
    ], $this->tenant->id)->assertStatus(404);
});

it('írás-jogosultság nélkül nem fogyaszt', function () {
    $this->withHeaders([
        'Authorization' => 'Bearer '.token_token($this->tenant->id, 'tokens.read'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson('/v1/tokens/consume', [
        'customer_ref' => 'ventsign:tenant_7',
        'product' => 'ventsign',
        'consumption_key' => 'ventsign:envelope_e',
    ])->assertStatus(403);
});

it('MÁSIK bérlő nem látja ezt a tárcát', function () {
    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC']);

    $this->context->bind($beta->id, Mode::Test);
    active_service_client(['customer_ref_prefix' => 'ventsign', 'client_id' => 'ventsign', 'name' => 'Másik', 'scopes' => ['tokens.read']]);
    $this->context->forget();

    $this->withHeaders(['Authorization' => 'Bearer '.token_token($beta->id, 'tokens.read')])
        ->getJson('/v1/tokens/balance?customer_ref=ventsign:tenant_7&product=ventsign')
        ->assertStatus(404);
});

it('a lejárati dátum végigmegy a vásárláson', function () {
    post_tokens('/v1/tokens/purchase', [
        'customer_ref' => 'ventsign:tenant_7',
        'product' => 'ventsign',
        'tokens' => 20,
        'reference' => 'pkg:lejaro',
        // A mai naphoz képest: egy rögzített dátum egyszer a múltba kerül.
        'expires_at' => $expires = now()->addMonth()->startOfSecond()->toIso8601String(),
    ], $this->tenant->id)->assertStatus(201);

    $this->context->bind($this->tenant->id, Mode::Test);

    $lot = DB::table('token_transactions')->where('reference', 'pkg:lejaro')->first();

    expect(Carbon::parse($lot->expires_at)->equalTo($expires))->toBeTrue();
});

it('az egyenleg-lekérdezés ISMERETLEN ügyfélre 404', function () {
    $this->withHeaders(['Authorization' => 'Bearer '.token_token($this->tenant->id)])
        ->getJson('/v1/tokens/balance?customer_ref=ventsign:nincs&product=ventsign')
        ->assertStatus(404);
});

it('a vásárlás ISMERETLEN ügyfélre 404', function () {
    post_tokens('/v1/tokens/purchase', [
        'customer_ref' => 'ventsign:nincs',
        'product' => 'ventsign',
        'tokens' => 10,
        'reference' => 'pkg:x',
    ], $this->tenant->id)->assertStatus(404);
});

it('a TERMÉK megadása kötelező — nincs alapértelmezett tárca', function () {
    // Egy alapértelmezett termék azt jelentené, hogy egy elgépelt kérés
    // csendben egy másik tárcából von le.
    $this->withHeaders(['Authorization' => 'Bearer '.token_token($this->tenant->id)])
        ->getJson('/v1/tokens/balance?customer_ref=ventsign:tenant_7')
        ->assertStatus(422);
});

it('az ELGÉPELT TERMÉK 404, nem üres tárca', function () {
    // A GET nem hoz létre. Egy `open()` itt azt jelentené, hogy egy
    // `tokens.read` jogú hívó korlátlanul növelheti a táblát — termékenként
    // egy sor minden elgépeléshez —, és a válasz `balance: 0` lenne: a hívó app
    // ezt úgy olvassa, hogy a vevőnek nincs egyenlege, és kizárja.
    $this->withHeaders(['Authorization' => 'Bearer '.token_token($this->tenant->id)])
        ->getJson('/v1/tokens/balance?customer_ref=ventsign:tenant_7&product=ventsing')
        ->assertStatus(404)
        ->assertJsonPath('type', 'https://ventpay.app/problems/token-wallet-not-found');

    $this->context->bind($this->tenant->id, Mode::Test);

    expect(DB::table('token_wallets')->count())->toBe(1);
});

it('az ÚJRAHASZNÁLT kulcs 409-cel jön vissza, nem csendben', function () {
    post_tokens('/v1/tokens/consume', [
        'customer_ref' => 'ventsign:tenant_7',
        'product' => 'ventsign',
        'tokens' => 1,
        'consumption_key' => 'ventsign:envelope_9f3a',
    ], $this->tenant->id)->assertOk();

    // Ugyanaz a kulcs, MÁS mennyiségre. Ez nem ismétlés, hanem hívói hiba —
    // idempotenciának álcázva örökre elrejtőzne, és a termék, ami minden
    // használatra ugyanazt a kulcsot küldi, pontosan egyszer lenne kiszámlázva.
    post_tokens('/v1/tokens/consume', [
        'customer_ref' => 'ventsign:tenant_7',
        'product' => 'ventsign',
        'tokens' => 5,
        'consumption_key' => 'ventsign:envelope_9f3a',
    ], $this->tenant->id)
        ->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/consumption-key-reused');

    $this->context->bind($this->tenant->id, Mode::Test);

    expect((int) DB::table('token_wallets')->value('balance'))->toBe(99);
});

it('a FOGYASZTÁS sem nyit tárcát', function () {
    // Egy `tokens.write` jogú kliens ötszáz elgépelt termékkel ötszáz sort
    // hagyott volna maga után: mindegyik hívás 409-cel bukik, de az `open()`
    // a bukó tranzakción KÍVÜL futott, tehát a sorok megmaradtak.
    post_tokens('/v1/tokens/consume', [
        'customer_ref' => 'ventsign:tenant_7',
        'product' => 'ventsing',
        'tokens' => 1,
        'consumption_key' => 'ventsign:envelope_x',
    ], $this->tenant->id)
        ->assertStatus(404)
        ->assertJsonPath('type', 'https://ventpay.app/problems/token-wallet-not-found');

    $this->context->bind($this->tenant->id, Mode::Test);

    expect(DB::table('token_wallets')->count())->toBe(1);
});

it('a MÚLTBELI lejárat 422, nem néma veszteség', function () {
    post_tokens('/v1/tokens/purchase', [
        'customer_ref' => 'ventsign:tenant_7',
        'product' => 'ventsign',
        'tokens' => 10,
        'reference' => 'pkg:halott',
        'expires_at' => '2020-01-01',
    ], $this->tenant->id)->assertStatus(422);
});

it('a revoke: előtagú fogyasztási kulcs foglalt — 422, és nem fogy token', function () {
    // M6.4b PR 6: ezzel az előtaggal a ventPay a jóváírt rendelés visszavont
    // tokenjeit jelöli; egy fogyasztás ilyen kulccsal összetéveszthető volna.
    post_tokens('/v1/tokens/consume', [
        'customer_ref' => 'ventsign:tenant_7',
        'product' => 'ventsign',
        'consumption_key' => ' revoke:something',
    ], $this->tenant->id)
        ->assertStatus(422)
        ->assertJsonValidationErrors('consumption_key');
});

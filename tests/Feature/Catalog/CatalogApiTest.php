<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);

    $this->alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta Kft.', 'timezone' => 'UTC']);

    foreach ([$this->alpha, $this->beta] as $tenant) {
        $this->context->bind($tenant->id, Mode::Test);
        active_service_client([
            'client_id' => 'admin',
            'name' => 'Admin console',
            'scopes' => ['catalog.read', 'catalog.write'],
        ]);
    }

    $this->context->forget();
});

/**
 * A fejlesztői service token — a ventSSO bekötéséig ez a seam.
 *
 * @param  array<string, mixed>  $overrides
 */
function admin_token(string $tenantId, array $overrides = []): string
{
    return 'dev.'.base64_encode((string) json_encode(array_merge([
        'aud' => 'ventpay',
        'azp' => 'admin',
        'tenant_id' => $tenantId,
        'scope' => 'catalog.read catalog.write',
    ], $overrides)));
}

/**
 * @param  array<string, mixed>  $payload
 */
function post_catalog(string $uri, array $payload, string $tenantId, ?string $key = null): TestResponse
{
    return test()->withHeaders([
        'Authorization' => 'Bearer '.admin_token($tenantId),
        'Idempotency-Key' => $key ?? (string) Str::uuid(),
    ])->postJson($uri, $payload);
}

it('planből verzió, árból kiadás — a katalógus végigvihető az API-n', function () {
    $plan = post_catalog('/v1/catalog/plans', [
        'product_key' => 'ventstudio',
        'plan_key' => 'pro',
        'name' => 'Pro',
    ], $this->alpha->id);

    $plan->assertCreated()->assertJsonPath('data.key', 'pro');

    $planId = $plan->json('data.id');

    $version = post_catalog("/v1/catalog/plans/{$planId}/versions", [], $this->alpha->id);
    $version->assertCreated()->assertJsonPath('data.version', 1);

    $versionId = $version->json('data.id');

    post_catalog("/v1/catalog/plan-versions/{$versionId}/prices", [
        'currency' => 'HUF',
        'interval' => 'month',
        'model' => 'flat',
        'amount_minor' => 11_900,
    ], $this->alpha->id)->assertCreated();

    post_catalog("/v1/catalog/plan-versions/{$versionId}/features", [
        'feature_key' => 'projects',
        'limit' => 50,
    ], $this->alpha->id)->assertOk();

    post_catalog("/v1/catalog/plan-versions/{$versionId}/publish", [], $this->alpha->id)
        ->assertOk()
        ->assertJsonPath('data.published', true);
});

it('a pénz minor unitban megy át a dróton, soha nem tizedes sztringként', function () {
    $planId = post_catalog('/v1/catalog/plans', [
        'product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro',
    ], $this->alpha->id)->json('data.id');

    $versionId = post_catalog("/v1/catalog/plans/{$planId}/versions", [], $this->alpha->id)->json('data.id');

    $price = post_catalog("/v1/catalog/plan-versions/{$versionId}/prices", [
        'currency' => 'HUF', 'interval' => 'month', 'model' => 'flat', 'amount_minor' => 11_900,
    ], $this->alpha->id);

    $price->assertCreated()
        ->assertJsonPath('data.amount.amount_minor', 11_900)
        ->assertJsonPath('data.amount.currency', 'HUF');

    expect($price->json('data.amount'))->not->toHaveKey('amount')
        ->and(json_encode($price->json('data.amount')))->not->toContain('119.00');
});

it('idempotencia-kulcs nélkül nem hoz létre semmit', function () {
    $response = test()->withHeaders(['Authorization' => 'Bearer '.admin_token($this->alpha->id)])
        ->postJson('/v1/catalog/plans', ['product_key' => 'p', 'plan_key' => 'k', 'name' => 'K']);

    $response->assertStatus(400);

    expect(DB::table('plans')->count())->toBe(0);
});

it('ugyanaz a kulcs ugyanazt a választ adja, nem második plant', function () {
    $key = (string) Str::uuid();
    $payload = ['product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro'];

    $first = post_catalog('/v1/catalog/plans', $payload, $this->alpha->id, $key);
    $second = post_catalog('/v1/catalog/plans', $payload, $this->alpha->id, $key);

    expect($second->json('data.id'))->toBe($first->json('data.id'));

    $this->context->bind($this->alpha->id, Mode::Test);
    expect(DB::table('plans')->count())->toBe(1);
});

it('token nélkül nincs katalógus', function () {
    expect(test()->postJson('/v1/catalog/plans', [])->status())->toBe(401);
});

it('másik tenant planjét nem látja — 404, nem 403', function () {
    // A 403 megerősítené, hogy a plan létezik. Másik tenant erőforrása innen
    // nézve nincs.
    $planId = post_catalog('/v1/catalog/plans', [
        'product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro',
    ], $this->alpha->id)->json('data.id');

    post_catalog("/v1/catalog/plans/{$planId}/versions", [], $this->beta->id)->assertNotFound();
});

it('a hibát RFC 7807 alakban adja vissza', function () {
    $response = post_catalog('/v1/catalog/plans', ['plan_key' => 'pro'], $this->alpha->id);

    $response->assertStatus(422)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonStructure(['type', 'title', 'status', 'trace_id']);
});

it('a lista cursor-alapú, nem offset', function () {
    foreach (['pro', 'team', 'enterprise'] as $key) {
        post_catalog('/v1/catalog/plans', [
            'product_key' => 'ventstudio', 'plan_key' => $key, 'name' => ucfirst($key),
        ], $this->alpha->id);
    }

    $response = test()->withHeaders(['Authorization' => 'Bearer '.admin_token($this->alpha->id)])
        ->getJson('/v1/catalog/plans?limit=2');

    $response->assertOk()->assertJsonCount(2, 'data');

    $cursor = $response->json('meta.next_cursor');

    expect($cursor)->not->toBeNull();

    $next = test()->withHeaders(['Authorization' => 'Bearer '.admin_token($this->alpha->id)])
        ->getJson('/v1/catalog/plans?limit=2&cursor='.$cursor);

    $next->assertOk()->assertJsonCount(1, 'data');

    // Az oldalak nem fedik egymást.
    $first = array_column($response->json('data'), 'id');
    expect(array_column($next->json('data'), 'id'))->not->toContain($first[0]);
});

it('a kiadott verzióhoz az API sem enged árat adni', function () {
    $planId = post_catalog('/v1/catalog/plans', [
        'product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro',
    ], $this->alpha->id)->json('data.id');

    $versionId = post_catalog("/v1/catalog/plans/{$planId}/versions", [], $this->alpha->id)->json('data.id');

    post_catalog("/v1/catalog/plan-versions/{$versionId}/prices", [
        'currency' => 'HUF', 'interval' => 'month', 'model' => 'flat', 'amount_minor' => 11_900,
    ], $this->alpha->id)->assertCreated();

    post_catalog("/v1/catalog/plan-versions/{$versionId}/publish", [], $this->alpha->id)->assertOk();

    post_catalog("/v1/catalog/plan-versions/{$versionId}/prices", [
        'currency' => 'EUR', 'interval' => 'month', 'model' => 'flat', 'amount_minor' => 2_900,
    ], $this->alpha->id)->assertStatus(409);
});

it('a sávos árat a tábláival együtt veszi fel', function () {
    $planId = post_catalog('/v1/catalog/plans', [
        'product_key' => 'ventstudio', 'plan_key' => 'usage', 'name' => 'Usage',
    ], $this->alpha->id)->json('data.id');

    $versionId = post_catalog("/v1/catalog/plans/{$planId}/versions", [], $this->alpha->id)->json('data.id');

    post_catalog("/v1/catalog/plan-versions/{$versionId}/prices", [
        'currency' => 'HUF',
        'interval' => 'month',
        'model' => 'tiered_graduated',
        'tiers' => [
            ['up_to' => 10, 'unit_amount_minor' => 100],
            ['up_to' => null, 'unit_amount_minor' => 50],
        ],
    ], $this->alpha->id)->assertCreated();

    post_catalog("/v1/catalog/plan-versions/{$versionId}/publish", [], $this->alpha->id)->assertOk();

    $show = test()->withHeaders(['Authorization' => 'Bearer '.admin_token($this->alpha->id)])
        ->getJson("/v1/catalog/plan-versions/{$versionId}");

    $show->assertOk()
        ->assertJsonPath('data.prices.0.model', 'tiered_graduated')
        ->assertJsonCount(2, 'data.prices.0.tiers');
});

it('a rossz árazási modellt nem engedi be', function () {
    $planId = post_catalog('/v1/catalog/plans', [
        'product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro',
    ], $this->alpha->id)->json('data.id');

    $versionId = post_catalog("/v1/catalog/plans/{$planId}/versions", [], $this->alpha->id)->json('data.id');

    post_catalog("/v1/catalog/plan-versions/{$versionId}/prices", [
        'currency' => 'HUF', 'interval' => 'month', 'model' => 'kitalalt', 'amount_minor' => 100,
    ], $this->alpha->id)->assertStatus(422);
});

it('a művelet auditsort hagy', function () {
    post_catalog('/v1/catalog/plans', [
        'product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro',
    ], $this->alpha->id);

    $this->context->bind($this->alpha->id, Mode::Test);

    expect(DB::table('audit_logs')->where('resource_type', 'plan')->count())->toBe(1);
});

it('a scope nélküli token nem írhat katalógust', function () {
    // A scope-ok eddig dekorációk voltak: a ServiceIdentity::allows() sehol
    // nem hívódott meg, tehát bármelyik tenant-token bármit megtehetett.
    $token = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay',
        'azp' => 'admin',
        'tenant_id' => $this->alpha->id,
        'scope' => 'usage.write',
    ]));

    test()->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson('/v1/catalog/plans', [
        'product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro',
    ])->assertStatus(403);

    expect(DB::table('plans')->count())->toBe(0);
});

it('az olvasó scope nem elég íráshoz', function () {
    $token = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay',
        'azp' => 'admin',
        'tenant_id' => $this->alpha->id,
        'scope' => 'catalog.read',
    ]));

    test()->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson('/v1/catalog/plans', [
        'product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro',
    ])->assertStatus(403);

    // Olvasni viszont tud.
    test()->withHeaders(['Authorization' => 'Bearer '.$token])
        ->getJson('/v1/catalog/plans')->assertOk();
});

it('a jogosulatlan hívó 403-at kap, nem 404-et', function () {
    // Ő már tudja, hogy a tenant létezik — benne van. Az elrejtés semmit nem
    // véd, a magyarázatot viszont elveszi.
    // Üres scope-igény az OAuth konvenció szerint a kliens teljes készletét
    // jelenti, ezért itt olyat kérünk, amit a kliens nem tart — a metszet
    // üres, és a hívónak nincs joga semmihez.
    $token = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'admin', 'tenant_id' => $this->alpha->id, 'scope' => 'usage.write',
    ]));

    test()->withHeaders(['Authorization' => 'Bearer '.$token])
        ->getJson('/v1/catalog/plans')
        ->assertStatus(403)
        ->assertHeader('Content-Type', 'application/problem+json');
});

it('az auditsor megmondja, melyik kliens tette', function () {
    // Az audit tábla append-only és évekig áll: egy rosszul attribuált sor
    // örökre rosszul attribuált. „Ki adta ki ezt a verziót, aminek az árát az
    // ügyfél most vitatja" — erre a „system" nem válasz.
    post_catalog('/v1/catalog/plans', [
        'product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro',
    ], $this->alpha->id);

    $this->context->bind($this->alpha->id, Mode::Test);

    $row = DB::table('audit_logs')->where('resource_type', 'plan')->first();

    expect($row->actor_type)->toBe('service_client')
        ->and($row->actor_id)->toBe('admin');
});

it('a katalógus minden írása auditsort hagy', function () {
    $planId = post_catalog('/v1/catalog/plans', [
        'product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro',
    ], $this->alpha->id)->json('data.id');

    $versionId = post_catalog("/v1/catalog/plans/{$planId}/versions", [], $this->alpha->id)->json('data.id');

    post_catalog("/v1/catalog/plan-versions/{$versionId}/prices", [
        'currency' => 'HUF', 'interval' => 'month', 'model' => 'flat', 'amount_minor' => 11_900,
    ], $this->alpha->id);

    post_catalog("/v1/catalog/plan-versions/{$versionId}/features", [
        'feature_key' => 'projects', 'limit' => 50,
    ], $this->alpha->id);

    post_catalog("/v1/catalog/plan-versions/{$versionId}/publish", [], $this->alpha->id);

    $this->context->bind($this->alpha->id, Mode::Test);

    // A sorszám szerint, nem az időbélyeg szerint: egy kérésen belül minden
    // sor ugyanazt a `created_at`-et kapja, és az „mi után mi" kérdésre a
    // rendezés ilyenkor véletlenszerűen válaszolt.
    expect(DB::table('audit_logs')->orderBy('sequence')->pluck('action')->all())->toBe([
        'plan.created',
        'plan_version.drafted',
        'price.added',
        'plan_feature.set',
        'plan_version.published',
    ]);
});

it('másik tenant planjére kötött kupont nem lehet felvenni', function () {
    // A validáció RLS alatt fut, tehát idegen plan azonosítója itt egyszerűen
    // nem létezik — nem 500-as idegenkulcs-hiba, amiből a hívó megtudná,
    // hogy máshol létezik.
    $planId = post_catalog('/v1/catalog/plans', [
        'product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro',
    ], $this->alpha->id)->json('data.id');

    post_catalog('/v1/catalog/coupons', [
        'code' => 'CROSS', 'duration' => 'once', 'percent_bp' => 1_000, 'plan_id' => $planId,
    ], $this->beta->id)->assertStatus(422);
});

it('a hibás modell–mező párosítást elutasítja', function () {
    // A per_unit sávokkal és összeg nélkül korábban átment, és nulla
    // egységárú — azaz ingyenes — plant hozott létre, kiadás után
    // javíthatatlanul.
    $planId = post_catalog('/v1/catalog/plans', [
        'product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro',
    ], $this->alpha->id)->json('data.id');

    $versionId = post_catalog("/v1/catalog/plans/{$planId}/versions", [], $this->alpha->id)->json('data.id');

    post_catalog("/v1/catalog/plan-versions/{$versionId}/prices", [
        'currency' => 'HUF',
        'interval' => 'month',
        'model' => 'per_unit',
        'tiers' => [['up_to' => null, 'unit_amount_minor' => 100]],
    ], $this->alpha->id)->assertStatus(422);

    expect(DB::table('prices')->count())->toBe(0);
});

it('az ütemkorlát kliensenként külön vödörben számol', function () {
    // A kulcs kliens-komponense korábban néma no-op volt: az aktort a
    // jogosultság-middleware kötötte be, ami a limiter *mögött* fut, tehát
    // minden kérés `tenant:<uuid>`-re esett. Egy integráció elszabadult
    // retry-loopja így kizárta volna a tenant összes többi kliensét.
    config()->set('ventpay.api.rate_limit_per_minute', 1);

    $this->context->bind($this->alpha->id, Mode::Test);
    active_service_client([
        'client_id' => 'reporting',
        'name' => 'Reporting',
        'scopes' => ['catalog.read'],
    ]);
    $this->context->forget();

    $adminToken = admin_token($this->alpha->id);
    $reportingToken = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'reporting', 'tenant_id' => $this->alpha->id, 'scope' => 'catalog.read',
    ]));

    test()->withHeaders(['Authorization' => 'Bearer '.$adminToken])->getJson('/v1/catalog/plans')->assertOk();
    test()->withHeaders(['Authorization' => 'Bearer '.$adminToken])->getJson('/v1/catalog/plans')->assertStatus(429);

    // A másik kliens saját vödre még nyitva van.
    test()->withHeaders(['Authorization' => 'Bearer '.$reportingToken])->getJson('/v1/catalog/plans')->assertOk();
});

it('a tenant-vödör a tenant feloldása után számol', function () {
    // A keret prioritási listája a throttle-t a route middleware elé rakja,
    // tehát a tenant-kulcsú limiter a kötés *előtt* futott, és mindenki az
    // IP-vödörben ült: a tenantonkénti plafon nem létezett. Saját middleware,
    // mert a leszármazott sem kerüli el a listát (a rendező a szülőket is
    // nézi).
    config()->set('ventpay.api.rate_limit_per_minute', 1);

    test()->withHeaders(['Authorization' => 'Bearer '.admin_token($this->alpha->id)])
        ->getJson('/v1/catalog/plans')->assertOk();

    test()->withHeaders(['Authorization' => 'Bearer '.admin_token($this->alpha->id)])
        ->getJson('/v1/catalog/plans')->assertStatus(429);

    // Másik tenant ugyanazzal a klienssel: külön vödör, nem közös.
    test()->withHeaders(['Authorization' => 'Bearer '.admin_token($this->beta->id)])
        ->getJson('/v1/catalog/plans')->assertOk();
});

it('a túllépés problem+json alakban jön, Retry-After fejléccel', function () {
    config()->set('ventpay.api.rate_limit_per_minute', 1);

    test()->withHeaders(['Authorization' => 'Bearer '.admin_token($this->alpha->id)])
        ->getJson('/v1/catalog/plans')->assertOk();

    test()->withHeaders(['Authorization' => 'Bearer '.admin_token($this->alpha->id)])
        ->getJson('/v1/catalog/plans')
        ->assertStatus(429)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader('Retry-After')
        ->assertJsonPath('status', 429);
});

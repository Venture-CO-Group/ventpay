<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Catalog\Domain\TokenPackageRejected;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Token-csomagok a katalógusban (M6.4b PR 2, spec 17).
 *
 * A csomag egycélú utalvány (tulajdonosi döntés, 2026-09-26): ez csak addig
 * igaz, amíg egy tárca — egy termék tokenjei — egyetlen adókulcs-FAJTÁHOZ
 * tartozik. Ezt az adatbázis tartja, nem a jószándék. Adókulcs a katalógusba
 * soha nem kerül, csak a fajtája. Egy csomagnak EGY ára van, forintban vagy euróban.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);

    $this->alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta Kft.', 'timezone' => 'UTC']);

    foreach ([$this->alpha, $this->beta] as $tenant) {
        $this->context->bind($tenant->id, Mode::Test);
        active_service_client([
            'client_id' => 'admin',
            'name' => 'Admin console',
            'scopes' => ['catalog.read', 'catalog.write', 'tokens.read'],
        ]);
    }

    $this->context->forget();
});

function package_token(string $tenantId, string $scope = 'catalog.read catalog.write tokens.read'): string
{
    return 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'admin', 'tenant_id' => $tenantId, 'scope' => $scope,
    ]));
}

/**
 * @param  array<string, mixed>  $payload
 */
function post_package(string $uri, array $payload, string $tenantId): TestResponse
{
    return test()->withHeaders([
        'Authorization' => 'Bearer '.package_token($tenantId),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson($uri, $payload);
}

/**
 * Az adatbázis a MEGNEVEZETT okból utasítja el — nem egy RLS- vagy
 * jogosultsági hiba miatt, ami ugyanúgy QueryException volna. Savepointban,
 * mert egy elutasított utasítás a körülötte lévő tranzakciót is megszakítaná.
 */
function refused_with(Closure $write, string $sqlstate): void
{
    try {
        DB::transaction($write);
    } catch (QueryException $e) {
        expect($e->getCode())->toBe($sqlstate);

        return;
    }

    test()->fail('Az adatbázis elfogadta az írást.');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function package_body(array $overrides = []): array
{
    return array_merge([
        'product_key' => 'ventsign',
        'package_key' => 'signatures-100',
        'name' => '100 aláírás',
        'token_count' => 100,
        'expires_after_days' => 365,
        'tax_rate_kind' => 'standard',
        'price' => ['amount_minor' => 50_000, 'currency' => 'HUF'],
    ], $overrides);
}

it('piszkozatból publikált csomag, és csak a publikált, aktív kerül eladásra', function () {
    $created = post_package('/v1/catalog/token-packages', package_body(), $this->alpha->id);

    $created->assertCreated()
        ->assertJsonPath('data.key', 'signatures-100')
        ->assertJsonPath('data.product_key', 'ventsign')
        ->assertJsonPath('data.token_count', 100)
        ->assertJsonPath('data.expires_after_days', 365)
        ->assertJsonPath('data.tax_rate_kind', 'standard')
        ->assertJsonPath('data.price.amount_minor', 50_000)
        ->assertJsonPath('data.price.currency', 'HUF')
        ->assertJsonPath('data.published', false)
        ->assertJsonPath('data.active', true);

    $id = $created->json('data.id');

    // A piszkozat nincs eladásra.
    $this->withHeaders(['Authorization' => 'Bearer '.package_token($this->alpha->id, 'tokens.read')])
        ->getJson('/v1/token-packages')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    post_package("/v1/catalog/token-packages/{$id}/publish", [], $this->alpha->id)
        ->assertOk()
        ->assertJsonPath('data.published', true);

    $this->withHeaders(['Authorization' => 'Bearer '.package_token($this->alpha->id, 'tokens.read')])
        ->getJson('/v1/token-packages')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $id)
        ->assertJsonPath('data.0.price.amount_minor', 50_000)
        // Az adókulcs fajtája a vevő app dolga sem: amit a vevő lát, az a
        // csomag, a tokenszám és az ár.
        ->assertJsonMissingPath('data.0.tax_rate_kind');

    post_package("/v1/catalog/token-packages/{$id}/deactivate", [], $this->alpha->id)
        ->assertOk()
        ->assertJsonPath('data.active', false);

    $this->withHeaders(['Authorization' => 'Bearer '.package_token($this->alpha->id, 'tokens.read')])
        ->getJson('/v1/token-packages')
        ->assertJsonCount(0, 'data');
});

it('a vevői lista termékre szűrhető', function () {
    $sign = post_package('/v1/catalog/token-packages', package_body(), $this->alpha->id)->json('data.id');
    $studio = post_package('/v1/catalog/token-packages', package_body(['product_key' => 'ventstudio', 'package_key' => 'renders-10']), $this->alpha->id)->json('data.id');

    foreach ([$sign, $studio] as $id) {
        post_package("/v1/catalog/token-packages/{$id}/publish", [], $this->alpha->id)->assertOk();
    }

    $this->withHeaders(['Authorization' => 'Bearer '.package_token($this->alpha->id, 'tokens.read')])
        ->getJson('/v1/token-packages?product_key=ventstudio')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $studio);
});

it('a vevői lista is kurzorral lapoz — nem vág le csendben', function () {
    foreach (['signatures-100', 'signatures-500'] as $key) {
        $id = post_package('/v1/catalog/token-packages', package_body(['package_key' => $key]), $this->alpha->id)->json('data.id');
        post_package("/v1/catalog/token-packages/{$id}/publish", [], $this->alpha->id)->assertOk();
    }

    $page = $this->withHeaders(['Authorization' => 'Bearer '.package_token($this->alpha->id, 'tokens.read')])
        ->getJson('/v1/token-packages?limit=1');

    $page->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.key', 'signatures-100');

    $this->withHeaders(['Authorization' => 'Bearer '.package_token($this->alpha->id, 'tokens.read')])
        ->getJson('/v1/token-packages?limit=1&cursor='.urlencode((string) $page->json('meta.next_cursor')))
        ->assertOk()
        ->assertJsonPath('data.0.key', 'signatures-500')
        ->assertJsonPath('meta.next_cursor', null);
});

it('az admin lista a piszkozatokat is mutatja, kurzorral', function () {
    post_package('/v1/catalog/token-packages', package_body(), $this->alpha->id)->assertCreated();
    post_package('/v1/catalog/token-packages', package_body(['package_key' => 'signatures-500', 'token_count' => 500]), $this->alpha->id)->assertCreated();

    $page = $this->withHeaders(['Authorization' => 'Bearer '.package_token($this->alpha->id)])
        ->getJson('/v1/catalog/token-packages?limit=1');

    $page->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.key', 'signatures-100');

    $this->withHeaders(['Authorization' => 'Bearer '.package_token($this->alpha->id)])
        ->getJson('/v1/catalog/token-packages?limit=1&cursor='.urlencode((string) $page->json('meta.next_cursor')))
        ->assertOk()
        ->assertJsonPath('data.0.key', 'signatures-500');
});

it('egy termék minden csomagja EGY adókulcs-fajtájú — különben többcélú utalvány volna', function () {
    post_package('/v1/catalog/token-packages', package_body(), $this->alpha->id)->assertCreated();

    post_package('/v1/catalog/token-packages', package_body(['package_key' => 'signatures-ebook', 'tax_rate_kind' => 'reduced']), $this->alpha->id)
        ->assertStatus(409)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'token-package-rejected'));

    // Egy másik termék másik fajtát kaphat: az másik tárca.
    post_package('/v1/catalog/token-packages', package_body(['product_key' => 'ventbook', 'tax_rate_kind' => 'reduced']), $this->alpha->id)
        ->assertCreated();
});

it('az adatbázis is megtagadja a vegyes adókulcs-fajtát, nem csak az alkalmazás', function () {
    post_package('/v1/catalog/token-packages', package_body(), $this->alpha->id)->assertCreated();

    $this->context->bind($this->alpha->id, Mode::Test);

    // 23503: az összetett idegen kulcs. A csomag fajtája nem térhet el a
    // termékétől — és a terméké sem írható át vagy nullázható, amíg csomag
    // hivatkozik rá.
    refused_with(fn () => DB::table('token_packages')->where('key', 'signatures-100')->update(['tax_rate_kind' => 'reduced']), '23503');
    refused_with(fn () => DB::table('products')->where('key', 'ventsign')->update(['token_tax_rate_kind' => 'reduced']), '23503');
    refused_with(fn () => DB::table('products')->where('key', 'ventsign')->update(['token_tax_rate_kind' => null]), '23503');
});

it('a piszkozat eldobható, és az utolsóval a termék adókulcs-fajtája felszabadul', function () {
    $id = post_package('/v1/catalog/token-packages', package_body(), $this->alpha->id)->json('data.id');

    $this->withHeaders(['Authorization' => 'Bearer '.package_token($this->alpha->id), 'Idempotency-Key' => (string) Str::uuid()])
        ->deleteJson("/v1/catalog/token-packages/{$id}")
        ->assertNoContent();

    // Egy elrontott első fajta így nem köti a terméket örökre.
    post_package('/v1/catalog/token-packages', package_body(['tax_rate_kind' => 'reduced']), $this->alpha->id)
        ->assertCreated()
        ->assertJsonPath('data.tax_rate_kind', 'reduced');

    $this->context->bind($this->alpha->id, Mode::Test);
    expect(DB::table('audit_logs')->where('resource_id', $id)->where('action', 'token_package.discarded')->exists())->toBeTrue();
});

it('amíg marad csomag, a fajta nem szabadul fel; a publikált nem dobható el', function () {
    $first = post_package('/v1/catalog/token-packages', package_body(), $this->alpha->id)->json('data.id');
    $second = post_package('/v1/catalog/token-packages', package_body(['package_key' => 'signatures-500']), $this->alpha->id)->json('data.id');

    post_package("/v1/catalog/token-packages/{$first}/publish", [], $this->alpha->id)->assertOk();

    $this->withHeaders(['Authorization' => 'Bearer '.package_token($this->alpha->id), 'Idempotency-Key' => (string) Str::uuid()])
        ->deleteJson("/v1/catalog/token-packages/{$first}")
        ->assertStatus(409);

    $this->withHeaders(['Authorization' => 'Bearer '.package_token($this->alpha->id), 'Idempotency-Key' => (string) Str::uuid()])
        ->deleteJson("/v1/catalog/token-packages/{$second}")
        ->assertNoContent();

    post_package('/v1/catalog/token-packages', package_body(['package_key' => 'x', 'tax_rate_kind' => 'reduced']), $this->alpha->id)
        ->assertStatus(409);
});

it('eurós csomag is létrehozható, és az árát a saját devizájában adja vissza', function () {
    $id = post_package('/v1/catalog/token-packages', package_body(['price' => ['amount_minor' => 1_900, 'currency' => 'EUR']]), $this->alpha->id)
        ->assertCreated()
        ->assertJsonPath('data.price.amount_minor', 1_900)
        ->assertJsonPath('data.price.currency', 'EUR')
        ->json('data.id');

    $forint = post_package('/v1/catalog/token-packages', package_body(['package_key' => 'huf-too']), $this->alpha->id)->json('data.id');

    $this->context->bind($this->alpha->id, Mode::Test);

    // Együtt olvasva is mindegyik a sajátját.
    $both = app(TokenPackages::class)->packages([$id, $forint]);

    expect($both[$id]->price->currency->code)->toBe('EUR')
        ->and($both[$id]->price->currency->exponent)->toBe(2)
        ->and($both[$forint]->price->currency->code)->toBe('HUF');
});

it('más deviza nincs, és egy csomagnak egy ára van — az adatbázisban is', function () {
    post_package('/v1/catalog/token-packages', package_body(['price' => ['amount_minor' => 12_700, 'currency' => 'USD']]), $this->alpha->id)
        ->assertStatus(422)
        ->assertJsonValidationErrors('price.currency');

    $id = post_package('/v1/catalog/token-packages', package_body(), $this->alpha->id)->json('data.id');

    $this->context->bind($this->alpha->id, Mode::Test);

    $second = fn (string $currency, string $state) => function () use ($id, $currency, $state): void {
        try {
            DB::transaction(fn () => DB::table('token_package_prices')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->alpha->id,
                'token_package_id' => $id,
                'currency' => $currency,
                'amount_minor' => 12_700,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        } catch (QueryException $e) {
            expect($e->getCode())->toBe($state);

            return;
        }

        throw new LogicException("A second {$currency} price was accepted.");
    };

    $second('USD', '23514')();
    $second('EUR', '23505')();
});

it('érvénytelen mezőket nem fogad el', function (array $overrides, string $field) {
    post_package('/v1/catalog/token-packages', package_body($overrides), $this->alpha->id)
        ->assertStatus(422)
        ->assertJsonValidationErrors($field);
})->with([
    'nulla token' => [['token_count' => 0], 'token_count'],
    'negatív lejárat' => [['expires_after_days' => 0], 'expires_after_days'],
    'ismeretlen adókulcs-fajta' => [['tax_rate_kind' => 'luxury'], 'tax_rate_kind'],
    'nulla ár' => [['price' => ['amount_minor' => 0, 'currency' => 'HUF']], 'price.amount_minor'],
    'tört ár' => [['price' => ['amount_minor' => 500.5, 'currency' => 'HUF']], 'price.amount_minor'],
    'szövegként küldött ár' => [['price' => ['amount_minor' => '500', 'currency' => 'HUF']], 'price.amount_minor'],
    'rossz kulcs' => [['package_key' => 'Nagy Betű'], 'package_key'],
]);

it('a JSON-ban 500.0-ként érkező árat sem fogadja el — az float, nem pénz', function () {
    // A PHP json_encode a 500.0-t 500-nak írná, ezért nyers törzs: a vezetéken
    // valóban `500.0` megy, amit a dekódolás floattá tesz, és amit az
    // `integer` szabály átenged. A controller saját ellenőrzése fogja meg
    // (első tiltás).
    $body = json_encode(package_body(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    $body = str_replace('"amount_minor":50000', '"amount_minor":500.0', $body);

    $this->call('POST', '/v1/catalog/token-packages', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.package_token($this->alpha->id),
        'HTTP_IDEMPOTENCY_KEY' => (string) Str::uuid(),
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $body)->assertStatus(422)->assertJsonValidationErrors('price.amount_minor');
});

it('az adatbázis a nulla tokent és a nem pozitív árat sem fogadja el', function () {
    $id = post_package('/v1/catalog/token-packages', package_body(), $this->alpha->id)->json('data.id');

    $this->context->bind($this->alpha->id, Mode::Test);

    refused_with(fn () => DB::table('token_packages')->where('id', $id)->update(['token_count' => 0]), '23514');
    refused_with(fn () => DB::table('token_package_prices')->where('token_package_id', $id)->update(['amount_minor' => 0]), '23514');
});

it('a publikált csomag befagy: se a sora, se az ára nem változik — csak kivezetni lehet', function () {
    $id = post_package('/v1/catalog/token-packages', package_body(), $this->alpha->id)->json('data.id');
    post_package("/v1/catalog/token-packages/{$id}/publish", [], $this->alpha->id)->assertOk();

    $this->context->bind($this->alpha->id, Mode::Test);

    // 23514: a fagyasztó trigger check_violation-je.
    refused_with(fn () => DB::table('token_packages')->where('id', $id)->update(['token_count' => 200]), '23514');
    refused_with(fn () => DB::table('token_packages')->where('id', $id)->update(['name' => 'Más']), '23514');
    refused_with(fn () => DB::table('token_package_prices')->where('token_package_id', $id)->update(['amount_minor' => 1]), '23514');
    refused_with(fn () => DB::table('token_package_prices')->where('token_package_id', $id)->delete(), '23514');
    refused_with(fn () => DB::table('token_packages')->where('id', $id)->delete(), '23514');
    refused_with(fn () => DB::table('token_package_prices')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->alpha->id, 'token_package_id' => $id,
        'currency' => 'HUF', 'amount_minor' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]), '23514');

    // Egy ár átmozgatása sem: se be a publikált csomag alá, se ki alóla.
    $draft = post_package('/v1/catalog/token-packages', package_body(['package_key' => 'signatures-500']), $this->alpha->id)->json('data.id');
    $this->context->bind($this->alpha->id, Mode::Test);
    refused_with(fn () => DB::table('token_package_prices')->where('token_package_id', $draft)->update(['token_package_id' => $id]), '23514');
    refused_with(fn () => DB::table('token_package_prices')->where('token_package_id', $id)->update(['token_package_id' => $draft]), '23514');

    // A kivezetés az egyetlen megengedett változás.
    DB::table('token_packages')->where('id', $id)->update(['active' => false]);

    expect(DB::table('token_packages')->where('id', $id)->value('active'))->toBeFalse();

    // Egyirányú: a kivezetett csomag nem kerül vissza az eladásba.
    refused_with(fn () => DB::table('token_packages')->where('id', $id)->update(['active' => true]), '23514');

    // Másodszor publikálni hiba, nem csendes siker.
    $this->context->forget();
    post_package("/v1/catalog/token-packages/{$id}/publish", [], $this->alpha->id)->assertStatus(409);
});

it('a kulcs termékenként egyedi', function () {
    post_package('/v1/catalog/token-packages', package_body(), $this->alpha->id)->assertCreated();
    post_package('/v1/catalog/token-packages', package_body(), $this->alpha->id)->assertStatus(409);
});

it('más bérlő csomagja nem létezik — sem a listában, sem publikálásra', function () {
    $id = post_package('/v1/catalog/token-packages', package_body(), $this->alpha->id)->json('data.id');

    post_package("/v1/catalog/token-packages/{$id}/publish", [], $this->beta->id)->assertNotFound();
    post_package('/v1/catalog/token-packages/not-a-uuid/publish', [], $this->beta->id)->assertNotFound();

    $this->withHeaders(['Authorization' => 'Bearer '.package_token($this->beta->id)])
        ->getJson('/v1/catalog/token-packages')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('a vevői lista tokens.read scope-ot kér, az írás catalog.write-ot', function () {
    $this->withHeaders(['Authorization' => 'Bearer '.package_token($this->alpha->id, 'catalog.read')])
        ->getJson('/v1/token-packages')
        ->assertForbidden();

    $this->withHeaders([
        'Authorization' => 'Bearer '.package_token($this->alpha->id, 'tokens.read'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson('/v1/catalog/token-packages', package_body())->assertForbidden();
});

it('a szerződés a csomagot Money árral adja vissza, a többi modulnak', function () {
    $id = post_package('/v1/catalog/token-packages', package_body(), $this->alpha->id)->json('data.id');

    $this->context->bind($this->alpha->id, Mode::Test);
    $packages = app(TokenPackages::class);

    $package = $packages->package($id);

    expect($package->productKey)->toBe('ventsign')
        ->and($package->tokenCount)->toBe(100)
        ->and($package->expiresAfterDays)->toBe(365)
        ->and($package->taxRateKind)->toBe('standard')
        ->and($package->isSellable())->toBeFalse()
        ->and($packages->priceFor($id, 'HUF')->equals(Money::of(50_000, new Currency('HUF', 0))))->toBeTrue();

    $packages->publish($id);

    expect($packages->package($id)->isSellable())->toBeTrue();

    expect(fn () => $packages->priceFor($id, 'EUR'))->toThrow(TokenPackageRejected::class);
});

it('a létrehozás és a publikálás auditba kerül', function () {
    $id = post_package('/v1/catalog/token-packages', package_body(), $this->alpha->id)->json('data.id');
    post_package("/v1/catalog/token-packages/{$id}/publish", [], $this->alpha->id)->assertOk();
    post_package("/v1/catalog/token-packages/{$id}/deactivate", [], $this->alpha->id)->assertOk();

    $this->context->bind($this->alpha->id, Mode::Test);

    expect(DB::table('audit_logs')->where('resource_id', $id)->orderBy('created_at')->pluck('action')->all())
        ->toBe(['token_package.created', 'token_package.published', 'token_package.deactivated']);
});

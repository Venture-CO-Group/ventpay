<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Domain\ExternalRefPrefixMismatch;
use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Identity\Domain\PrefixRole;
use App\Modules\Identity\Domain\ServiceScope;
use App\Modules\Identity\Infrastructure\Sso\ServiceClientLookup;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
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
 * Termékhez kötött fogyasztó-kliens (M6.15).
 *
 * A `venthub` előtag gazdája a ventHub: ő vesz fel vevőt és ő ad el. A
 * ventStudio ugyanezeknek a vevőknek az AI-kreditjét használja fel — de csak
 * azt: más termék tokenjét nem láthatja és nem vonhatja le, tokent nem adhat,
 * rendelést nem adhat le, vevőt nem hozhat létre.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'venthub', 'name' => 'ventHub', 'timezone' => 'Europe/Budapest']);
    $this->context = app(TenantContext::class);

    $this->artisan('ventpay:register-service-client', [
        'tenant' => 'venthub', 'client_id' => 'venthub', '--name' => 'ventHub',
        '--prefix' => 'venthub', '--scope' => ['tokens.read', 'tokens.write'], '--attest' => true,
    ])->assertSuccessful();

    $this->plan = $this->context->runFor($this->tenant->id, function (): string {
        $now = ['tenant_id' => $this->tenant->id, 'created_at' => now(), 'updated_at' => now()];
        DB::table('products')->insert($now + ['id' => $product = (string) Str::uuid(), 'key' => 'ventstudio', 'name' => 'ventStudio', 'active' => true]);
        DB::table('plans')->insert($now + ['id' => $plan = (string) Str::uuid(), 'product_id' => $product, 'key' => 'site', 'name' => 'Site']);

        return $plan;
    }, Mode::Test);

    $this->wallets = $this->context->runFor($this->tenant->id, function (): array {
        $wallets = app(TokenWallets::class);
        $own = app(Customers::class)->create('Acme Kft.', null, 'venthub:org_1')->id;
        $foreign = app(Customers::class)->create('Idegen Kft.', null, 'ventdocs:org_1')->id;
        $ids = [];

        foreach (['studio' => [$own, 'ventstudio'], 'sign' => [$own, 'ventsign'], 'foreign' => [$foreign, 'ventstudio']] as $name => [$customer, $product]) {
            $ids[$name] = $wallets->open($customer, $product)->id;
            $wallets->purchase($ids[$name], 10, 'grant-'.$name);
        }

        return $ids;
    }, Mode::Test);
});

afterEach(function () {
    app(CurrentActor::class)->forget();
    app(TenantContext::class)->forget();
});

/**
 * @param  array<string, mixed>  $overrides
 */
function register_consumer(array $overrides = []): mixed
{
    // A null érték azt jelenti: az opció nincs megadva.
    return test()->artisan('ventpay:register-service-client', array_filter(array_merge([
        'tenant' => 'venthub', 'client_id' => 'ventstudio', '--name' => 'ventStudio',
        '--prefix' => 'venthub', '--scope' => ['tokens.consume', 'entitlements.read'], '--plan' => [test()->plan], '--consumes' => 'ventstudio', '--attest' => true,
    ], $overrides), fn (mixed $value): bool => $value !== null));
}

/**
 * @param  array<string, mixed>  $body
 */
function consumer_call(string $method, string $uri, array $body = [], string $client = 'ventstudio', ?string $key = null, string $scope = 'tokens.consume tokens.read tokens.write entitlements.read'): TestResponse
{
    return test()->withHeaders([
        'Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
            'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => test()->tenant->id, 'scope' => $scope,
        ])),
        'Idempotency-Key' => $key ?? (string) Str::uuid(),
    ])->json($method, $uri, $body);
}

function consumer_balance(string $wallet): int
{
    return app(TenantContext::class)->runFor(test()->tenant->id, fn () => app(TokenWallets::class)->balance(test()->wallets[$wallet]), Mode::Test);
}

function consumer_row(string $clientId = 'ventstudio'): ?object
{
    return app(TenantContext::class)->runFor(test()->tenant->id, fn () => DB::table('service_clients')->where('client_id', $clientId)->first(), Mode::Test);
}

it('a fogyasztó felvétele auditált, a gazda mellett, a termékéhez kötve', function () {
    register_consumer()->assertSuccessful();

    $row = consumer_row();
    expect($row->prefix_role)->toBe('consumer')
        ->and($row->consumes_product)->toBe('ventstudio')
        ->and(consumer_row('venthub')->prefix_role)->toBe('owner')
        ->and(consumer_row('venthub')->consumes_product)->toBeNull();

    $changes = $this->context->runFor($this->tenant->id, fn () => DB::table('audit_logs')
        ->where('action', 'service_client.registered')->where('resource_id', $row->id)->value('changes'), Mode::Test);
    expect(json_decode((string) $changes, true))->toMatchArray(['prefix_role' => 'consumer', 'consumes_product' => 'ventstudio']);
});

it('a saját terméke tokenjét levonja és az egyenlegét látja', function () {
    register_consumer()->assertSuccessful();

    consumer_call('POST', '/v1/tokens/consume', ['customer_ref' => 'venthub:org_1', 'product' => 'ventstudio', 'tokens' => 3, 'consumption_key' => 'ventstudio:gen-1'])
        ->assertOk()->assertJsonPath('balance_after', 7);
    // Ugyanaz a generálás új kéréssel sem fogy kétszer.
    consumer_call('POST', '/v1/tokens/consume', ['customer_ref' => 'venthub:org_1', 'product' => 'ventstudio', 'tokens' => 3, 'consumption_key' => 'ventstudio:gen-1'])->assertOk();
    consumer_call('GET', '/v1/tokens/balance?customer_ref=venthub:org_1&product=ventstudio')->assertOk()->assertJsonPath('balance', 7);
});

it('más termék tárcája neki nem létezik — sem levonni, sem látni', function () {
    register_consumer()->assertSuccessful();

    consumer_call('POST', '/v1/tokens/consume', ['customer_ref' => 'venthub:org_1', 'product' => 'ventsign', 'consumption_key' => 'x'])
        ->assertNotFound()->assertJsonPath('type', 'https://ventpay.app/problems/token-wallet-not-found');
    consumer_call('GET', '/v1/tokens/balance?customer_ref=venthub:org_1&product=ventsign')->assertNotFound();

    expect(consumer_balance('sign'))->toBe(10);
});

it('jogosultságot csak a saját termékéről kérdezhet, akkor is, ha a plan-listájára más termék planja került', function () {
    $foreign = $this->context->runFor($this->tenant->id, function (): string {
        $huf = new Currency('HUF', 0);
        $catalogue = app(Catalogue::class);
        $watch = $catalogue->createPlan('ventwatch', 'starter', 'Starter')->id;

        foreach ([$this->plan, $watch] as $plan) {
            $version = $catalogue->draftVersion($plan);
            $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(1_000, $huf));
            $catalogue->publish($version->id);
        }

        return $watch;
    }, Mode::Test);
    register_consumer(['--plan' => [$this->plan, $foreign]])->assertSuccessful();

    consumer_call('GET', '/v1/entitlements?customer_ref=venthub:org_1&product=ventstudio')->assertOk()->assertJsonPath('product', 'ventstudio');
    consumer_call('GET', '/v1/entitlements?customer_ref=venthub:org_1&product=ventwatch')
        ->assertNotFound()->assertJsonPath('type', 'https://ventpay.app/problems/customer-not-found');
});

it('a gazda tárolt válaszát ugyanazzal az Idempotency-Key-jel sem kapja meg más termékről', function () {
    register_consumer()->assertSuccessful();
    $body = ['customer_ref' => 'venthub:org_1', 'product' => 'ventsign', 'consumption_key' => 'env-1'];

    consumer_call('POST', '/v1/tokens/consume', $body, 'venthub', 'same-key')->assertOk();
    consumer_call('POST', '/v1/tokens/consume', $body, 'ventstudio', 'same-key')->assertNotFound();
});

it('a fogyasztási kulcsa a termékével kezdődik: más app kulcsát nem használhatja el és nem tapogathatja ki', function () {
    register_consumer()->assertSuccessful();
    consumer_call('POST', '/v1/tokens/consume', ['customer_ref' => 'venthub:org_1', 'product' => 'ventsign', 'consumption_key' => 'ventsign:env-9'], 'venthub')->assertOk();

    foreach (['ventsign:env-9', 'ventsign:env-10', 'ventstudiox:1'] as $key) {
        consumer_call('POST', '/v1/tokens/consume', ['customer_ref' => 'venthub:org_1', 'product' => 'ventstudio', 'consumption_key' => $key])
            ->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/validation-failed');
    }

    expect(consumer_balance('studio'))->toBe(10);
});

it('más app vevője 404, ahogy a gazdának', function () {
    register_consumer()->assertSuccessful();

    consumer_call('POST', '/v1/tokens/consume', ['customer_ref' => 'ventdocs:org_1', 'product' => 'ventstudio', 'consumption_key' => 'ventstudio:x'])->assertNotFound();
    expect(consumer_balance('foreign'))->toBe(10);
});

it('tokent nem adhat, rendelést nem adhat le és nem olvashat, akármit kér a tokenje', function () {
    register_consumer()->assertSuccessful();

    consumer_call('POST', '/v1/tokens/purchase', ['customer_ref' => 'venthub:org_1', 'product' => 'ventstudio', 'tokens' => 1_000, 'reference' => 'free'])->assertForbidden();
    consumer_call('POST', '/v1/token-orders', ['customer_ref' => 'venthub:org_1', 'package_id' => (string) Str::uuid()])->assertForbidden();
    consumer_call('GET', '/v1/token-orders/'.Str::uuid())->assertForbidden();
    consumer_call('GET', '/v1/token-packages')->assertForbidden();

    expect(consumer_balance('studio'))->toBe(10);
});

it('a termék nélküli vagy hibás alakú kérés a megszokott 422', function () {
    register_consumer()->assertSuccessful();

    consumer_call('POST', '/v1/tokens/consume', ['customer_ref' => 'venthub:org_1', 'consumption_key' => 'x'])->assertStatus(422);
    consumer_call('POST', '/v1/tokens/consume', ['customer_ref' => 'venthub:org_1', 'product' => ['ventstudio'], 'consumption_key' => 'x'])->assertStatus(422);
});

it('a gazda régi jogai változatlanok: minden termékből vonhat', function () {
    register_consumer()->assertSuccessful();

    foreach (['ventsign', 'ventstudio'] as $product) {
        consumer_call('POST', '/v1/tokens/consume', ['customer_ref' => 'venthub:org_1', 'product' => $product, 'consumption_key' => 'o-'.$product], 'venthub')->assertOk();
    }
});

it('a felvétel megtagadja, ami nem fogyasztás', function (array $overrides) {
    register_consumer($overrides)->assertFailed();
    expect(consumer_row())->toBeNull();
})->with([
    'tokens.write' => [['--scope' => ['tokens.consume', 'tokens.write']]],
    'tokens.read' => [['--scope' => ['tokens.consume', 'tokens.read']]],
    'customers.read' => [['--scope' => ['customers.read']]],
    'gazdátlan előtag' => [['--prefix' => 'senkie']],
    'olvasó és fogyasztó egyszerre' => [['--reader' => true]],
    'rossz termékkulcs' => [['--consumes' => 'Vent Studio']],
    'jogosultság-olvasás csomaglista nélkül' => [['--plan' => []]],
    'üres termék' => [['--consumes' => '']],
]);

it('az érték nélküli --consumes hiba, nem termék nélküli gazda', function () {
    $this->artisan('ventpay:register-service-client', [
        'tenant' => 'venthub', 'client_id' => 'ventstudio', '--name' => 'ventStudio', '--prefix' => 'uj', '--scope' => ['tokens.consume'], '--consumes' => null,
    ])->expectsOutputToContain('--consumes needs the product key')->assertFailed();

    expect(consumer_row())->toBeNull();
});

it('az olvasó szerep fogyasztani sem kaphat jogot', function () {
    register_consumer(['--consumes' => null, '--reader' => true, '--scope' => ['tokens.consume']])->assertFailed();
    expect(PrefixRole::Reader->ceiling(['tokens.consume', 'tokens.read']))->toBe(['tokens.read'])
        ->and(ServiceScope::readOnly())->not->toContain('tokens.consume');
});

it('az adatbázis is őrzi: scope-plafon, termék-kötés', function (array $row, string $constraint) {
    $this->context->runFor($this->tenant->id, function () use ($row, $constraint) {
        expect(fn () => active_service_client($row + [
            'client_id' => 'x', 'name' => 'X', 'scopes' => ['tokens.consume'], 'customer_ref_prefix' => 'venthub', 'prefix_role' => 'consumer', 'consumes_product' => 'ventstudio',
        ]))->toThrow(QueryException::class, $constraint);
    }, Mode::Test);
})->with([
    'írás' => [['scopes' => ['tokens.consume', 'tokens.write']], 'service_clients_consumer_scopes_are_closed'],
    'nem tömb' => [['scopes' => 'tokens.consume'], 'service_clients_consumer_scopes_are_closed'],
    'fogyasztó termék nélkül' => [['consumes_product' => null], 'service_clients_consumer_names_a_product'],
    'gazda termékkel' => [['prefix_role' => 'owner', 'customer_ref_prefix' => 'masik'], 'service_clients_consumer_names_a_product'],
    'olvasó fogyasztási joggal' => [['prefix_role' => 'reader', 'consumes_product' => null], 'service_clients_reader_scopes_are_read_only'],
]);

it('mélységi védelem: a kérésenkénti plafon is csak a fogyasztást engedi, és a termék utazik az identitással', function () {
    register_consumer()->assertSuccessful();
    $identity = app(ServiceClientLookup::class)->identityFor($this->tenant->id, 'ventstudio', ['tokens.consume', 'tokens.write']);

    expect($identity->scopes)->toBe(['tokens.consume'])->and($identity->tokenProduct)->toBe('ventstudio')
        ->and(PrefixRole::Consumer->ceiling(['tokens.write', 'tokens.consume', 'customers.read', 'entitlements.read']))->toBe(['tokens.consume', 'entitlements.read']);
});

it('vevőt nem hozhat létre az előtag alatt, és a gazda visszavonása nem lépteti elő', function () {
    register_consumer()->assertSuccessful();

    $this->context->runFor($this->tenant->id, fn () => app(ServiceClients::class)->revoke('venthub', 'HQ-teszt', 'cli'), Mode::Test);
    $this->context->bind($this->tenant->id, Mode::Test);
    expect(app(ServiceClients::class)->prefixIsLive('venthub'))->toBeFalse();

    app(CurrentActor::class)->bind(AuditActor::serviceClient('ventstudio'));
    expect(fn () => app(Customers::class)->create('Új Kft.', null, 'venthub:org_2'))->toThrow(ExternalRefPrefixMismatch::class);
});

<?php

declare(strict_types=1);

use App\Modules\Billing\Application\BillTenantNow;
use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Platform\Infrastructure\Outbox\RelayOutbox;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * M6 DoD: három család-app végponttól végpontig, Null driverrel, hitelesítő
 * adat és külső hívás nélkül; az MNB-jegyzés egy kézzel beírt sor.
 *
 *  - ventStudio: éves előfizetés ÉS AI-kredit, amit maga használ el;
 *  - ventSign: aláírás-csomag, 1 aláírás = 1 token;
 *  - ventCookie: előfizetés, aminek a jogosultságát csak olvassa.
 *
 * A katalógust a két seed-parancs adja, a klienseket a CLI, a rendelést és a
 * fogyasztást a `/v1`. Amit Null driver alatt senki nem tesz meg — a vevő a
 * szolgáltató kártyaoldalán, a pénz beérkezése — azt a teszt mondja ki a
 * domain-szerződésen (`transition`, `markPaid`). Ez a ventPay oldala: hogy egy
 * app élesben be van kötve, azt nem bizonyítja.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    Carbon::setTestNow(Carbon::parse('2027-01-11T09:00:00Z'));
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);
    config()->set('ventpay.billing.timing', 'advance');

    $this->tenant = Tenant::create(['slug' => 'venthub', 'name' => 'ventHub', 'timezone' => 'Europe/Budapest']);
    $this->context = app(TenantContext::class);
    $this->in = fn (Closure $do): mixed => $this->context->runFor($this->tenant->id, $do, Mode::Test);

    ($this->in)(function (): void {
        $this->loadTaxRate('HU', 'standard', 2_700);
        DB::table('fx_rates')->insert([
            'id' => (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => '400', 'quote_date' => '2027-01-11',
            'source' => 'mnb', 'fetched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    });

    $this->artisan('ventpay:seed-venthub-catalog')->assertSuccessful();
    $this->artisan('ventpay:seed-venthub-token-packages', ['product' => 'ventstudio'])->assertSuccessful();
    $this->artisan('ventpay:seed-venthub-token-packages', ['product' => 'ventsign'])->assertSuccessful();

    $plan = fn (string $product): array => ($this->in)(fn (): array => DB::table('plans as p')
        ->join('products as r', 'r.id', '=', 'p.product_id')->where('r.key', $product)->pluck('p.id')->all());
    $register = fn (string $client, array $options) => $this->artisan('ventpay:register-service-client', [
        'tenant' => 'venthub', 'client_id' => $client, '--name' => $client, '--prefix' => 'venthub', '--attest' => true,
    ] + $options)->assertSuccessful();

    $register('venthub', ['--scope' => ['tokens.read', 'tokens.write', 'customers.read', 'entitlements.read']]);
    $register('ventstudio', ['--scope' => ['tokens.consume', 'entitlements.read'], '--consumes' => 'ventstudio', '--plan' => $plan('ventstudio')]);
    $register('ventsign', ['--scope' => ['tokens.consume'], '--consumes' => 'ventsign']);
    $register('ventcookie', ['--scope' => ['entitlements.read'], '--reader' => true, '--plan' => $plan('ventcookie')]);

    $this->customer = fn (string $ref): string => ($this->in)(function () use ($ref): string {
        $customers = app(Customers::class);
        $id = $customers->create($ref.' Kft.', null, 'venthub:'.$ref)->id;
        $customers->setBillingProfile($id, 'EUR', $customers->setBillingAddress($id, 'HU', '1051', 'Budapest', 'Fő utca 1.'));

        return $id;
    });
    $this->settle = function (): void {
        for ($i = 0; $i < 20 && app(RelayOutbox::class)->handle() > 0; $i++) {
        }
    };
    // A kártya mentése után az előfizetés él, a bizonylat véglegesül, a pénz beérkezik.
    $this->subscribe = function (string $customer, string $product, string $key) {
        $document = ($this->in)(function () use ($customer, $product, $key): string {
            $version = (string) DB::table('plan_versions as v')->join('plans as p', 'p.id', '=', 'v.plan_id')->join('products as r', 'r.id', '=', 'p.product_id')
                ->where('r.key', $product)->where('p.key', $key)->value('v.id');
            $subscriptions = app(Subscriptions::class);
            $subscription = $subscriptions->create($customer, $version, 'EUR', 'year');
            $subscriptions->transition($subscription->id, SubscriptionState::Active, 'checkout.completed');
            (new BillTenantNow($this->tenant->id, Mode::Test))->handle();
            $document = (string) DB::table('billing_documents')->where('subscription_id', $subscription->id)->value('id');
            app(BillingDocuments::class)->markPaid($document, 'null-pay-'.$key);

            return $document;
        });
        ($this->settle)();

        return ($this->in)(fn () => app(BillingDocuments::class)->find($document));
    };
    // A ventHub rendel a saját katalógusából, a pénz beérkezik, a tárca töltődik.
    $this->order = function (string $ref, string $product, string $key): string {
        $package = collect(family_call('venthub', 'GET', '/v1/token-packages?product_key='.$product)->assertOk()->json('data'))->firstWhere('key', $key);
        $order = family_call('venthub', 'POST', '/v1/token-orders', ['customer_ref' => 'venthub:'.$ref, 'package_id' => $package['id']])
            ->assertCreated()->assertJsonPath('data.total.currency', 'EUR')->json('data.id');
        ($this->in)(fn () => app(BillingDocuments::class)->markPaid($order, 'null-pay-'.$key));
        ($this->settle)();

        return $order;
    };
    $this->huf = fn (string $account): int => ($this->in)(fn (): int => (int) DB::table('journal_lines')->where('account_code', $account)
        ->sum(DB::raw('case when debit_minor > 0 then huf_amount_minor else -huf_amount_minor end')));
});

afterEach(function () {
    Carbon::setTestNow();
    app(TenantContext::class)->forget();
});

/** @param array<string, mixed> $body */
function family_call(string $client, string $method, string $uri, array $body = []): TestResponse
{
    return test()->withHeaders([
        'Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
            'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => test()->tenant->id,
            'scope' => 'tokens.read tokens.write tokens.consume customers.read entitlements.read',
        ])),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->json($method, $uri, $body);
}

function family_consume(string $app, string $ref, string $key, int $tokens = 1): TestResponse
{
    return family_call($app, 'POST', '/v1/tokens/consume', ['customer_ref' => 'venthub:'.$ref, 'product' => $app, 'tokens' => $tokens, 'consumption_key' => $app.':'.$key]);
}

it('ventStudio: éves csomag havi 49 euróval, jogosultság, AI-kredit a rendeléstől a bevételig', function () {
    $customer = ($this->customer)('studio_1');
    $document = ($this->subscribe)($customer, 'ventstudio', 'business');

    // 12 × 49 € nettó + 27% ÁFA, egy évre előre.
    expect($document->total->amountMinor - $document->tax->amountMinor)->toBe(58_800)->and($document->tax->amountMinor)->toBe(15_876);
    family_call('ventstudio', 'GET', '/v1/entitlements?customer_ref=venthub:studio_1')->assertOk()->assertJsonPath('status', 'active');

    ($this->order)('studio_1', 'ventstudio', 'ai_credits_500');
    family_consume('ventstudio', 'studio_1', 'gen-1', 200)->assertOk()->assertJsonPath('balance_after', 300);
    family_consume('ventstudio', 'studio_1', 'gen-1', 200)->assertOk();
    family_consume('ventstudio', 'studio_1', 'gen-2', 301)->assertStatus(409);
    ($this->settle)();

    family_call('ventstudio', 'GET', '/v1/tokens/balance?customer_ref=venthub:studio_1&product=ventstudio')->assertOk()->assertJsonPath('balance', 300);
    // 9,00 € × 400 = 3 600 Ft kötelezettség; 200/500 része lett bevétel.
    expect(($this->huf)('2300'))->toBe(-2_160)->and(($this->huf)('4200'))->toBe(-1_440);
});

it('ventSign: 1 aláírás = 1 token, a 25-ös csomag után elfogy', function () {
    ($this->customer)('sign_1');
    ($this->order)('sign_1', 'ventsign', 'signatures_25');

    foreach (range(1, 25) as $n) {
        family_consume('ventsign', 'sign_1', 'envelope_'.$n)->assertOk()->assertJsonPath('balance_after', 25 - $n);
    }

    family_consume('ventsign', 'sign_1', 'envelope_26')->assertStatus(409);
    ($this->settle)();
    // 6,00 € × 400 = 2 400 Ft: az egész bevétel lett, maradék nélkül.
    expect(($this->huf)('2300'))->toBe(0)->and(($this->huf)('4200'))->toBe(-2_400);
});

it('ventCookie: az előfizetés jogosultságát olvassa, írni nem tud', function () {
    ($this->subscribe)(($this->customer)('cookie_1'), 'ventcookie', 'pro');

    family_call('ventcookie', 'GET', '/v1/entitlements?customer_ref=venthub:cookie_1')->assertOk()->assertJsonPath('status', 'active');
    family_consume('ventcookie', 'cookie_1', 'x')->assertForbidden();
});

it('a ventStudio nem lát át a többi apphoz: se csomagot, se tárcát', function () {
    ($this->subscribe)(($this->customer)('cookie_1'), 'ventcookie', 'pro');
    ($this->order)('cookie_1', 'ventsign', 'signatures_25');

    family_call('ventstudio', 'GET', '/v1/entitlements?customer_ref=venthub:cookie_1')->assertNotFound();
    family_call('ventstudio', 'GET', '/v1/tokens/balance?customer_ref=venthub:cookie_1&product=ventsign')->assertNotFound();
});

it('a főkönyv minden devizában nullára egyenleg, és az FX-en kívül egyetlen kapcsoló sem él', function () {
    ($this->subscribe)(($this->customer)('studio_1'), 'ventstudio', 'site');
    ($this->order)('studio_1', 'ventstudio', 'ai_credits_500');
    family_consume('ventstudio', 'studio_1', 'gen-1', 7)->assertOk();
    ($this->settle)();

    $sums = ($this->in)(fn () => DB::table('journal_lines')->groupBy('currency')
        ->selectRaw('currency, sum(debit_minor - credit_minor) as native, sum(case when debit_minor > 0 then huf_amount_minor else -huf_amount_minor end) as huf')->get());
    expect($sums)->not->toBeEmpty();
    $sums->each(fn (object $sum) => expect((int) $sum->native)->toBe(0)->and((int) $sum->huf)->toBe(0));

    foreach (['payments', 'invoicing', 'ledger_authoritative', 'connect', 'invoicing_merchant'] as $switch) {
        expect(config('ventpay.live.'.$switch))->not->toBeTrue($switch);
    }
});

<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Gateway\ClonePaymentMethodRequest;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\GatewayRequestNotSent;
use App\Modules\Payments\Domain\Gateway\MerchantChargeRequest;
use App\Modules\Payments\Infrastructure\GatewayFactory;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * The Stripe side of Connect V6b's platform-card clone (StripeMerchantCards):
 * what leaves (platform references, the merchant's `Stripe-Account`, the
 * derived idempotency key, no PII), what is the provider's word (the cloned
 * card's brand, last four and expiry — read from ITS answer) and what is no
 * answer at all (the distinction the page flow's "no partial state" rests on).
 */

const SPC_ACCOUNT = 'acct_1CloneAlpha000001';

beforeEach(function () {
    // The base TestCase answers every `/v1/customers` first in line; this file
    // says what the provider answers for the merchant's customer itself.
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.publishable_key', 'pk_'.'test_placeholder');

    $this->tenant = Tenant::create(['slug' => 'spc-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    spc_as_tenant(fn () => DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_platform', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Platform sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]));

    $this->answer = fn (Request $r) => null;
    Http::fake(fn (Request $r) => ($this->answer)($r));
});

function spc_as_tenant(callable $run): mixed
{
    $context = app(TenantContext::class);
    $context->bind(test()->tenant->id, Mode::Test);

    try {
        return $run();
    } finally {
        $context->forget();
    }
}

function spc_gateway(): ConnectGateway
{
    return app(GatewayFactory::class)->make('stripe');
}

/** @return array<string, mixed> */
function spc_fixture(string $name, array $overrides = []): array
{
    return array_replace(json_decode((string) file_get_contents(base_path("tests/Fixtures/stripe/connect/{$name}.json")), true, 512, JSON_THROW_ON_ERROR), $overrides);
}

function spc_clone(string $customer = 'cus_Platform0001', string $method = 'pm_1Platform0001', string $key = 'merchant-pm-clone:abc')
{
    return spc_as_tenant(fn () => spc_gateway()->cloneMerchantPaymentMethod(new ClonePaymentMethodRequest(SPC_ACCOUNT, $customer, $method, $key)));
}

/** @return array<string, string> the form body of a request */
function spc_body(Request $request): array
{
    parse_str($request->body(), $fields);

    return $fields;
}

it('a klón a PLATFORM kártyájából és ügyfeléből készül, a merchant fiókján, levezetett kulccsal — és a kártya adatait a szolgáltató válasza adja', function () {
    $this->answer = fn () => Http::response(spc_fixture('payment_method_cloned'));

    $cloned = spc_clone();

    expect($cloned->reference)->toBe('pm_1ClonedAlpha0001')
        ->and($cloned->brand)->toBe('visa')->and($cloned->lastFour)->toBe('4242')
        ->and($cloned->expMonth)->toBe(12)->and($cloned->expYear)->toBe(2030)
        ->and($cloned->livemode)->toBeFalse();

    $tenant = $this->tenant->id;
    Http::assertSent(function (Request $r) use ($tenant) {
        $body = spc_body($r);

        return $r->method() === 'POST' && str_ends_with($r->url(), '/v1/payment_methods')
            && $r->header('Stripe-Account') === [SPC_ACCOUNT]
            && $body === ['customer' => 'cus_Platform0001', 'payment_method' => 'pm_1Platform0001']
            && $r->header('Idempotency-Key') === ['ventpay_'.hash('sha256', "{$tenant}:merchant-card-clone:merchant-pm-clone:abc")];
    });
});

it('a szolgáltató elutasítása a szolgáltató szava (because), a hallgatása vagy az idempotencia-ütközés „nincs válasz”', function (callable $answer, GatewayFailure $expected, bool $unanswered) {
    $this->answer = $answer;

    try {
        spc_clone();
        $this->fail('The clone should have failed.');
    } catch (GatewayCallFailed $e) {
        expect($e->failure)->toBe($expected);
    }
})->with([
    'nincs ilyen kártya' => [fn () => Http::response(['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such PaymentMethod.']], 404), GatewayFailure::RequestRejected, false],
    'szolgáltatói hiba' => [fn () => Http::response('<html>bad gateway</html>', 502), GatewayFailure::TemporarilyUnavailable, true],
    'idempotencia-ütközés' => [fn () => Http::response(['error' => ['type' => 'idempotency_error', 'message' => 'Keys for idempotent requests can only be used with the same parameters.']], 400), GatewayFailure::TemporarilyUnavailable, true],
]);

it('olvashatatlan vagy hiányos klón-válasz nem válasz — nem kerül mentésre találgatott kártya', function (array $overrides) {
    $this->answer = fn () => Http::response(spc_fixture('payment_method_cloned', $overrides));

    expect(fn () => spc_clone())->toThrow(fn (GatewayCallFailed $e) => expect($e->failure)->toBe(GatewayFailure::TemporarilyUnavailable));
})->with([
    'nem kártya' => [['type' => 'sepa_debit']],
    'utolsó négy nélkül' => [['card' => ['brand' => 'visa', 'exp_month' => 12, 'exp_year' => 2030]]],
    'lejárat nélkül' => [['card' => ['brand' => 'visa', 'last4' => '4242']]],
    'hibás azonosító' => [['id' => 'cus_notAMethod']],
    'másik világ' => [['livemode' => 'yes']],
]);

it('hibás hivatkozás ki sem megy — GatewayRequestNotSent, kérés nélkül', function (string $call) {
    $run = match ($call) {
        'clone-bad-customer' => fn () => spc_clone(customer: 'pm_notACustomer'),
        'clone-bad-method' => fn () => spc_clone(method: '../payment_methods'),
        'attach-bad-method' => fn () => spc_as_tenant(fn () => spc_gateway()->attachMerchantPaymentMethod(SPC_ACCOUNT, 'cus_x', 'cus_Guest0001', 'k')),
        'attach-bad-customer' => fn () => spc_as_tenant(fn () => spc_gateway()->attachMerchantPaymentMethod(SPC_ACCOUNT, 'pm_1Cloned0001', 'pm_x', 'k')),
        'customer-bad-account' => fn () => spc_as_tenant(fn () => spc_gateway()->createMerchantCustomer('cus_notAnAccount', (string) Str::uuid(), 'k')),
    };

    expect($run)->toThrow(GatewayRequestNotSent::class);
    Http::assertNothingSent();
})->with(['clone-bad-customer', 'clone-bad-method', 'attach-bad-method', 'attach-bad-customer', 'customer-bad-account']);

it('a csatolás a klónt a merchant fiókján lévő ügyfélhez köti, a kártya saját kulcsával', function () {
    $this->answer = fn () => Http::response(spc_fixture('payment_method_attached'));

    spc_as_tenant(fn () => spc_gateway()->attachMerchantPaymentMethod(SPC_ACCOUNT, 'pm_1ClonedAlpha0001', 'cus_GuestAlpha0001', 'merchant-payment-method:x:attach'));

    $tenant = $this->tenant->id;
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/payment_methods/pm_1ClonedAlpha0001/attach')
        && $r->header('Stripe-Account') === [SPC_ACCOUNT]
        && spc_body($r) === ['customer' => 'cus_GuestAlpha0001']
        && $r->header('Idempotency-Key') === ['ventpay_'.hash('sha256', "{$tenant}:merchant-card-attach:merchant-payment-method:x:attach")]);
});

it('a csatolás elutasítása a szolgáltató szava; a hallgatása „nincs válasz”', function () {
    $this->answer = fn () => Http::response(['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing']], 404);
    expect(fn () => spc_as_tenant(fn () => spc_gateway()->attachMerchantPaymentMethod(SPC_ACCOUNT, 'pm_1ClonedAlpha0001', 'cus_GuestAlpha0001', 'k')))
        ->toThrow(fn (GatewayCallFailed $e) => expect($e->failure)->toBe(GatewayFailure::RequestRejected));

    $this->answer = fn () => Http::response('', 503);
    expect(fn () => spc_as_tenant(fn () => spc_gateway()->attachMerchantPaymentMethod(SPC_ACCOUNT, 'pm_1ClonedAlpha0001', 'cus_GuestAlpha0001', 'k2')))
        ->toThrow(fn (GatewayCallFailed $e) => expect($e->failure)->toBe(GatewayFailure::TemporarilyUnavailable));
});

it('a merchant-oldali ügyfél csak a ventPay azonosítóját viszi címkeként — se név, se e-mail', function () {
    $this->answer = fn () => Http::response(spc_fixture('customer_created'));
    $guest = (string) Str::uuid();

    $reference = spc_as_tenant(fn () => spc_gateway()->createMerchantCustomer(SPC_ACCOUNT, $guest, "merchant-customer:{$guest}"));

    expect($reference)->toBe('cus_GuestAlpha0001');
    Http::assertSent(function (Request $r) use ($guest) {
        $body = spc_body($r);

        return str_ends_with($r->url(), '/v1/customers') && $r->header('Stripe-Account') === [SPC_ACCOUNT]
            && $body === ['metadata' => ['ventpay_customer' => $guest]];
    });
});

it('az olvashatatlan ügyfél-válasz nem válasz', function () {
    $this->answer = fn () => Http::response(['id' => 'pm_notACustomer', 'object' => 'customer']);

    expect(fn () => spc_as_tenant(fn () => spc_gateway()->createMerchantCustomer(SPC_ACCOUNT, (string) Str::uuid(), 'k')))
        ->toThrow(fn (GatewayCallFailed $e) => expect($e->failure)->toBe(GatewayFailure::TemporarilyUnavailable));
});

it('a vendég jelenlétében történő terhelés nem off_session: kártyára és ügyfélre, mentéssel a későbbi terhelésekre, és a szándék kártyáját is visszaadja', function () {
    $this->answer = fn () => Http::response(spc_fixture('payment_intent_succeeded', ['payment_method' => 'pm_1ClonedAlpha0001']));
    $huf = fn (int $minor) => Money::of($minor, app(Currencies::class)->get('HUF'));

    $read = spc_as_tenant(fn () => spc_gateway()->chargeMerchantOffSession(new MerchantChargeRequest(
        SPC_ACCOUNT, (string) Str::uuid(), $huf(30000), $huf(0), 'cus_GuestAlpha0001', 'pm_1ClonedAlpha0001', 'merchant-payment:x:charge', guestPresent: true,
    )));

    expect($read->paymentMethodReference)->toBe('pm_1ClonedAlpha0001');
    Http::assertSent(function (Request $r) {
        $body = spc_body($r);

        return str_ends_with($r->url(), '/v1/payment_intents')
            && ! array_key_exists('off_session', $body)
            && ($body['confirm'] ?? null) === 'true'
            && ($body['setup_future_usage'] ?? null) === 'off_session'
            && ($body['payment_method_options']['card']['request_three_d_secure'] ?? null) === 'any'
            && ($body['customer'] ?? null) === 'cus_GuestAlpha0001'
            && ($body['payment_method'] ?? null) === 'pm_1ClonedAlpha0001'
            && ($body['payment_method_types'] ?? null) === ['card'];
    });
});

it('a meglévő off-session terhelés kérése változatlan: off_session=true, mentési szándék nélkül', function () {
    $this->answer = fn () => Http::response(spc_fixture('payment_intent_succeeded'));
    $huf = fn (int $minor) => Money::of($minor, app(Currencies::class)->get('HUF'));

    spc_as_tenant(fn () => spc_gateway()->chargeMerchantOffSession(new MerchantChargeRequest(
        SPC_ACCOUNT, (string) Str::uuid(), $huf(30000), $huf(0), 'cus_GuestAlpha0001', 'pm_1GuestCardAlpha0001', 'merchant-payment:x:charge',
    )));

    Http::assertSent(function (Request $r) {
        $body = spc_body($r);

        return ($body['off_session'] ?? null) === 'true' && ! array_key_exists('setup_future_usage', $body) && ! array_key_exists('payment_method_types', $body) && ! array_key_exists('payment_method_options', $body);
    });
});

it('a visszakérdezett szándék kártyája kibontott objektumból és sima azonosítóból is kiolvasható; hiányzó nem találgatott', function () {
    $this->answer = fn () => Http::response(spc_fixture('payment_intent_succeeded', ['payment_method' => ['id' => 'pm_1ClonedAlpha0001', 'object' => 'payment_method']]));
    expect(spc_as_tenant(fn () => spc_gateway()->retrieveMerchantIntent(SPC_ACCOUNT, 'pi_3OffSessionAlpha0001'))->paymentMethodReference)->toBe('pm_1ClonedAlpha0001');

    $this->answer = fn () => Http::response(spc_fixture('payment_intent_succeeded', ['payment_method' => null]));
    expect(spc_as_tenant(fn () => spc_gateway()->retrieveMerchantIntent(SPC_ACCOUNT, 'pi_3OffSessionAlpha0001'))->paymentMethodReference)->toBeNull();

    $this->answer = fn () => Http::response(spc_fixture('payment_intent_succeeded', ['payment_method' => 'not-a-method']));
    expect(spc_as_tenant(fn () => spc_gateway()->retrieveMerchantIntent(SPC_ACCOUNT, 'pi_3OffSessionAlpha0001'))->paymentMethodReference)->toBeNull();
});

it('a visszakérdezett szándék a ventPay címkéjét (a metadata-ban a saját fizetés azonosítója) olvasja, és csak uuid-alakút', function () {
    $id = (string) Str::uuid();
    $this->answer = fn () => Http::response(spc_fixture('payment_intent_succeeded', ['metadata' => ['ventpay_merchant_payment' => $id]]));
    $read = spc_as_tenant(fn () => spc_gateway()->retrieveMerchantIntent(SPC_ACCOUNT, 'pi_3OffSessionAlpha0001'));

    $this->answer = fn () => Http::response(spc_fixture('payment_intent_succeeded', ['metadata' => ['ventpay_merchant_payment' => 'nem-uuid']]));
    $other = spc_as_tenant(fn () => spc_gateway()->retrieveMerchantIntent(SPC_ACCOUNT, 'pi_3OffSessionAlpha0001'));

    expect($read->paymentLabel)->toBe($id)->and($other->paymentLabel)->toBeNull();
});

it('a vendég-jelenlétes terhelés a kihívás után a ventPay oldalára tér vissza (return_url), és a szándék saját kihívás-oldala https-ként kiolvasható', function () {
    $this->answer = fn () => Http::response(spc_fixture('payment_intent_succeeded', [
        'status' => 'requires_action',
        'next_action' => ['type' => 'redirect_to_url', 'redirect_to_url' => ['url' => 'https://hooks.stripe.com/3d_secure_2/hosted?x=1', 'return_url' => 'https://pay.ventureco.app/m/pay/done']],
    ]));
    $huf = fn (int $minor) => Money::of($minor, app(Currencies::class)->get('HUF'));

    $read = spc_as_tenant(fn () => spc_gateway()->chargeMerchantOffSession(new MerchantChargeRequest(
        SPC_ACCOUNT, (string) Str::uuid(), $huf(30000), $huf(0), 'cus_GuestAlpha0001', 'pm_1ClonedAlpha0001', 'merchant-payment:x:charge',
        guestPresent: true, returnUrl: 'https://pay.ventureco.app/m/pay/done',
    )));

    expect($read->nextActionUrl)->toBe('https://hooks.stripe.com/3d_secure_2/hosted?x=1');
    Http::assertSent(fn (Request $r) => (spc_body($r)['return_url'] ?? null) === 'https://pay.ventureco.app/m/pay/done');
});

it('a kihívás címe csak https lehet; más nem címe a kihívásnak, és return_url csak a vendég-jelenlétes kérésben megy', function () {
    $this->answer = fn () => Http::response(spc_fixture('payment_intent_succeeded', [
        'next_action' => ['type' => 'redirect_to_url', 'redirect_to_url' => ['url' => 'javascript:alert(1)']],
    ]));
    expect(spc_as_tenant(fn () => spc_gateway()->retrieveMerchantIntent(SPC_ACCOUNT, 'pi_3OffSessionAlpha0001'))->nextActionUrl)->toBeNull();

    $this->answer = fn () => Http::response(spc_fixture('payment_intent_succeeded'));
    $huf = fn (int $minor) => Money::of($minor, app(Currencies::class)->get('HUF'));
    spc_as_tenant(fn () => spc_gateway()->chargeMerchantOffSession(new MerchantChargeRequest(
        SPC_ACCOUNT, (string) Str::uuid(), $huf(30000), $huf(0), 'cus_GuestAlpha0001', 'pm_1GuestCardAlpha0001', 'merchant-payment:x:charge', returnUrl: 'https://pay.ventureco.app/m/pay/done',
    )));

    Http::assertSent(fn (Request $r) => ! array_key_exists('return_url', spc_body($r)));
});

it('S1: a kihívás címének hostja a Stripe-adapter engedélylistáján kell legyen — minden más nem kihívás (nincs következő lépés)', function (string $url, bool $allowed) {
    $this->answer = fn () => Http::response(spc_fixture('payment_intent_succeeded', [
        'next_action' => ['type' => 'redirect_to_url', 'redirect_to_url' => ['url' => $url]],
    ]));

    $read = spc_as_tenant(fn () => spc_gateway()->retrieveMerchantIntent(SPC_ACCOUNT, 'pi_3OffSessionAlpha0001'));

    expect($read->nextActionUrl)->toBe($allowed ? $url : null);
})->with([
    'the documented host' => ['https://hooks.stripe.com/3d_secure_2/hosted?x=1', true],
    'another host' => ['https://evil.example.com/3d_secure_2/hosted', false],
    'a lookalike suffix' => ['https://hooks.stripe.com.evil.example.com/x', false],
    'userinfo trick' => ['https://hooks.stripe.com@evil.example.com/x', false],
    'a sibling subdomain' => ['https://evil.stripe.com/x', false],
    'plain http' => ['http://hooks.stripe.com/x', false],
]);

it('S1: az engedélylista a konfigurációból jön (ventpay.connect.challenge_hosts), és van alapértéke', function () {
    expect(config('ventpay.connect.challenge_hosts'))->toContain('hooks.stripe.com');

    config()->set('ventpay.connect.challenge_hosts', ['acs.example.test']);
    $this->answer = fn () => Http::response(spc_fixture('payment_intent_succeeded', [
        'next_action' => ['type' => 'redirect_to_url', 'redirect_to_url' => ['url' => 'https://acs.example.test/challenge']],
    ]));

    expect(spc_as_tenant(fn () => spc_gateway()->retrieveMerchantIntent(SPC_ACCOUNT, 'pi_3OffSessionAlpha0001'))->nextActionUrl)->toBe('https://acs.example.test/challenge');
});

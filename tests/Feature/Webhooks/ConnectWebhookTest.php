<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Merchant\BusinessCategory;
use App\Modules\Payments\Domain\Merchant\LegalForm;
use App\Modules\Payments\Domain\Merchant\MerchantDraft;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Application\ProcessGatewayEvent;
use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use App\Modules\Webhooks\Domain\UnresolvedGatewayObject;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * Connect V3b (ADR 0012 11.): the inbound Connect webhook. Its own endpoint and
 * signing secret; the event is a trigger, the merchant's state is always the
 * read-back account (4. tiltás); the account found only through the reference
 * ventPay itself stored, never through metadata.
 *
 * The event and account fixtures are DOCUMENTATION-derived until HUMAN-QUEUE
 * #150 (tests/Fixtures/stripe/connect/README.md).
 */

const CONNECT_SIGNING = 'ventpay-test-connect-signing-value';
const PLATFORM_SIGNING = 'ventpay-test-webhook-signing-value';

function connect_account(string $name, string $id): array
{
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode((string) file_get_contents(base_path("tests/Fixtures/stripe/connect/{$name}.json")), true, 512, JSON_THROW_ON_ERROR);

    return ['id' => $id] + $decoded;
}

function connect_event(string $type, string $account, array $object = [], array $overrides = []): string
{
    return (string) json_encode($overrides + [
        'id' => 'evt_'.Str::random(16),
        'object' => 'event',
        'type' => $type,
        'account' => $account,
        'created' => Carbon::now()->getTimestamp(),
        'livemode' => false,
        'data' => ['object' => $object + ['id' => $account, 'object' => 'account']],
    ]);
}

function connect_signature(string $payload, string $secret = CONNECT_SIGNING): string
{
    $t = Carbon::now()->getTimestamp();

    return 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, $secret);
}

function post_connect(string $payload, ?string $signature = null)
{
    return test()->call('POST', '/webhooks/stripe-connect', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $signature ?? connect_signature($payload),
    ], $payload);
}

function stored_connect_event(): object
{
    $row = DB::table('gateway_events')->where('provider', 'stripe-connect')->orderByDesc('received_at')->first();
    expect($row)->not->toBeNull();

    return $row;
}

function connect_process(): void
{
    app(GatewayEventProcessor::class)->process((string) stored_connect_event()->id);
}

function connect_event_state(): string
{
    return (string) DB::table('gateway_event_processing')->where('gateway_event_id', stored_connect_event()->id)->value('state');
}

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    Carbon::setTestNow(Carbon::parse('2026-12-12T12:00:00Z'));

    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.publishable_key', 'pk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.webhook_secret', PLATFORM_SIGNING);
    config()->set('ventpay.payments.stripe.connect_webhook_secret', CONNECT_SIGNING);

    $this->tenant = Tenant::create(['slug' => 'connect-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context = app(TenantContext::class);
    $this->context->bind($this->tenant->id, Mode::Test);

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_platform', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Platform sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    // A merchant whose account ventPay created — the only way an account
    // becomes known to the webhook (ADR 0012 11., B1).
    $this->account = 'acct_1ConnectAlpha0001';
    Http::fake(['api.stripe.com/v1/accounts' => Http::response(connect_account('account_created', $this->account))]);

    $this->merchant = app(Merchants::class)->create(new MerchantDraft(
        externalRef: 'vemoa:salon-1', legalForm: LegalForm::Company, legalName: 'Próba Szalon Kft.',
        displayName: 'Próba Szalon', email: 'salon@example.com', phone: null, url: null,
        businessCategory: BusinessCategory::HairSalon, country: 'HU', currency: 'HUF',
        taxNumber: null, euVatNumber: null, registeredAddress: null, representative: null,
    ));

    $this->context->forget();
});

afterEach(fn () => Carbon::setTestNow());

function read_back(string $fixture, string $account, int $status = 200): void
{
    Http::fake(["api.stripe.com/v1/accounts/{$account}" => Http::response(
        $status === 200 ? connect_account($fixture, $account) : json_decode((string) file_get_contents(base_path("tests/Fixtures/stripe/connect/{$fixture}.json")), true),
        $status,
    )]);
}

/**
 * Tenant tables are read in the tenant's context: RLS binds the test
 * connection as it binds production.
 */
function as_connect_tenant(callable $read): mixed
{
    $context = app(TenantContext::class);
    $context->bind(test()->tenant->id, Mode::Test);

    try {
        return $read();
    } finally {
        $context->forget();
    }
}

function merchant_row(string $id): object
{
    return as_connect_tenant(fn () => DB::table('merchants')->where('id', $id)->first());
}

function merchant_updated_events(): array
{
    return as_connect_tenant(fn () => DB::table('outbox_events')->where('name', 'merchant.updated')->orderBy('sequence')->get()->all());
}

function synced_audits(string $merchantId): int
{
    return as_connect_tenant(fn () => DB::table('audit_logs')->where('action', 'merchant.account_synced')->where('resource_id', $merchantId)->count());
}

it('a fiók létrehozása a fiókhivatkozást a bérlőhöz köti — a webhook csak így talál rá (ADR 11., B1)', function () {
    $owner = DB::table('gateway_object_owners')->where('object_reference', $this->account)->first();

    expect($owner)->not->toBeNull()
        ->and($owner->provider)->toBe('stripe')
        ->and($owner->object_kind)->toBe('connected_account')
        ->and($owner->tenant_id)->toBe($this->tenant->id);
});

it('a saját titkával aláírt Connect-eseményt tárolja, a fiókra hivatkozva, és feldolgozásra küldi', function () {
    post_connect(connect_event('account.updated', $this->account))->assertOk();

    $row = stored_connect_event();
    expect($row->object_reference)->toBe($this->account)
        ->and($row->type)->toBe('account.updated');

    Queue::assertPushed(ProcessGatewayEvent::class);
});

it('a platform végpontjának titkával aláírt esemény a Connect-végponton elutasítva — két végpont, két titok', function () {
    $payload = connect_event('account.updated', $this->account);

    post_connect($payload, connect_signature($payload, PLATFORM_SIGNING))->assertStatus(400);

    expect(DB::table('gateway_events')->count())->toBe(0);
});

it('Connect-titok nélkül semmi nem hitelesíthető', function () {
    config()->set('ventpay.payments.stripe.connect_webhook_secret', '');

    post_connect(connect_event('account.updated', $this->account))->assertStatus(400);

    expect(DB::table('gateway_events')->count())->toBe(0);
});

it('a Connect-eseménynek kötelező a felső szintű account mezője, pontos alakban', function (mixed $account) {
    $payload = (string) json_encode([
        'id' => 'evt_noaccount', 'type' => 'account.updated', 'created' => Carbon::now()->getTimestamp(), 'livemode' => false,
        'data' => ['object' => ['id' => 'acct_1Whatever', 'object' => 'account']],
    ] + ($account === null ? [] : ['account' => $account]));

    post_connect($payload)->assertStatus(400);

    expect(DB::table('gateway_events')->count())->toBe(0);
})->with([null, 'cus_123', "acct_1Abc\n", 42]);

it('a pillanatkép személyes adatai nem kerülnek a gateway_events táblába (ADR 14. (g))', function () {
    $payload = connect_event('account.updated', $this->account, [
        'individual' => ['first_name' => 'Anna', 'last_name' => 'Kovács', 'dob' => ['day' => 1, 'month' => 2, 'year' => 1990]],
        'company' => ['name' => 'Próba Szalon Kft.', 'tax_id_provided' => true, 'phone' => '+36301234567'],
        'external_accounts' => ['data' => [['last4' => '1234', 'account_holder_name' => 'Kovács Anna']]],
        'business_profile' => ['support_phone' => '+36309999999', 'name' => 'Próba Szalon'],
        'tos_acceptance' => ['date' => 1765584000, 'user_agent' => 'Mozilla/5.0'],
        'requirements' => ['currently_due' => ['company.tax_id'], 'errors' => [['requirement' => 'company.tax_id', 'reason' => 'Kovács Anna adószáma hibás']]],
    ]);

    post_connect($payload)->assertOk();

    $stored = (string) stored_connect_event()->payload;

    expect($stored)->not->toContain('Kovács')
        ->and($stored)->not->toContain('Próba Szalon')
        ->and($stored)->not->toContain('+3630')
        ->and($stored)->not->toContain('1234')
        ->and($stored)->not->toContain('Mozilla')
        ->and($stored)->toContain('company.tax_id');
});

it('a feldolgozás a visszakérdezett fiókot írja, nem a payloadot, és merchant.updated-et bocsát ki', function () {
    // The payload claims the account is chargeable; the provider is asked.
    post_connect(connect_event('account.updated', $this->account, ['charges_enabled' => true, 'payouts_enabled' => true]))->assertOk();
    read_back('account_pending_verification', $this->account);

    connect_process();

    $row = merchant_row($this->merchant->id);
    expect($row->status)->toBe('pending_verification')
        ->and((bool) $row->charges_enabled)->toBeFalse()
        ->and(connect_event_state())->toBe('processed');

    $events = merchant_updated_events();
    expect($events)->toHaveCount(1);

    $payload = json_decode((string) $events[0]->payload, true);
    expect($payload['merchant_id'])->toBe($this->merchant->id)
        ->and($payload['status'])->toBe('pending_verification')
        ->and($payload['charges_enabled'])->toBeFalse()
        ->and($payload['merchant_ref'])->toBe('vemoa:salon-1');

    expect(synced_audits($this->merchant->id))->toBe(1);
});

it('változatlan visszakérdezett állapot: nincs új esemény, nincs audit', function () {
    read_back('account_enabled', $this->account);

    post_connect(connect_event('account.updated', $this->account))->assertOk();
    connect_process();
    Carbon::setTestNow(Carbon::now()->addMinute());
    post_connect(connect_event('capability.updated', $this->account, ['id' => 'card_payments', 'object' => 'capability']))->assertOk();
    connect_process();

    expect(merchant_updated_events())->toHaveCount(1)
        ->and(merchant_row($this->merchant->id)->status)->toBe('active')
        ->and(synced_audits($this->merchant->id))->toBe(1);
});

it('ismeretlen fiók: tárolva, feloldás nélkül — újrapróbálható, és semmit nem ír', function () {
    post_connect(connect_event('account.updated', 'acct_1SomebodyElse000', ['metadata' => ['ventpay_merchant' => 'vemoa:salon-1']]))->assertOk();

    expect(fn () => connect_process())->toThrow(UnresolvedGatewayObject::class);
    expect(merchant_updated_events())->toBe([]);
    Http::assertSentCount(1); // only the account creation in beforeEach
});

it('a V4 fizetési eseményei tárolódnak, de figyelmen kívül maradnak', function () {
    post_connect(connect_event('payment_intent.succeeded', $this->account, ['id' => 'pi_1Merchant000', 'object' => 'payment_intent']))->assertOk();

    connect_process();

    expect(connect_event_state())->toBe('ignored');
    Http::assertSentCount(1); // only the account creation in beforeEach
});

it('éles esemény CONNECT_LIVE nélkül: tárolva, nem feldolgozva', function () {
    config()->set('ventpay.payments.stripe.live_connect_webhook_secret', 'ventpay-live-connect-signing');
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.live.connect', false);

    $payload = connect_event('account.updated', $this->account, [], ['livemode' => true]);
    post_connect($payload, connect_signature($payload, 'ventpay-live-connect-signing'))->assertOk();

    expect((bool) stored_connect_event()->livemode)->toBeTrue();
    Queue::assertNotPushed(ProcessGatewayEvent::class);

    connect_process();
    expect(connect_event_state())->toBe('pending');
});

it('leválasztás: a visszakérdezés hozzáférés-hibája a merchantot véglegesen disconnected-re állítja', function () {
    post_connect(connect_event('account.application.deauthorized', $this->account, ['id' => 'ca_1Platform', 'object' => 'application']))->assertOk();
    read_back('account_unreachable', $this->account, 403);

    connect_process();

    $row = merchant_row($this->merchant->id);
    expect($row->status)->toBe('disconnected')
        ->and((bool) $row->charges_enabled)->toBeFalse()
        ->and(connect_event_state())->toBe('processed');
    expect(json_decode((string) merchant_updated_events()[0]->payload, true)['status'])->toBe('disconnected');

    // Final: a later account event does not bring it back.
    Carbon::setTestNow(Carbon::now()->addMinute());
    read_back('account_enabled', $this->account);
    post_connect(connect_event('account.updated', $this->account))->assertOk();
    connect_process();

    expect(merchant_row($this->merchant->id)->status)->toBe('disconnected')
        ->and(merchant_updated_events())->toHaveCount(1);
});

it('leválasztási esemény, de a fiók még elérhető: a visszakérdezett állapot dönt, nem az esemény', function () {
    post_connect(connect_event('account.application.deauthorized', $this->account, ['id' => 'ca_1Platform', 'object' => 'application']))->assertOk();
    read_back('account_enabled', $this->account);

    connect_process();

    expect(merchant_row($this->merchant->id)->status)->toBe('active');
});

it('leválasztás átmeneti hibával: újrapróbálás, az állapot változatlan', function () {
    post_connect(connect_event('account.application.deauthorized', $this->account, ['id' => 'ca_1Platform', 'object' => 'application']))->assertOk();
    Http::fake(["api.stripe.com/v1/accounts/{$this->account}" => Http::response(['error' => ['type' => 'api_error']], 500)]);

    expect(fn () => connect_process())->toThrow(GatewayCallFailed::class);
    expect(merchant_row($this->merchant->id)->status)->not->toBe('disconnected');
});

it('a platform kulcsának hitelesítési hibája leválasztási eseménynél sem disconnected', function () {
    post_connect(connect_event('account.application.deauthorized', $this->account, ['id' => 'ca_1Platform', 'object' => 'application']))->assertOk();
    Http::fake(["api.stripe.com/v1/accounts/{$this->account}" => Http::response(['error' => ['type' => 'authentication_error']], 401)]);

    connect_process();

    expect(merchant_row($this->merchant->id)->status)->not->toBe('disconnected')
        ->and(connect_event_state())->toBe('failed');
});

it('nem leválasztási esemény elérhetetlen fiókkal: hibás feldolgozás, a merchant változatlan', function () {
    post_connect(connect_event('account.updated', $this->account))->assertOk();
    read_back('account_unreachable', $this->account, 403);

    connect_process();

    expect(connect_event_state())->toBe('failed')
        ->and(merchant_row($this->merchant->id)->status)->not->toBe('disconnected');
});

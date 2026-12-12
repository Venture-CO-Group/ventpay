<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\GatewayObjectOwners;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountSyncBusy;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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

    // The read-back is re-stubbable: Http::fake keeps the FIRST matching stub,
    // so a test that changes what the provider answers goes through this.
    $this->readBack = null;
    Http::fake(function ($request) {
        $answer = test()->readBack;

        return $answer !== null && str_contains($request->url(), '/v1/accounts/acct_')
            ? Http::response($answer[0], $answer[1])
            : null;
    });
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
    test()->readBack = [
        $status === 200 ? connect_account($fixture, $account) : json_decode((string) file_get_contents(base_path("tests/Fixtures/stripe/connect/{$fixture}.json")), true),
        $status,
    ];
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

/*
 * Review round (2026-12-12): security B1 and the should-fix list.
 */

function deauthorized_event(array $overrides = []): string
{
    return connect_event('account.application.deauthorized', test()->account, ['id' => 'ca_1Platform', 'object' => 'application'], $overrides);
}

function stripe_calls_to(string $account): int
{
    return count(Http::recorded(fn ($request) => str_contains($request->url(), "/v1/accounts/{$account}")));
}

it('B1: leválasztás + nem JSON 403 (WAF/proxy): nem a szolgáltató szava, nincs disconnected', function () {
    post_connect(deauthorized_event())->assertOk();
    Http::fake(["api.stripe.com/v1/accounts/{$this->account}" => Http::response('<html>Forbidden</html>', 403, ['Content-Type' => 'text/html'])]);

    connect_process();

    expect(merchant_row($this->merchant->id)->status)->not->toBe('disconnected')
        ->and(connect_event_state())->toBe('failed')
        ->and(merchant_updated_events())->toBe([]);
});

it('B1: leválasztás + más invalid_request_error (pl. parameter_unknown): nincs disconnected', function (string $code) {
    post_connect(deauthorized_event())->assertOk();
    Http::fake(["api.stripe.com/v1/accounts/{$this->account}" => Http::response(['error' => ['type' => 'invalid_request_error', 'code' => $code, 'message' => 'x']], 400)]);

    connect_process();

    expect(merchant_row($this->merchant->id)->status)->not->toBe('disconnected')
        ->and(merchant_updated_events())->toBe([]);
})->with(['parameter_unknown', 'resource_missing', 'api_version_invalid']);

it('B1: leválasztás + permission_error: a szolgáltató szava, disconnected', function () {
    post_connect(deauthorized_event())->assertOk();
    Http::fake(["api.stripe.com/v1/accounts/{$this->account}" => Http::response(['error' => ['type' => 'permission_error', 'message' => 'x']], 403)]);

    connect_process();

    expect(merchant_row($this->merchant->id)->status)->toBe('disconnected');
});

it('egy fiók szinkronja soros: foglalt fióknál nincs visszakérdezés, a feladat újrapróbál', function () {
    post_connect(connect_event('account.updated', $this->account))->assertOk();
    read_back('account_enabled', $this->account);

    $lock = Cache::lock("connect-account:stripe:{$this->account}", 60);
    expect($lock->get())->toBeTrue();

    try {
        expect(fn () => connect_process())->toThrow(ConnectedAccountSyncBusy::class);
        expect(stripe_calls_to($this->account))->toBe(0)
            ->and(merchant_updated_events())->toBe([]);
    } finally {
        $lock->release();
    }

    connect_process();
    expect(merchant_row($this->merchant->id)->status)->toBe('active');
});

it('sorrend (a): régebbi account.updated egy feldolgozott újabb után — superseded, nincs hívás, nincs esemény', function () {
    read_back('account_enabled', $this->account);
    post_connect(connect_event('account.updated', $this->account))->assertOk();
    connect_process();
    $calls = stripe_calls_to($this->account);
    Carbon::setTestNow(Carbon::now()->addMinute()); // received later, created earlier

    post_connect(connect_event('account.updated', $this->account, [], ['created' => Carbon::now()->subMinutes(5)->getTimestamp()]))->assertOk();
    connect_process();

    expect(connect_event_state())->toBe('processed')
        ->and(stripe_calls_to($this->account))->toBe($calls)
        ->and(merchant_updated_events())->toHaveCount(1);
});

it('sorrend (b): régebbi leválasztás egy újabb feldolgozott után is visszakérdez és disconnected-et ír', function () {
    read_back('account_enabled', $this->account);
    post_connect(connect_event('account.updated', $this->account))->assertOk();
    connect_process();

    read_back('account_unreachable', $this->account, 403);
    Carbon::setTestNow(Carbon::now()->addMinute()); // received later, created earlier
    post_connect(deauthorized_event(['created' => Carbon::now()->subMinutes(5)->getTimestamp()]))->assertOk();
    connect_process();

    expect(merchant_row($this->merchant->id)->status)->toBe('disconnected')
        ->and(connect_event_state())->toBe('processed');
});

it('ismeretlen fiók az újrapróbálási ablakon túl: figyelmen kívül, nem holtlevél', function () {
    Log::spy();
    post_connect(connect_event('account.updated', 'acct_1SomebodyElse000', [], ['created' => Carbon::now()->subMinutes(20)->getTimestamp()]))->assertOk();

    connect_process();

    expect(connect_event_state())->toBe('ignored');
    Log::shouldNotHaveReceived('error');
});

it('ismeretlen fiók az utolsó próbálkozás után: figyelmen kívül, nem holtlevél és nem riasztás', function () {
    Log::spy();
    post_connect(connect_event('account.updated', 'acct_1SomebodyElse000'))->assertOk();
    $id = (string) stored_connect_event()->id;

    (new ProcessGatewayEvent($id))->failed(UnresolvedGatewayObject::reference('stripe-connect', 'acct_1SomebodyElse000'));

    expect(connect_event_state())->toBe('ignored');
    Log::shouldNotHaveReceived('error');
});

it('a settings (kijelzett név, terhelési megnevezés) és a számlatulajdonos neve sem kerül tárolásra', function () {
    post_connect(connect_event('account.updated', $this->account, [
        'settings' => ['payments' => ['statement_descriptor' => 'KOVACS ANNA EV'], 'dashboard' => ['display_name' => 'Kovacs Anna']],
        'payment_method' => ['account_holder_name' => 'Szabo Bela'],
    ]))->assertOk();

    $stored = (string) stored_connect_event()->payload;

    expect($stored)->not->toContain('KOVACS')
        ->and($stored)->not->toContain('Kovacs')
        ->and($stored)->not->toContain('Szabo');
});

it('a Connect titkával aláírt esemény a platform végpontján elutasítva — a másik irány is', function () {
    $payload = connect_event('account.updated', $this->account);

    $this->call('POST', '/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => connect_signature($payload, CONNECT_SIGNING),
    ], $payload)->assertStatus(400);

    expect(DB::table('gateway_events')->count())->toBe(0);
});

it('a platform végpontján érkező, másik fiókot nevező esemény figyelmen kívül marad', function () {
    $payload = connect_event('payment_intent.succeeded', $this->account, ['id' => 'pi_1Elsewhere000', 'object' => 'payment_intent']);

    $this->call('POST', '/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => connect_signature($payload, PLATFORM_SIGNING),
    ], $payload)->assertOk();

    // Stored and ignored at the door: never queued for processing.
    Queue::assertNotPushed(ProcessGatewayEvent::class);

    $id = (string) DB::table('gateway_events')->where('provider', 'stripe')->value('id');
    app(GatewayEventProcessor::class)->process($id);

    expect(DB::table('gateway_event_processing')->where('gateway_event_id', $id)->value('state'))->toBe('ignored');
});

it('Connect nélküli szolgáltató Connect-végpontja nem létezik', function () {
    $this->call('POST', '/webhooks/elavon-connect', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertNotFound();
});

it('változatlan állapot határidővel: a timestamptz oda-vissza út sem jelent változást', function () {
    read_back('account_pending_verification', $this->account);

    post_connect(connect_event('account.updated', $this->account))->assertOk();
    connect_process();
    Carbon::setTestNow(Carbon::now()->addMinute());
    post_connect(connect_event('account.updated', $this->account))->assertOk();
    connect_process();

    expect(merchant_updated_events())->toHaveCount(1)
        ->and(synced_audits($this->merchant->id))->toBe(1);
});

it('a verify-deployment megszólal, ha a Connect és a platform webhook-titka azonos', function (string $world) {
    config()->set('ventpay.webhooks.signing_secret', 'ventpay-test-platform-signing-secret-0001');
    config()->set('ventpay.metering.reference_key_id', 'v1');
    config()->set('ventpay.metering.reference_keys', ['v1' => 'ventpay-testing-usage-digest-key-000']);
    $prefix = $world === 'live' ? 'live_' : '';
    config()->set("ventpay.payments.stripe.{$prefix}webhook_secret", 'same-signing-value');
    config()->set("ventpay.payments.stripe.{$prefix}connect_webhook_secret", 'same-signing-value');

    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('Connect webhook secret equals the platform')
        ->assertFailed();
})->with(['test', 'live']);

it('más bérlő által már lefoglalt fiókhivatkozás: hiba, nem csak napló', function () {
    $other = Tenant::create(['slug' => 'connect-beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($other->id, Mode::Test);

    try {
        expect(fn () => app(GatewayObjectOwners::class)->claim($this->account, GatewayObjectKind::ConnectedAccount, 'stripe'))
            ->toThrow(RuntimeException::class);
    } finally {
        $this->context->forget();
    }
});

it('a migráció visszalépése megtagadja, amíg van connected_account tulajdonos-sor', function () {
    $migration = require base_path('database/migrations/2026_12_15_100000_gateway_object_owners_know_connected_accounts.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    expect(DB::table('gateway_object_owners')->where('object_kind', 'connected_account')->count())->toBe(1);
});

it('a várakoztatott éles Connect-eseményt a parancs nem küldi újra, amíg a CONNECT_LIVE ki van kapcsolva', function () {
    config()->set('ventpay.payments.stripe.live_connect_webhook_secret', 'ventpay-live-connect-signing');
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.live.connect', false);

    $payload = connect_event('account.updated', $this->account, [], ['livemode' => true]);
    post_connect($payload, connect_signature($payload, 'ventpay-live-connect-signing'))->assertOk();
    Carbon::setTestNow(Carbon::now()->addHours(2));

    $this->artisan('ventpay:process-held-live-events')->assertSuccessful();
    Queue::assertNotPushed(ProcessGatewayEvent::class);

    config()->set('ventpay.live.connect', true);
    $this->artisan('ventpay:process-held-live-events')->assertSuccessful();
    Queue::assertPushed(ProcessGatewayEvent::class, 1);
});

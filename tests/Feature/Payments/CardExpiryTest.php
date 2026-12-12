<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\PaymentMethodDirectory;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Infrastructure\GatewayCustomerReferences;
use App\Modules\Payments\Infrastructure\GatewayFactory;
use App\Modules\Payments\Infrastructure\Stripe\StripeGateway;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * UI v2 D1 (CLAUDE.md 2. tiltás): a kártya lejárati hó/éve a márka és az
 * utolsó négy mellett tárolható — de KIZÁRÓLAG a PSP visszakérdezett
 * objektumából, soha egy bejövő webhookból, és logba, auditba, a kimenő
 * eseményekbe nem kerül. PAN nélkül nem kártyaadat; SAQ-A változatlan.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15T08:00:00Z'));

    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.webhook_secret', 'ventpay-test-webhook-signing-value');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_probe', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Alpha sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->customer = app(Customers::class)->create('Vevő', null, 'ventmail:ws_d1')->id;
    $this->setup = json_decode((string) file_get_contents(base_path('tests/Fixtures/stripe/setup_intent_expanded.json')), true, 512, JSON_THROW_ON_ERROR);

    // The customer is known at the provider the way the real path makes it so:
    // the owner row is what lets a webhook find its tenant.
    app(GatewayCustomerReferences::class)->for($this->customer, app(GatewayFactory::class)->make());
});

afterEach(fn () => Carbon::setTestNow());

/**
 * One webhook for the setup intent, then the processor — the event is a
 * trigger; the adapter queries the provider back.
 *
 * @param  array<string, mixed>  $object
 */
function d1_deliver_setup_webhook(array $object): void
{
    $externalId = 'evt_d1_'.substr(hash('sha256', json_encode($object, JSON_THROW_ON_ERROR)), 0, 12);
    $payload = (string) json_encode([
        'id' => $externalId,
        'type' => 'setup_intent.succeeded',
        'created' => Carbon::now()->getTimestamp(),
        'data' => ['object' => $object],
    ]);
    $timestamp = Carbon::now()->getTimestamp();
    app(TenantContext::class)->forget();

    test()->call('POST', '/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'ventpay-test-webhook-signing-value'),
    ], $payload)->assertOk();

    app(GatewayEventProcessor::class)->process((string) DB::table('gateway_events')->where('external_event_id', $externalId)->value('id'));
    app(TenantContext::class)->bind(test()->tenant->id, Mode::Test);
}

it('a lejárat a rögzített, kibontott setup intentből jön', function () {
    Http::fake(['api.stripe.com/v1/setup_intents/*' => Http::response($this->setup)]);

    $found = app(StripeGateway::class)->findSetup($this->setup['id']);

    expect($found?->expMonth)->toBe($this->setup['payment_method']['card']['exp_month'])
        ->and($found?->expYear)->toBe($this->setup['payment_method']['card']['exp_year']);
});

it('értelmetlen lejáratot nem fogad el — hó 1–12, év négy jegyű', function () {
    $card = fn (mixed $month, mixed $year): array => ['payment_method' => ['card' => ['exp_month' => $month, 'exp_year' => $year] + $this->setup['payment_method']['card']] + $this->setup['payment_method']] + $this->setup;

    Http::fake(['api.stripe.com/v1/setup_intents/*' => Http::sequence()
        ->push($card(13, 2030))->push($card(0, 2030))->push($card(5, 99))->push($card('12', '2030'))]);

    foreach (range(1, 4) as $_) {
        $found = app(StripeGateway::class)->findSetup($this->setup['id']);

        expect($found?->expMonth)->toBeNull()->and($found?->expYear)->toBeNull();
    }
});

it('a visszakérdezett lejárat tárolódik, és az ügyfél kártyalistájában látszik', function () {
    Http::fake(['api.stripe.com/v1/setup_intents/*' => Http::response($this->setup)]);

    d1_deliver_setup_webhook(['id' => $this->setup['id'], 'object' => 'setup_intent', 'customer' => $this->setup['customer']]);

    $this->context->bind($this->tenant->id, Mode::Test);
    $row = DB::table('payment_methods')->first();

    expect($row->exp_month)->toBe(10)
        ->and($row->exp_year)->toBe(2027)
        ->and($row->last_four)->toBe('4242');

    $cards = app(PaymentMethodDirectory::class)->of($this->customer);

    expect($cards)->toHaveCount(1)
        ->and($cards[0]->expMonth)->toBe(10)
        ->and($cards[0]->expYear)->toBe(2027);
});

it('a webhook payload lejáratát figyelmen kívül hagyja: a visszakérdezett objektum az igaz', function () {
    Http::fake(['api.stripe.com/v1/setup_intents/*' => Http::response($this->setup)]);

    // The inbound payload lies about the card: a different expiry.
    $poisoned = $this->setup;
    $poisoned['payment_method']['card']['exp_month'] = 1;
    $poisoned['payment_method']['card']['exp_year'] = 2099;

    d1_deliver_setup_webhook($poisoned);

    $this->context->bind($this->tenant->id, Mode::Test);
    $row = DB::table('payment_methods')->first();

    expect($row->exp_month)->toBe(10)->and($row->exp_year)->toBe(2027);
});

it('ha a visszakérdezett objektumnak nincs lejárata, a webhooké sem pótolja', function () {
    $queried = $this->setup;
    unset($queried['payment_method']['card']['exp_month'], $queried['payment_method']['card']['exp_year']);
    Http::fake(['api.stripe.com/v1/setup_intents/*' => Http::response($queried)]);

    d1_deliver_setup_webhook($this->setup);

    $this->context->bind($this->tenant->id, Mode::Test);
    $row = DB::table('payment_methods')->first();

    expect($row->exp_month)->toBeNull()->and($row->exp_year)->toBeNull();
});

it('a lejárat nincs sem az auditban, sem az outboxban, sem a naplóban, sem a tárolt webhook törzsben', function () {
    Http::fake(['api.stripe.com/v1/setup_intents/*' => Http::response($this->setup)]);

    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });

    d1_deliver_setup_webhook($this->setup);

    expect(DB::table('payment_methods')->value('exp_year'))->toBe(2027);

    $audit = json_encode(DB::table('audit_logs')->get()->all(), JSON_THROW_ON_ERROR);
    $outbox = json_encode(DB::table('outbox_events')->get()->all(), JSON_THROW_ON_ERROR);
    $webhook = (string) DB::table('gateway_events')->value('payload');

    // The year as a value of its own — not four digits inside a random uuid,
    // hash or signature, which made this test fail about once in a few
    // hundred runs (CI, 2026-12-12).
    $year = '/(?<![0-9a-f-])2027(?![0-9a-f-])/i';

    expect($audit)->toContain('payment_method.stored')
        ->and($audit)->not->toContain('exp_month')->not->toContain('exp_year')->not->toMatch($year)
        ->and($outbox)->not->toContain('exp_month')->not->toContain('exp_year')->not->toMatch($year)
        ->and($webhook)->not->toContain('"exp_month":10')->not->toMatch($year)
        ->and(implode("\n", $logged))->not->toContain('exp_month')->not->toContain('exp_year')->not->toMatch($year);
});

it('az elfeledtetés a lejáratot is törli a kártyáról', function () {
    Http::fake([
        'api.stripe.com/v1/setup_intents/*' => Http::response($this->setup),
        'api.stripe.com/v1/payment_methods/*' => Http::response(['id' => 'pm_x', 'object' => 'payment_method']),
    ]);
    d1_deliver_setup_webhook($this->setup);

    app(Payments::class)->forgetPaymentMethods($this->customer);

    $this->context->bind($this->tenant->id, Mode::Test);
    $row = DB::table('payment_methods')->first();

    expect($row->last_four)->toBeNull()->and($row->exp_month)->toBeNull()->and($row->exp_year)->toBeNull();
});

<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Dunning\Application\RunDunning;
use App\Modules\Dunning\Domain\Contracts\DunningProcesses;
use App\Modules\Payments\Domain\CardUpdate\CardUpdateOrigin;
use App\Modules\Payments\Domain\Contracts\CardUpdateLinks;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Platform\Domain\Contracts\Mailer;
use App\Modules\Platform\Domain\Contracts\PublicLinkRoutes;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\PublicLink\OpaqueToken;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Platform\Infrastructure\Outbox\RelayOutbox;
use App\Modules\Subscriptions\Domain\Contracts\CancellationFlow;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

// The provider customer the recorded customer-creating answer carries
// (TestCase fakes it).
define('CU_CUSTOMER', json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/stripe/customer_created.json'), true, 512, JSON_THROW_ON_ERROR)['id']);

/**
 * M7.6 (ADR 0007, spec 15.1, 20.13, 21.1): the hosted card update link,
 * `/p/card/{token}`.
 *
 * The token is the whole credential: 256 random bits, only its hash stored,
 * one live link per subscription, 72 hours, single use. The page itself holds
 * no card form and loads no provider script (SAQ-A): its one button opens the
 * provider's setup-mode checkout through ventPay's own `/r/` address. The
 * provider's word that the card was saved is a trigger; what binds the card
 * to the link is the read-back, its customer and its world, and the checkout
 * that THIS link opened.
 */
beforeEach(function () {
    Queue::fake();
    Cache::flush();
    $this->withoutVite();
    $this->providerFaked = false;
    $this->providerSession = 'open';
    $this->providerCustomer = CU_CUSTOMER;
    $this->sessionsCreated = 0;
    $this->providerCard = 'pm_CuPr0be1';
    $this->onSessionCreate = null;
    Carbon::setTestNow(Carbon::parse('2026-03-10T09:00:00Z'));

    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.webhook_secret', 'ventpay-test-webhook-signing-value');

    $this->context = app(TenantContext::class);
    $this->alpha = Tenant::create(['slug' => 'cu-alpha', 'name' => 'Alfa Szolgáltató Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'cu-beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    foreach ([$this->beta, $this->alpha] as $tenant) {
        $this->context->bind($tenant->id, Mode::Test);
        active_service_client([
            'client_id' => 'vemoa', 'name' => 'Vemoa',
            'scopes' => ['subscriptions.read', 'subscriptions.write'], 'customer_ref_prefix' => 'vemoa',
        ]);
    }

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->alpha->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_cuprobe', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Alfa sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('vemoa', 'pro', 'Pro csomag');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(9_900, $huf));
    $catalogue->publish($version->id);
    $this->versionId = $version->id;

    $this->customer = app(Customers::class)->create('Szalon Kft.', 'szalon@example.test', 'vemoa:biz_1')->id;
    $this->subscription = app(Subscriptions::class)->create($this->customer, $version->id, 'HUF')->id;
    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::Active, 'fizetve');

    app(RelayOutbox::class)->handle();
    $this->context->forget();
});

afterEach(fn () => Carbon::setTestNow());

function cu_bearer(string $tenantId): string
{
    return 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'vemoa', 'tenant_id' => $tenantId, 'scope' => 'subscriptions.read subscriptions.write',
    ]));
}

function cu_issue(string $tenantId, string $subscriptionId, array $body = [], ?string $key = null): TestResponse
{
    return test()->withHeaders([
        'Authorization' => 'Bearer '.cu_bearer($tenantId),
        'Idempotency-Key' => $key ?? (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$subscriptionId}/card-update-links", $body);
}

/** Issues a link through /v1 and returns its token. */
function cu_token(?string $subscriptionId = null): string
{
    $url = (string) cu_issue(test()->alpha->id, $subscriptionId ?? test()->subscription)->assertCreated()->json('data.url');

    return substr($url, strrpos($url, '/') + 1);
}

/** @return list<object> */
function cu_rows(string $table, ?string $tenantId = null, Mode $mode = Mode::Test): array
{
    return app(TenantContext::class)->runFor($tenantId ?? test()->alpha->id, fn () => DB::table($table)->orderBy('created_at')->get()->all(), $mode);
}

/** Rows of the alpha tenant's test world matching a column. */
function cu_count(string $table, string $column, string $value): int
{
    return (int) app(TenantContext::class)->runFor(test()->alpha->id, fn () => DB::table($table)->where($column, $value)->count(), Mode::Test);
}

/**
 * The provider's side: the session it makes, the session read back, the
 * saved card. Faked once per test, read from the test's own state.
 */
function cu_provider(string $sessionStatus = 'open', ?string $customer = null): void
{
    test()->providerSession = $sessionStatus;
    test()->providerCustomer = $customer ?? CU_CUSTOMER;

    if (test()->providerFaked) {
        return;
    }

    test()->providerFaked = true;

    Http::fake([
        'api.stripe.com/v1/checkout/sessions/*' => fn (Request $request) => Http::response([
            'id' => substr($request->url(), strrpos($request->url(), '/') + 1), 'object' => 'checkout.session', 'mode' => 'setup',
            'status' => test()->providerSession, 'url' => null, 'customer' => test()->providerCustomer,
            'setup_intent' => test()->providerSession === 'complete' ? 'seti_'.substr(test()->providerCard, 3) : null, 'expires_at' => 1_792_000_000,
        ]),
        'api.stripe.com/v1/checkout/sessions' => function () {
            $id = 'cs_test_CuPr0be'.(++test()->sessionsCreated);

            // A second press arriving while the provider still answers the
            // first: the hook runs once, inside the first call.
            if (test()->onSessionCreate !== null) {
                $hook = test()->onSessionCreate;
                test()->onSessionCreate = null;
                $hook();
            }

            return Http::response([
                'id' => $id, 'object' => 'checkout.session', 'mode' => 'setup', 'status' => 'open',
                'url' => 'https://checkout.stripe.com/c/pay/'.$id, 'customer' => CU_CUSTOMER,
                'setup_intent' => null, 'expires_at' => 1_792_000_000,
            ]);
        },
        'api.stripe.com/v1/setup_intents/*' => fn () => Http::response([
            'id' => 'seti_'.substr(test()->providerCard, 3), 'object' => 'setup_intent', 'status' => 'succeeded', 'usage' => 'off_session',
            'customer' => test()->providerCustomer, 'mandate' => null,
            'payment_method' => ['id' => test()->providerCard, 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 9, 'exp_year' => 2031]],
        ]),
    ]);
}

function cu_webhook(string $type, array $object): void
{
    $externalId = 'evt_'.substr(hash('sha256', $type.json_encode($object).microtime()), 0, 16);
    $payload = (string) json_encode([
        'id' => $externalId,
        'type' => $type,
        'created' => Carbon::now()->getTimestamp(),
        'livemode' => false,
        'data' => ['object' => $object],
    ]);
    $timestamp = Carbon::now()->getTimestamp();

    test()->call('POST', '/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'ventpay-test-webhook-signing-value'),
    ], $payload)->assertOk();

    app(GatewayEventProcessor::class)->process((string) DB::table('gateway_events')->where('external_event_id', $externalId)->value('id'));
}

/** The customer presses the page's button and follows ventPay's `/r/` address. */
function cu_open(string $token): string
{
    $location = (string) test()->post('/p/card/'.$token)->assertStatus(303)->headers->get('Location');

    expect($location)->toStartWith(rtrim((string) config('app.url'), '/').'/r/');

    return $location;
}

/** The provider confirms the page: notified, then asked. */
function cu_complete(string $sessionId = 'cs_test_CuPr0be1', ?string $customer = null): void
{
    cu_provider('complete', $customer);
    cu_webhook('checkout.session.completed', ['id' => $sessionId, 'object' => 'checkout.session']);
    app(TenantContext::class)->forget();
    // Twice: the link's own event is written while the first pass delivers.
    app(RelayOutbox::class)->handle();
    app(RelayOutbox::class)->handle();
}

// ---------------------------------------------------------------- issuing

it('/v1: a link a pay oldalon, 72 órára; az adatbázisban csak a token hash-e, az azonosítóból nem származtatható', function () {
    $response = cu_issue($this->alpha->id, $this->subscription, ['locale' => 'hu'])->assertCreated();

    $url = (string) $response->json('data.url');
    $token = substr($url, strrpos($url, '/') + 1);

    expect($url)->toBe(rtrim((string) config('app.url'), '/').'/p/card/'.$token)
        ->and($token)->toMatch('/^[A-Za-z0-9_-]{43}$/')
        ->and($response->json('data.subscription_id'))->toBe($this->subscription)
        ->and($response->json('data.customer_id'))->toBe($this->customer)
        ->and($response->json('data.status'))->toBe('active')
        ->and($response->json('data.expires_at'))->toBe('2026-03-13T09:00:00Z')
        ->and(str_contains($token, str_replace('-', '', (string) $response->json('data.id'))))->toBeFalse();

    // No provider field in the public answer (7th prohibition).
    expect(json_encode($response->json()))->not->toContain('stripe')->not->toContain('cus_')->not->toContain('gateway');

    [$link] = cu_rows('card_update_links');
    $route = DB::table('public_link_routes')->where('kind', 'card_update')->first();

    expect($link->token_hash)->toBe(hash('sha256', $token))
        ->and($route->token_hash)->toBe(hash('sha256', $token))
        ->and($route->resource_id)->toBe($link->id)
        ->and($link->origin)->toBe('api')
        ->and($link->subscription_id)->toBe($this->subscription)
        ->and($link->customer_id)->toBe($this->customer);

    // The raw token is nowhere at rest: not on the row, not in the route
    // index, not in the audit trail, not in the developer log.
    foreach (['card_update_links', 'public_link_routes', 'audit_logs', 'api_request_logs', 'outbox_events'] as $table) {
        expect(json_encode(cu_rows($table)))->not->toContain($token);
    }

    $audit = collect(cu_rows('audit_logs'))->firstWhere('action', 'card_update_link.created');
    expect($audit)->not->toBeNull()->and($audit->resource_id)->toBe($link->id);
});

it('/v1: ugyanazzal a kulccsal ugyanaz a link, URL nélkül; más törzzsel 422', function () {
    $key = (string) Str::uuid();
    $first = cu_issue($this->alpha->id, $this->subscription, [], $key)->assertCreated();
    $again = cu_issue($this->alpha->id, $this->subscription, [], $key)->assertCreated();

    expect($again->json('data.id'))->toBe($first->json('data.id'))
        ->and($again->json('data.url'))->toBeNull()
        ->and(cu_rows('card_update_links'))->toHaveCount(1);

    cu_issue($this->alpha->id, $this->subscription, ['locale' => 'de'], $key)->assertStatus(422);
});

it('/v1: előfizetésenként egy élő link — az új a régit visszavonja, a visszavont 404, mint az ismeretlen', function () {
    $old = cu_token();
    $new = cu_token();

    $this->get('/p/card/'.$old)->assertNotFound();
    $this->get('/p/card/'.$new)->assertOk();

    $rows = cu_rows('card_update_links');
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->revoked_at)->not->toBeNull()
        ->and($rows[1]->revoked_at)->toBeNull()
        ->and(cu_count('audit_logs', 'action', 'card_update_link.revoked'))->toBe(1);
});

it('/v1: idegen bérlő előfizetésére nem kérhető link; véglegesen várakozó előfizetésre 409', function () {
    cu_issue($this->beta->id, $this->subscription)->assertNotFound();

    $this->context->bind($this->alpha->id, Mode::Test);
    $waiting = app(Subscriptions::class)->create(app(Customers::class)->create('Várakozó Kft.', null, 'vemoa:biz_9')->id, $this->versionId, 'HUF')->id;
    $this->context->forget();

    cu_issue($this->alpha->id, $waiting)->assertStatus(409)->assertJsonPath('type', fn (string $type) => str_ends_with($type, 'card-update-unavailable'));
});

// ---------------------------------------------------------------- the page

it('az oldal: a merchant neve és a csomag, szkript és PSP-elem nélkül, szigorú fejlécekkel', function () {
    $token = cu_token();

    $response = $this->get('/p/card/'.$token, ['Accept-Language' => 'hu'])->assertOk();
    $html = (string) $response->getContent();

    expect($html)->toContain('Alfa Szolgáltató Kft.')
        ->toContain('Pro csomag')
        ->toContain('noindex')
        ->not->toContain('<script')
        ->not->toContain('js.stripe.com')
        ->not->toContain('data-page')
        ->not->toContain('<input type="text"')
        // A test-mode banner.
        ->toContain('pay__banner');

    expect($response->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")->not->toContain('script-src')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($response->headers->get('Set-Cookie'))->toBeNull();

    // Opening is a count, not an audit entry.
    expect((int) cu_rows('card_update_links')[0]->open_count)->toBe(1)
        ->and(collect(cu_rows('audit_logs'))->filter(fn ($row) => str_starts_with((string) $row->action, 'card_update_link.open'))->count())->toBe(0)
        ->and(cu_count('audit_logs', 'action', 'card_update_link.created'))->toBe(1);
});

it('ismeretlen, hibás alakú, nem kanonikus vagy másfajta token 404', function () {
    $token = cu_token();

    $this->get('/p/card/'.str_repeat('A', 43))->assertNotFound();
    $this->get('/p/card/short')->assertNotFound();
    $this->get('/index.php/p/card/'.$token)->assertNotFound();
    $this->post('/p/card/'.str_repeat('A', 43))->assertNotFound();

    // A cancellation token names nothing on the card page.
    $this->context->bind($this->alpha->id, Mode::Test);
    $cancelUrl = app(CancellationFlow::class)
        ->openSession($this->subscription, null, null, null, null)->url;
    $this->context->forget();

    $this->get('/p/card/'.substr((string) $cancelUrl, strrpos((string) $cancelUrl, '/') + 1))->assertNotFound();
});

it('72 óra után 410 barátságos oldallal; a lejárt link nem nyit fizetési oldalt', function () {
    $token = cu_token();

    Carbon::setTestNow(Carbon::now()->addHours(72)->addSecond());

    $this->get('/p/card/'.$token)->assertStatus(410);
    $this->post('/p/card/'.$token)->assertStatus(410);

    expect(cu_rows('checkout_sessions'))->toBe([]);
});

it('idegen bérlő vagy idegen mód tokenje 404', function () {
    $token = cu_token();

    // A route of another tenant naming this link: that tenant's rows hold nothing.
    $foreign = OpaqueToken::generate();
    $this->context->bind($this->beta->id, Mode::Test);
    app(PublicLinkRoutes::class)->register('card_update', $foreign, cu_rows('card_update_links')[0]->id, Carbon::now()->addDay());
    $this->context->forget();

    $this->get('/p/card/'.$foreign->value)->assertNotFound();
    $this->get('/p/card/'.$token)->assertOk();

    // A live link while live payments are off: the live world does not answer.
    $this->context->bind($this->alpha->id, Mode::Live);
    $customer = app(Customers::class)->create('Élő Kft.', null, 'vemoa:live_1')->id;
    $live = app(Subscriptions::class)->create($customer, $this->versionId, 'HUF')->id;
    app(Subscriptions::class)->transition($live, SubscriptionState::Active, 'fizetve');
    $liveUrl = (string) app(CardUpdateLinks::class)->issue($live, CardUpdateOrigin::Api)->url;
    $this->context->forget();

    config()->set('ventpay.live.payments', false);
    $this->get('/p/card/'.substr($liveUrl, strrpos($liveUrl, '/') + 1))->assertNotFound();
});

it('a rate limit tokenenként él', function () {
    config()->set('ventpay.payments.card_update.rate_limit_per_minute', 3);
    $token = cu_token();

    foreach (range(1, 3) as $i) {
        $this->get('/p/card/'.$token)->assertOk();
    }

    $this->get('/p/card/'.$token)->assertStatus(429);
});

it('a visszatérő oldalak tokent nem hordoznak, és nem sütiznek', function () {
    $this->get('/p/card/done')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $this->get('/p/card/canceled')->assertOk();
});

// ---------------------------------------------------------------- the provider's page

it('a gomb setup módú Checkoutot nyit a ventPay /r/ címén át; a token sem a success_url-ben, sem a cancel_url-ben nincs', function () {
    cu_provider();
    $token = cu_token();

    $location = cu_open($token);
    $this->get(substr($location, strlen(rtrim((string) config('app.url'), '/'))))->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_CuPr0be1');

    Http::assertSent(function (Request $request) use ($token): bool {
        if (! str_ends_with($request->url(), '/v1/checkout/sessions')) {
            return false;
        }

        return $request['mode'] === 'setup'
            && $request['customer'] === CU_CUSTOMER
            && str_ends_with((string) $request['success_url'], '/p/card/done')
            && str_ends_with((string) $request['cancel_url'], '/p/card/canceled')
            && ! str_contains($request->body(), $token);
    });

    [$link] = cu_rows('card_update_links');
    [$checkout] = cu_rows('checkout_sessions');

    // The idempotency key comes from the link, not from chance (ADR 0007).
    expect($checkout->idempotency_key)->toBe('card_update_link:'.$link->id.':1')
        ->and($checkout->client_reference)->toBe('card_update_link:'.$link->id)
        ->and($link->setup_session_id)->toBe($checkout->id)
        ->and($link->gateway_customer_id)->toBe(CU_CUSTOMER)
        // The provider's page address is never kept.
        ->and(json_encode($link))->not->toContain('checkout.stripe.com');
});

it('a sikeres kártyacsere visszakérdezve elhasználja a linket: kártya, mandátum, kimenő esemény, audit — és utána 410', function () {
    cu_provider();
    $token = cu_token();
    cu_open($token);

    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->message.' '.json_encode($message->context);
    });

    cu_complete();

    [$link] = cu_rows('card_update_links');
    $method = cu_rows('payment_methods')[0];

    expect($link->used_at)->not->toBeNull()
        ->and($link->payment_method_id)->toBe($method->id)
        ->and($method->last_four)->toBe('4242')
        ->and((int) $method->exp_month)->toBe(9)
        ->and(cu_count('outbox_events', 'name', 'card_update_link.used'))->toBe(1)
        ->and(cu_count('audit_logs', 'action', 'card_update_link.used'))->toBe(1);

    // The audit entry carries no card detail (D1: not in audit).
    // Read as values, not substrings: four digits can sit inside a uuid.
    $changes = json_decode((string) collect(cu_rows('audit_logs'))->firstWhere('action', 'card_update_link.used')?->changes, true);

    expect(array_keys($changes))->toEqualCanonicalizing(['subscription_id', 'checkout_id', 'payment_method_id'])
        ->and(array_values($changes))->not->toContain('4242')->not->toContain('2031')->not->toContain(9)->not->toContain(2031);

    $this->get('/p/card/'.$token)->assertStatus(410);
    $this->post('/p/card/'.$token)->assertStatus(410);

    // Nothing logged carries the token, and nothing card-number shaped.
    foreach ($logged as $line) {
        expect($line)->not->toContain($token)->not->toMatch('/\b\d{13,19}\b/');
    }
});

it('idegen customer a visszakérdezett objektumban: semmi nem kapcsolódik, a link marad', function () {
    cu_provider();
    $token = cu_token();
    cu_open($token);

    // The read-back answers for another customer: the checkout itself refuses
    // (the queue retries), and the link stays as it is.
    try {
        cu_complete(customer: 'cus_SomeoneElse1');
    } catch (Throwable) {
        // Thrown up through the event processor; the event stays for retry.
    }

    [$link] = cu_rows('card_update_links');
    expect($link->used_at)->toBeNull()
        ->and(cu_count('outbox_events', 'name', 'card_update_link.used'))->toBe(0);

    $this->get('/p/card/'.$token)->assertOk();
});

it('a link gateway-customere nem egyezik a visszakérdezett customerrel: a kártya mentődik, a link nem használódik el', function () {
    cu_provider();
    $token = cu_token();
    cu_open($token);

    $this->context->bind($this->alpha->id, Mode::Test);
    DB::table('card_update_links')->update(['gateway_customer_id' => 'cus_Tampered01']);
    $this->context->forget();

    cu_complete();

    [$link] = cu_rows('card_update_links');
    expect($link->used_at)->toBeNull()
        ->and(cu_rows('payment_methods'))->toHaveCount(1)
        ->and(cu_count('outbox_events', 'name', 'card_update_link.used'))->toBe(0);
});

it('idegen mód: a másik világ eseménye nem éri el a linket', function () {
    cu_provider();
    $token = cu_token();
    cu_open($token);

    $checkoutId = cu_rows('checkout_sessions')[0]->id;
    $linkId = cu_rows('card_update_links')[0]->id;

    Event::dispatch(new OutboxEvent('checkout.completed', [
        'checkout_id' => $checkoutId,
        'customer_id' => $this->customer,
        'client_reference' => 'card_update_link:'.$linkId,
        'payment_method_id' => (string) Str::uuid(),
    ], (string) Str::uuid(), $this->alpha->id, mode: Mode::Live));

    expect(cu_rows('card_update_links')[0]->used_at)->toBeNull();
});

it('a megerősítés a laphoz kötött: egy korábbi, felülírt fizetési oldal befejezése nem használja el a linket', function () {
    cu_provider();
    $token = cu_token();
    cu_open($token);
    cu_open($token);

    [$link] = cu_rows('card_update_links');
    expect((int) $link->checkout_count)->toBe(2);

    // The first page, finished late in another tab.
    cu_complete('cs_test_CuPr0be1');

    expect(cu_rows('card_update_links')[0]->used_at)->toBeNull();

    cu_complete('cs_test_CuPr0be2');

    expect(cu_rows('card_update_links')[0]->used_at)->not->toBeNull();
});

it('dupla kattintás, fordított válaszsorrend: a link a LEGUTÓBBI oldalhoz kötődik, nem a későn válaszolóhoz (#180 review BLOCKING 1)', function () {
    cu_provider();
    $token = cu_token();

    // Press A asks the provider; while it waits, press B opens and binds
    // page 2. A's answer (page 1) arrives last.
    $this->onSessionCreate = function () use ($token): void {
        $opening = app(CardUpdateLinks::class)->open($token);
        expect($opening?->redirectUrl)->not->toBeNull();
    };

    // A, superseded while it waited: no provider page is handed out — the
    // card page shows again, and the customer follows B.
    $this->post('/p/card/'.$token)->assertOk();

    [$link] = cu_rows('card_update_links');
    expect((int) $link->checkout_count)->toBe(2)
        ->and($this->sessionsCreated)->toBe(2)
        ->and(cu_count('checkout_sessions', 'gateway_reference', 'cs_test_CuPr0be2'))->toBe(1)
        ->and(collect(cu_rows('checkout_sessions'))->firstWhere('gateway_reference', 'cs_test_CuPr0be2')->id)->toBe($link->setup_session_id);

    // The customer finishes B: the link is used, and dunning hears of it.
    cu_complete('cs_test_CuPr0be2');

    expect(cu_rows('card_update_links')[0]->used_at)->not->toBeNull();
});

it('az elhasználás atomikus: a második befejezés semmit nem ír', function () {
    cu_provider();
    $token = cu_token();
    cu_open($token);
    cu_complete();

    $this->context->bind($this->alpha->id, Mode::Test);
    $link = DB::table('card_update_links')->first();
    $again = app(CardUpdateLinks::class)->complete((string) $link->setup_session_id, 'card_update_link:'.$link->id);
    $this->context->forget();

    expect($again)->toBeFalse()
        ->and(cu_count('outbox_events', 'name', 'card_update_link.used'))->toBe(1)
        ->and(cu_count('audit_logs', 'action', 'card_update_link.used'))->toBe(1);
});

it('a fizetési oldal nyitásának száma korlátos: utána 410, új link kell', function () {
    config()->set('ventpay.payments.card_update.max_checkouts', 2);
    cu_provider();
    $token = cu_token();

    cu_open($token);
    cu_open($token);

    $this->post('/p/card/'.$token)->assertStatus(410);
});

it('ha a szolgáltató nem válaszol, nem nyílik semmi: 503, és a link marad', function () {
    Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::response(['error' => ['type' => 'api_error']], 500)]);
    $token = cu_token();

    $this->post('/p/card/'.$token)->assertStatus(503);

    expect(cu_rows('card_update_links')[0]->setup_session_id)->toBeNull();
    $this->get('/p/card/'.$token)->assertOk();
});

// ---------------------------------------------------------------- dunning

it('a dunning az ügyfélre várva linket küld: a levél adataiban a link, a tárgyában és a naplóban nincs; az oldalon az esedékes összeg', function () {
    $this->context->bind($this->alpha->id, Mode::Test);
    $documentId = cu_document($this->subscription, $this->customer, 12_700);

    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->message.' '.json_encode($message->context);
    });

    app(DunningProcesses::class)->recordFailure($documentId, $this->customer, 'card_unusable');

    $messages = app(Mailer::class)->suppressed();
    expect($messages)->toHaveCount(1);

    $url = (string) $messages[0]->data['card_update_url'];
    $token = substr($url, strrpos($url, '/') + 1);

    expect($url)->toContain('/p/card/')
        ->and($messages[0]->subject)->toBeNull()
        ->and((string) $messages[0]->subject)->not->toContain($token);

    // The published event does not carry the address (ADR 0007: no third party).
    expect(json_encode(DB::table('outbox_events')->where('name', 'dunning.customer_action_required')->value('payload')))->not->toContain('/p/card/');

    $link = DB::table('card_update_links')->first();
    expect($link->origin)->toBe('dunning')->and($link->billing_document_id)->toBe($documentId);

    $this->context->forget();

    foreach ($logged as $line) {
        expect($line)->not->toContain($token);
    }

    // The amount due, formatted by the backend.
    expect((string) $this->get('/p/card/'.$token, ['Accept-Language' => 'hu'])->assertOk()->getContent())->toMatch('/12\\D{1,3}700/u');
});

it('a dunning-levél ismétlése nem von vissza egy már kiküldött linket', function () {
    $this->context->bind($this->alpha->id, Mode::Test);
    $documentId = cu_document($this->subscription, $this->customer, 12_700);

    app(DunningProcesses::class)->recordFailure($documentId, $this->customer, 'card_unusable');
    app(DunningProcesses::class)->recordFailure($documentId, $this->customer, 'card_unusable');

    expect(DB::table('card_update_links')->count())->toBe(1)
        ->and(DB::table('card_update_links')->whereNull('revoked_at')->count())->toBe(1);
});

it('sikeres kártyacsere után a dunning újrapróbálást ütemez', function () {
    cu_provider();
    $this->context->bind($this->alpha->id, Mode::Test);
    $documentId = cu_document($this->subscription, $this->customer, 12_700);
    app(DunningProcesses::class)->recordFailure($documentId, $this->customer, 'card_unusable');

    expect(DB::table('dunning_processes')->value('state'))->toBe('awaiting_customer');

    $url = (string) app(Mailer::class)->suppressed()[0]->data['card_update_url'];
    $this->context->forget();

    cu_open(substr($url, strrpos($url, '/') + 1));
    cu_complete();

    $this->context->bind($this->alpha->id, Mode::Test);
    $process = DB::table('dunning_processes')->first();

    // Decision (f): today's pass on the tenant's charging days — 2026-03-10
    // is a Tuesday in Budapest, so exactly now, not a rung of the old schedule.
    $audit = collect(cu_rows('audit_logs'))->firstWhere('action', 'dunning.resumed_after_card_update');
    $changes = json_decode((string) $audit->changes, true);

    expect($process->state)->toBe('active')
        ->and(Carbon::parse((string) $process->next_attempt_at)->equalTo(Carbon::now()))->toBeTrue()
        ->and($changes['state_before'])->toBe('awaiting_customer')
        ->and($changes['from'])->toBeNull()
        ->and($changes['to'])->toBe(Carbon::now()->utc()->toIso8601String())
        ->and(app(DunningProcesses::class)->due(Carbon::now()))->toHaveCount(1);
});

it('a kártyacsere egy hétvégi napon a következő terhelési napra ütemez', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-14T09:00:00Z')); // Saturday
    $this->context->bind($this->alpha->id, Mode::Test);
    $documentId = cu_document($this->subscription, $this->customer, 12_700);
    app(DunningProcesses::class)->recordFailure($documentId, $this->customer, 'card_unusable');

    expect(app(DunningProcesses::class)->resumeAfterCardUpdate($this->subscription))->toBe(1);

    $next = Carbon::parse((string) DB::table('dunning_processes')->value('next_attempt_at'))->setTimezone('Europe/Budapest');

    expect($next->isWeekday())->toBeTrue()
        ->and($next->toDateString())->toBe('2026-03-16');
});

it('a futó kísérlet (élő claim) folyamatát a kártyacsere nem mozdítja', function () {
    $this->context->bind($this->alpha->id, Mode::Test);
    $documentId = cu_document($this->subscription, $this->customer, 12_700);
    app(DunningProcesses::class)->recordFailure($documentId, $this->customer, 'card_unusable');
    DB::table('dunning_processes')->update(['state' => 'active', 'next_attempt_at' => Carbon::now()->addDays(5), 'attempt_claimed_at' => Carbon::now()->subMinute()]);
    $before = DB::table('dunning_processes')->first();

    expect(app(DunningProcesses::class)->resumeAfterCardUpdate($this->subscription))->toBe(0);

    $after = DB::table('dunning_processes')->first();

    expect($after->next_attempt_at)->toBe($before->next_attempt_at)
        ->and($after->state)->toBe('active')
        ->and(DB::table('audit_logs')->where('action', 'dunning.resumed_after_card_update')->count())->toBe(0);
});

it('a már esedékes folyamatot a kártyacsere érintetlenül hagyja; a későbbit mára hozza', function () {
    $this->context->bind($this->alpha->id, Mode::Test);
    $documentId = cu_document($this->subscription, $this->customer, 12_700);
    app(DunningProcesses::class)->recordFailure($documentId, $this->customer, 'card_unusable');
    $due = Carbon::now()->subHour();
    DB::table('dunning_processes')->update(['state' => 'active', 'next_attempt_at' => $due]);

    expect(app(DunningProcesses::class)->resumeAfterCardUpdate($this->subscription))->toBe(0)
        ->and(Carbon::parse((string) DB::table('dunning_processes')->value('next_attempt_at'))->equalTo($due))->toBeTrue();

    DB::table('dunning_processes')->update(['next_attempt_at' => Carbon::now()->addDays(4)]);

    expect(app(DunningProcesses::class)->resumeAfterCardUpdate($this->subscription))->toBe(1)
        ->and(Carbon::parse((string) DB::table('dunning_processes')->value('next_attempt_at'))->equalTo(Carbon::now()))->toBeTrue();
});

it('a kártyacsere utáni újrapróbálás az ÚJ kártyát terheli, nem a régit (#180 security SHOULD 3)', function () {
    // The old card: saved through an earlier link, with its mandate.
    cu_provider();
    $this->providerCard = 'pm_CuOld0001';
    cu_open(cu_token());
    cu_complete('cs_test_CuPr0be1');

    // It stops working; dunning asks the customer, who saves a new card.
    $this->context->bind($this->alpha->id, Mode::Test);
    $documentId = cu_document($this->subscription, $this->customer, 12_700);
    app(DunningProcesses::class)->recordFailure($documentId, $this->customer, 'card_unusable');
    $url = (string) app(Mailer::class)->suppressed()[0]->data['card_update_url'];
    $this->context->forget();

    $this->providerCard = 'pm_CuNew0002';
    cu_open(substr($url, strrpos($url, '/') + 1));
    cu_complete('cs_test_CuPr0be2');

    $used = collect(cu_rows('card_update_links'))->firstWhere('origin', 'dunning');
    expect($used->used_at)->not->toBeNull();

    // The retry asks the provider with the new card.
    Http::fake(['api.stripe.com/v1/payment_intents*' => Http::response(
        json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/stripe/payment_intent_off_session_succeeded.json'), true),
    )]);

    $this->context->bind($this->alpha->id, Mode::Test);
    expect(app(Payments::class)->usablePaymentMethodFor($this->customer))->toBe((string) $used->payment_method_id);

    app(RunDunning::class)->handle();

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/v1/payment_intents')
        && $request->method() === 'POST'
        && ($request->data()['payment_method'] ?? null) === 'pm_CuNew0002');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/v1/payment_intents')
        && ($request->data()['payment_method'] ?? null) === 'pm_CuOld0001');
});

/** A finalised document of the subscription, owed in full. */
function cu_document(string $subscriptionId, string $customerId, int $total): string
{
    $id = (string) Str::uuid();
    $now = Carbon::now();

    DB::table('billing_documents')->insert([
        'id' => $id, 'tenant_id' => test()->alpha->id, 'subscription_id' => $subscriptionId,
        'customer_id' => $customerId, 'status' => 'open', 'currency' => 'HUF',
        'period_start' => $now, 'period_end' => $now->copy()->addMonth(),
        'subtotal_minor' => $total, 'total_minor' => $total, 'finalized_at' => $now,
        'created_at' => $now, 'updated_at' => $now,
    ]);

    return $id;
}

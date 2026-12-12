<?php

declare(strict_types=1);

use App\Modules\Customers\Application\ForgetCustomer;
use App\Modules\Payments\Domain\Contracts\MerchantCheckouts;
use App\Modules\Payments\Domain\Contracts\MerchantRefunds;
use App\Modules\Payments\Domain\Gateway\ConfirmedSetup;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutReadback;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutRequest;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutState;
use App\Modules\Payments\Domain\MerchantPayment\CheckoutSettlement;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentNotRefundable;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundReason;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundView;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedGateway;

uses(RefreshesSchema::class);

/*
 * Connect V4c (ADR 0012 7., 14. (d)(e)(h)): a fizetési link. A ventPay saját
 * `/m/pay/{token}` címe, legfeljebb 14 napig, az első sikeres fizetésig
 * többször megnyitható; linkenként EGY élő hosztolt fizetőoldal, a korábbi
 * lejáratva; a második sikeres fizetés automatikusan visszatérül. Az oldalon
 * vendég-PII nincs, csak a merchant neve, az összeg és a cél.
 */

const PL_SCOPES = 'merchants.read merchants.write merchant_payments.read merchant_payments.write merchant_refunds.write';
const PL_MANDATE = 'A szalon a foglalás maradékát és a lemondási díjat erről a kártyáról terhelheti, legfeljebb a megadott összegig.';

beforeEach(function () {
    Http::preventStrayRequests();
    $this->withoutVite();
    config()->set('ventpay.payments.driver', 'null');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'pl-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $scopes = explode(' ', PL_SCOPES);
    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => $scopes, 'customer_ref_prefix' => 'vemoa']);
    active_service_client(['client_id' => 'other', 'name' => 'Other', 'scopes' => $scopes, 'customer_ref_prefix' => 'other']);
    active_service_client(['client_id' => 'vemoa-live', 'name' => 'Vemoa (live)', 'scopes' => $scopes, 'customer_ref_prefix' => 'vlive', 'livemode' => true]);
    $this->context->forget();

    $this->null = app(NullGateway::class);
    $this->gateway = new ScriptedGateway($this->null);
    app()->instance(NullGateway::class, $this->gateway);

    $this->merchant = pl_merchant();
});

function pl_headers(string $client = 'vemoa'): array
{
    return ['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => test()->tenant->id, 'scope' => PL_SCOPES,
    ])), 'Accept' => 'application/json'];
}

function pl_merchant(string $ref = 'vemoa:salon_1', string $client = 'vemoa', Mode $mode = Mode::Test): string
{
    $id = (string) test()->withHeaders(pl_headers($client) + ['Idempotency-Key' => 'm-'.Str::random(12)])
        ->postJson('/v1/merchants', [
            'external_ref' => $ref, 'legal_form' => 'company', 'legal_name' => 'Szalon Kft.',
            'display_name' => 'Anna Szalon', 'email' => 'salon@example.test', 'business_category' => 'hair_salon',
            'country' => 'HU', 'currency' => 'HUF',
        ])->assertCreated()->json('data.id');

    pl_as_tenant(fn () => DB::table('merchants')->where('id', $id)->update(['status' => 'active', 'charges_enabled' => true]), $mode);

    return $id;
}

function pl_as_tenant(callable $run, Mode $mode = Mode::Test): mixed
{
    $context = app(TenantContext::class);
    $context->bind(test()->tenant->id, $mode);

    try {
        return $run();
    } finally {
        $context->forget();
    }
}

/** @return array<string, mixed> */
function pl_body(string $merchant, array $overrides = []): array
{
    return $overrides + [
        'merchant' => $merchant,
        'customer_ref' => 'vemoa:guest_1',
        'amount' => ['amount_minor' => 12000, 'currency' => 'HUF'],
        'purpose' => 'deposit',
        'description' => 'Foglaló — hajvágás',
        'metadata' => ['external_ref' => 'booking_1'],
    ];
}

function pl_create(array $body, string $client = 'vemoa', ?string $key = null)
{
    return test()->withHeaders(pl_headers($client) + ['Idempotency-Key' => $key ?? 'pl-'.Str::random(12)])
        ->postJson('/v1/merchant-payment-links', $body);
}

/** @return array{0: string, 1: string} the link id and its token */
function pl_link(array $overrides = []): array
{
    $response = pl_create(pl_body(test()->merchant, $overrides))->assertCreated();
    $url = (string) $response->json('data.url');

    return [(string) $response->json('data.id'), substr($url, strrpos($url, '/') + 1)];
}

function pl_link_row(string $id): object
{
    return pl_as_tenant(fn () => DB::table('merchant_payment_links')->where('id', $id)->first());
}

/** @return list<object> */
function pl_payments(string $linkId): array
{
    // The clock is frozen: the link's live opening is the last one.
    $current = pl_link_row($linkId)->current_payment_id;
    $rows = pl_as_tenant(fn () => DB::table('merchant_payments')->where('payment_link_id', $linkId)->get()->all());
    usort($rows, fn (object $a, object $b): int => ($a->id === $current) <=> ($b->id === $current));

    return $rows;
}

/** The link is paid the way a guest pays it: an opening, read back as paid. */
function pl_pay(string $linkId, string $token): object
{
    test()->post('/m/pay/'.$token)->assertStatus(303);
    $payment = pl_payments($linkId)[0];
    test()->gateway->onMerchantCheckoutRead = fn () => pl_paid($payment);
    pl_settle($payment);
    test()->gateway->onMerchantCheckoutRead = null;
    test()->gateway->sequence = [];

    return $payment;
}

/** The provider reads this checkout back as paid. */
function pl_paid(object $payment, ?ConfirmedSetup $card = null, ?string $echo = null): MerchantCheckoutReadback
{
    return new MerchantCheckoutReadback(
        reference: (string) $payment->checkout_reference,
        accountReference: (string) $payment->account_reference,
        livemode: false,
        state: MerchantCheckoutState::Paid,
        amount: Money::of((int) $payment->amount_minor, app(Currencies::class)->get((string) $payment->currency)),
        intentReference: 'pi_'.substr((string) $payment->id, 0, 8),
        chargeReference: 'ch_'.substr((string) $payment->id, 0, 8),
        customerReference: $card?->customerReference,
        savedCard: $card,
        shownMandateText: $echo,
        failure: null,
    );
}

function pl_settle(object $payment): void
{
    pl_as_tenant(fn () => app(MerchantCheckouts::class)->settle('null', (string) $payment->account_reference, (string) $payment->checkout_reference, false));
}

it('létrehozza a linket: a ventPay /m/pay/ címe EGYSZER jön vissza, a tokenből csak a hash marad', function () {
    $response = pl_create(pl_body($this->merchant))->assertCreated()
        ->assertJsonPath('data.merchant_id', $this->merchant)
        ->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.purpose', 'deposit')
        ->assertJsonPath('data.amount.amount_minor', 12000)
        ->assertJsonPath('data.amount.currency', 'HUF')
        ->assertJsonPath('data.merchant_payment_id', null);

    $url = (string) $response->json('data.url');
    $token = substr($url, strrpos($url, '/') + 1);

    expect($url)->toBe(rtrim((string) config('app.url'), '/').'/m/pay/'.$token)
        ->and(strlen($token))->toBe(43)
        ->and(psp_leaks((string) $response->getContent()))->toBe([])
        ->and(abs(Carbon::parse((string) $response->json('data.expires_at'))->diffInSeconds(Carbon::now()->addDays(7))))->toBeLessThan(5);

    // Only the hash, in the route index; no table holds the token itself.
    $route = DB::table('public_link_routes')->first();
    expect($route->token_hash)->toBe(hash('sha256', $token))
        ->and($route->kind)->toBe('merchant_payment_link')
        ->and($route->resource_id)->toBe($response->json('data.id'))
        ->and(json_encode(pl_link_row($response->json('data.id'))))->not->toContain($token)
        ->and(DB::table('idempotency_keys')->where('response_body', 'like', '%'.$token.'%')->count())->toBe(0)
        // Nothing opened at the provider yet.
        ->and($this->gateway->sequence)->toBe([]);
});

it('ugyanazzal az Idempotency-Key-jel ugyanaz a link jön vissza, cím nélkül — második link nincs', function () {
    $first = pl_create(pl_body($this->merchant), key: 'same-link')->assertCreated();
    $second = pl_create(pl_body($this->merchant), key: 'same-link')->assertCreated();

    expect($second->json('data.id'))->toBe($first->json('data.id'))
        ->and($second->json('data.url'))->toBeNull()
        ->and(pl_as_tenant(fn () => DB::table('merchant_payment_links')->count()))->toBe(1)
        ->and(DB::table('public_link_routes')->count())->toBe(1);

    // Another caller's same key is its own link.
    $foreign = mp_like_other_merchant();
    pl_create(pl_body($foreign, ['customer_ref' => 'other:guest_1']), 'other', 'same-link')->assertCreated();
    expect(pl_as_tenant(fn () => DB::table('merchant_payment_links')->count()))->toBe(2);
});

function mp_like_other_merchant(): string
{
    return pl_merchant('other:salon_1', 'other');
}

it('a lejárat legfeljebb 14 nap és a jövőben van — különben 422, és semmi nem íródik', function (string $expiresAt) {
    pl_create(pl_body($this->merchant, ['expires_at' => $expiresAt]))->assertStatus(422)->assertJsonValidationErrors(['expires_at']);

    expect(pl_as_tenant(fn () => DB::table('merchant_payment_links')->count()))->toBe(0)
        ->and(DB::table('public_link_routes')->count())->toBe(0);
})->with([
    'tizenöt nap' => [fn () => Carbon::now()->addDays(14)->addMinute()->toIso8601ZuluString()],
    'múlt' => [fn () => Carbon::now()->subMinute()->toIso8601ZuluString()],
]);

it('a 14. nap még elfogadott lejárat', function () {
    $at = Carbon::now()->addDays(14)->startOfSecond();
    pl_create(pl_body($this->merchant, ['expires_at' => $at->toIso8601ZuluString()]))->assertCreated()
        ->assertJsonPath('data.expires_at', $at->toIso8601ZuluString());
});

it('idegen előtagú merchant 404, idegen előtagú vendég 422 unknown-reference — írás nélkül', function () {
    $foreign = mp_like_other_merchant();

    pl_create(pl_body($foreign))->assertStatus(404)->assertJsonPath('type', 'https://ventpay.app/problems/merchant-not-found');
    // A guest another app made is not this caller's to name.
    pl_create(pl_body($foreign, ['customer_ref' => 'other:guest_9']), 'other')->assertCreated();
    // A 422 either way, as on /merchant-payments: the caller cannot tell a
    // foreign guest from one that does not exist.
    pl_create(pl_body($this->merchant, ['customer_ref' => 'other:guest_9']))->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/external-ref-prefix-mismatch');
    pl_create(pl_body($this->merchant, ['customer_ref' => 'other:nobody']))->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/external-ref-prefix-mismatch');

    expect(pl_as_tenant(fn () => DB::table('merchant_payment_links')->where('merchant_id', $this->merchant)->count()))->toBe(0);
});

it('élő világban CONNECT_LIVE nélkül 409, mielőtt bármi íródna', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.live.connect', true);
    $live = pl_merchant('vlive:salon_1', 'vemoa-live', Mode::Live);
    config()->set('ventpay.live.connect', false);

    pl_create(pl_body($live, ['customer_ref' => 'vlive:guest_1']), 'vemoa-live')->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/connect-not-live');

    expect(pl_as_tenant(fn () => [DB::table('merchant_payment_links')->count(), DB::table('customers')->where('external_ref', 'vlive:guest_1')->count()], Mode::Live))
        ->toBe([0, 0])
        ->and(DB::table('public_link_routes')->count())->toBe(0);
});

it('az oldal csak a merchant nevét, az összeget és a célt mutatja — vendég-PII nélkül, süti és keretezés nélkül', function () {
    [, $token] = pl_link();

    $page = $this->get('/m/pay/'.$token, ['Accept-Language' => 'hu'])->assertOk();
    $html = (string) $page->getContent();

    expect($html)->toContain('Anna Szalon')
        ->and($html)->toContain('Foglaló — hajvágás')
        ->and($html)->toMatch('/12[\x{00A0}\x{202F} .]?000/u')
        ->and($html)->not->toContain('guest_1')
        ->and($html)->not->toContain('booking_1')
        ->and($html)->not->toContain('salon@example.test')
        ->and($html)->not->toContain('Szalon Kft.')
        ->and(psp_leaks($html))->toBe([]);

    expect((string) $page->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'")
        ->and((string) $page->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")
        ->and($page->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and((string) $page->headers->get('X-Robots-Tag'))->toContain('noindex')
        ->and((string) $page->headers->get('Cache-Control'))->toContain('no-store')
        ->and($page->headers->getCookies())->toBe([]);
});

it('az oldal a vendég nyelvén szól — mind a hét termék-nyelven', function (string $locale, string $button) {
    [, $token] = pl_link();

    $page = $this->get('/m/pay/'.$token, ['Accept-Language' => $locale])->assertOk();

    expect((string) $page->getContent())->toContain($button)
        ->and($page->headers->get('Content-Language'))->toBe($locale);
})->with([
    ['en', 'Pay'], ['hu', 'Fizetés'], ['de', 'Bezahlen'], ['fr', 'Payer'], ['it', 'Paga'], ['es', 'Pagar'], ['ru', 'Оплатить'],
]);

it('ismeretlen token 404, a válaszban a token nélkül', function () {
    $token = str_repeat('A', 43);

    $page = $this->get('/m/pay/'.$token)->assertNotFound();
    expect((string) $page->getContent())->not->toContain($token);
    $this->post('/m/pay/'.$token)->assertNotFound();
});

it('a megnyitás a merchant fiókján nyit Checkoutot, és a ventPay /r/ linkjére küld; a visszatérési címekben nincs token', function () {
    [$linkId, $token] = pl_link();
    $requests = [];
    $this->gateway->onMerchantCheckout = function (MerchantCheckoutRequest $request) use (&$requests) {
        $requests[] = $request;

        return test()->null->createMerchantCheckout($request);
    };

    $response = $this->post('/m/pay/'.$token)->assertStatus(303);

    expect((string) $response->headers->get('Location'))->toStartWith(rtrim((string) config('app.url'), '/').'/r/')
        ->and($response->headers->getCookies())->toBe([]);

    [$payment] = pl_payments($linkId);
    $link = pl_link_row($linkId);

    expect($payment->status)->toBe('requires_payment_method')
        ->and($payment->merchant_id)->toBe($this->merchant)
        ->and((int) $payment->amount_minor)->toBe(12000)
        ->and($payment->external_ref)->toBe('booking_1')
        ->and($link->current_payment_id)->toBe($payment->id)
        ->and((int) $link->openings)->toBe(1)
        ->and($requests[0]->successUrl)->not->toContain($token)
        ->and($requests[0]->cancelUrl)->not->toContain($token)
        ->and($requests[0]->saveCard)->toBeFalse();
});

it('egy új megnyitás ELŐBB lejáratja a korábbi Checkoutot, és csak utána nyit újat', function () {
    [$linkId, $token] = pl_link();

    $this->post('/m/pay/'.$token)->assertStatus(303);
    $this->post('/m/pay/'.$token)->assertStatus(303);

    [$first, $second] = pl_payments($linkId);

    expect($this->gateway->sequence)->toBe(['checkout', 'expire', 'checkout'])
        ->and($this->gateway->expiredCheckouts)->toBe([$first->checkout_reference])
        // The payment moves on the provider's own event, read back.
        ->and($first->status)->toBe('requires_payment_method')
        ->and($second->status)->toBe('requires_payment_method')
        ->and(pl_link_row($linkId)->current_payment_id)->toBe($second->id)
        ->and((int) pl_link_row($linkId)->openings)->toBe(2);
});

it('S5: ha a korábbi Checkout már fizetve, a lejáratás nem sikerül — új nem nyílik', function () {
    [$linkId, $token] = pl_link();
    $this->post('/m/pay/'.$token)->assertStatus(303);
    $this->gateway->onMerchantCheckoutExpire = fn () => MerchantCheckoutState::Paid;

    $page = $this->post('/m/pay/'.$token)->assertOk();

    expect(count(pl_payments($linkId)))->toBe(1)
        ->and($this->gateway->sequence)->toBe(['checkout', 'expire'])
        ->and((string) $page->getContent())->toContain('data-state="processing"');
});

it('ha a lejáratás válasz nélkül marad, új nem nyílik, és a link érintetlen', function () {
    [$linkId, $token] = pl_link();
    $this->post('/m/pay/'.$token)->assertStatus(303);
    $this->gateway->onMerchantCheckoutExpire = fn () => MerchantCheckoutState::Open;

    $this->post('/m/pay/'.$token)->assertStatus(503);

    expect(count(pl_payments($linkId)))->toBe(1)
        ->and((int) pl_link_row($linkId)->openings)->toBe(1)
        ->and(pl_payments($linkId)[0]->status)->toBe('requires_payment_method');
});

it('ha a szolgáltató nem nyit Checkoutot, a fizetés canceled marad (nem tűnik el), és a link újra megnyitható', function () {
    [$linkId, $token] = pl_link();
    $this->gateway->failMerchantCheckout = true;

    $this->post('/m/pay/'.$token)->assertStatus(503);

    expect(array_map(fn (object $p): string => $p->status, pl_payments($linkId)))->toBe(['canceled'])
        ->and(pl_link_row($linkId)->current_payment_id)->toBeNull();

    $this->gateway->failMerchantCheckout = false;
    $this->post('/m/pay/'.$token)->assertStatus(303);
    expect($this->gateway->sequence)->toBe(['checkout', 'checkout']);
});

it('lejárt, visszavont vagy kifizetett linken nincs új megnyitás — lejárt/kifizetett 410, a visszavont 404 mint az ismeretlen', function (string $state) {
    [$linkId, $token] = pl_link();

    match ($state) {
        'expired' => $this->travel(8)->days(),
        'revoked' => pl_as_tenant(fn () => DB::table('merchant_payment_links')->where('id', $linkId)->update(['status' => 'revoked'])),
        'paid' => pl_pay($linkId, $token),
    };
    $before = count(pl_payments($linkId));

    // ADR 0007: a revoked token answers as an unknown one (404); an expired
    // or used one 410, with its friendly page (review SHOULD 7).
    $code = $state === 'revoked' ? 404 : 410;
    $this->get('/m/pay/'.$token)->assertStatus($code)->assertSee('data-state="'.($state === 'revoked' ? 'not_found' : $state).'"', false);
    $this->post('/m/pay/'.$token)->assertStatus($code);

    expect(count(pl_payments($linkId)))->toBe($before)
        ->and($this->gateway->sequence)->toBe([]);
})->with(['expired', 'revoked', 'paid']);

it('az első sikeres fizetés elhasználja a linket', function () {
    [$linkId, $token] = pl_link();
    $this->post('/m/pay/'.$token)->assertStatus(303);
    [$payment] = pl_payments($linkId);
    $this->gateway->onMerchantCheckoutRead = fn () => pl_paid($payment);

    pl_settle($payment);

    $link = pl_link_row($linkId);
    expect($link->status)->toBe('paid')
        ->and($link->merchant_payment_id)->toBe($payment->id)
        ->and($link->paid_at)->not->toBeNull()
        ->and($this->gateway->merchantRefunds)->toBe([]);
});

it('a második sikeres fizetés automatikusan visszatérül — egyszer, akárhányszor jön az esemény', function () {
    [$linkId, $token] = pl_link();
    $this->post('/m/pay/'.$token)->assertStatus(303);
    // The race: the old session was paid just as the new one opened.
    $this->gateway->onMerchantCheckoutExpire = fn () => MerchantCheckoutState::Expired;
    $this->post('/m/pay/'.$token)->assertStatus(303);
    [$first, $second] = pl_payments($linkId);

    $this->gateway->onMerchantCheckoutRead = fn (string $account, string $reference) => pl_paid($reference === $first->checkout_reference ? $first : $second);

    pl_settle($first);
    pl_settle($second);
    pl_settle($second);

    expect(pl_link_row($linkId)->merchant_payment_id)->toBe($first->id)
        ->and(count($this->gateway->merchantRefunds))->toBe(1)
        ->and($this->gateway->merchantRefunds[0]->amount->amountMinor)->toBe(12000);

    $refund = pl_as_tenant(fn () => DB::table('merchant_refunds')->first());
    expect($refund->merchant_payment_id)->toBe($second->id)
        ->and($refund->reason)->toBe('duplicate');
});

function pl_mandate_link(string $text, ?int $perDay = null): array
{
    return pl_link([
        'save_payment_method_for' => 'off_session',
        'mandate' => [
            'text_version' => 'salon-2026-12',
            'text' => $text,
            'purposes' => ['balance', 'pass'],
            'max_amount' => ['amount_minor' => 50000, 'currency' => 'HUF'],
        ] + ($perDay === null ? [] : ['max_charges_per_day' => $perDay]),
    ]);
}

/** The checkout requests the gateway receives, in order, as `$this->requests`. */
function pl_record_checkouts(): void
{
    $requests = new ArrayObject;
    test()->gateway->onMerchantCheckout = function (MerchantCheckoutRequest $request) use ($requests) {
        $requests[] = $request;

        return test()->null->createMerchantCheckout($request);
    };
    test()->requests = $requests;
}

function pl_card(): ConfirmedSetup
{
    return new ConfirmedSetup('seti_x', true, true, 'cus_merchant_guest', 'pm_saved_1', 'visa', '4242', null, null, 12, 2030);
}

it('review B1 (a): rövid mandátum — a teljes szöveg a Checkout gombja mellett is ott van, és visszhanggal rögzül', function () {
    [$linkId, $token] = pl_mandate_link(PL_MANDATE);
    pl_record_checkouts();

    $html = (string) $this->get('/m/pay/'.$token)->assertOk()->getContent();
    expect($html)->toContain(PL_MANDATE)->and($html)->toContain('name="accept_mandate"');

    $this->post('/m/pay/'.$token, ['accept_mandate' => '1'])->assertStatus(303);
    [$payment] = pl_payments($linkId);

    expect($this->requests[0]->saveCard)->toBeTrue()
        ->and($this->requests[0]->mandateText)->toBe(PL_MANDATE)
        ->and($payment->mandate_accepted_at)->not->toBeNull();

    $this->gateway->onMerchantCheckoutRead = fn () => pl_paid($payment, pl_card(), PL_MANDATE);
    pl_settle($payment);

    $mandate = pl_as_tenant(fn () => DB::table('merchant_mandates')->first());
    expect($mandate)->not->toBeNull()
        ->and($mandate->text)->toBe(PL_MANDATE)
        ->and($mandate->accepted_country)->toBeNull()
        ->and(Carbon::parse($mandate->accepted_at)->equalTo(Carbon::parse($payment->mandate_accepted_at)))->toBeTrue();
});

it('review B1 (b): hosszú mandátum — a Checkout egy verziózott, a merchantot nevező mondatot mutat, és azt kell visszhangoznia', function () {
    $long = PL_MANDATE.str_repeat(' Részletes feltételek.', 80);
    [$linkId, $token] = pl_mandate_link($long);
    pl_record_checkouts();

    expect((string) $this->get('/m/pay/'.$token, ['Accept-Language' => 'hu'])->getContent())->toContain(PL_MANDATE);

    $this->post('/m/pay/'.$token, ['accept_mandate' => '1'], ['Accept-Language' => 'hu'])->assertStatus(303);
    [$payment] = pl_payments($linkId);
    $sentence = $this->requests[0]->mandateText;

    expect($sentence)->toContain('Anna Szalon')
        ->and($sentence)->toContain('salon-2026-12')
        // Re-review 2: what the guest agrees to, readable from the hosted page
        // alone — the purposes and the cap, in the page's language.
        ->and($sentence)->toContain('Hátralék')
        ->and($sentence)->toContain('Bérlet')
        ->and($sentence)->toContain(MoneyDisplay::format(Money::of(50000, app(Currencies::class)->get('HUF')), 'hu'))
        ->and(mb_strlen((string) $sentence))->toBeLessThanOrEqual(1200)
        ->and($payment->mandate_checkout_text)->toBe($sentence);

    $this->gateway->onMerchantCheckoutRead = fn () => pl_paid($payment, pl_card(), $sentence);
    pl_settle($payment);

    $mandate = pl_as_tenant(fn () => DB::table('merchant_mandates')->first());
    // The mandate is the full text the guest accepted, not the sentence.
    expect($mandate->text)->toBe($long);
});

it('#161: a link napi korlátja az oldalon és a Checkout mondatában is ott van, és a rögzített mandátumra száll', function () {
    $long = PL_MANDATE.str_repeat(' Részletes feltételek.', 80);
    [$linkId, $token] = pl_mandate_link($long, 2);
    pl_record_checkouts();

    expect(pl_link_row($linkId)->mandate_max_charges_per_day)->toBe(2)
        ->and((string) $this->get('/m/pay/'.$token, ['Accept-Language' => 'hu'])->getContent())->toContain('Naponta legfeljebb 2 terhelés.');

    $this->post('/m/pay/'.$token, ['accept_mandate' => '1'], ['Accept-Language' => 'hu'])->assertStatus(303);
    [$payment] = pl_payments($linkId);
    $sentence = (string) $this->requests[0]->mandateText;

    expect($sentence)->toContain('naponta legfeljebb 2 terhelés')
        ->and($payment->mandate_max_charges_per_day)->toBe(2);

    $this->gateway->onMerchantCheckoutRead = fn () => pl_paid($payment, pl_card(), $sentence);
    pl_settle($payment);

    expect(pl_as_tenant(fn () => DB::table('merchant_mandates')->value('max_charges_per_day')))->toBe(2);
});

it('#161: a Checkout mondata minden termék-nyelven elfér az 1200 karakterben, a legnagyobb korláttal is', function (string $locale) {
    $long = PL_MANDATE.str_repeat(' Részletes feltételek.', 80);
    [, $token] = pl_mandate_link($long, 10);
    pl_record_checkouts();

    $this->post('/m/pay/'.$token, ['accept_mandate' => '1'], ['Accept-Language' => $locale])->assertStatus(303);

    expect((string) $this->requests[0]->mandateText)->toContain('10')
        ->and(mb_strlen((string) $this->requests[0]->mandateText))->toBeLessThanOrEqual(1200);
})->with(['en', 'hu', 'de', 'fr', 'it', 'es', 'ru']);

it('review B1: az oldalon elfogadott mandátum visszhang nélkül vagy más szöveggel NEM rögzít kártyát', function (?string $echo, bool $long) {
    $text = $long ? PL_MANDATE.str_repeat(' Részletes feltételek.', 80) : PL_MANDATE;
    [$linkId, $token] = pl_mandate_link($text);

    $this->post('/m/pay/'.$token, ['accept_mandate' => '1'])->assertStatus(303);
    [$payment] = pl_payments($linkId);

    $this->gateway->onMerchantCheckoutRead = fn () => pl_paid($payment, pl_card(), $echo);
    pl_settle($payment);

    expect(pl_as_tenant(fn () => [DB::table('merchant_mandates')->count(), DB::table('merchant_payment_methods')->count()]))->toBe([0, 0])
        ->and(pl_as_tenant(fn () => DB::table('merchant_payments')->where('id', $payment->id)->value('status')))->toBe('succeeded');
})->with([
    'rövid, visszhang nélkül' => [null, false],
    'hosszú, visszhang nélkül' => [null, true],
    'hosszú, más szöveggel' => ['Valami más.', true],
]);

it('review B1 (c): a mandátumos megnyitás /r linkje egyszer használható; a mandátum nélkülié nem', function () {
    [, $token] = pl_mandate_link(PL_MANDATE);
    $redirect = (string) $this->post('/m/pay/'.$token, ['accept_mandate' => '1'])->headers->get('Location');
    $path = (string) parse_url($redirect, PHP_URL_PATH);

    $this->get($path)->assertStatus(302);
    $this->get($path)->assertStatus(404);

    [, $plain] = pl_link();
    $plainPath = (string) parse_url((string) $this->post('/m/pay/'.$plain)->headers->get('Location'), PHP_URL_PATH);
    $this->get($plainPath)->assertStatus(302);
    $this->get($plainPath)->assertStatus(302);
});

it('mandátumos link: elfogadás nélkül a vendég fizethet, de kártya nem mentődik', function () {
    [$linkId, $token] = pl_link([
        'save_payment_method_for' => 'off_session',
        'mandate' => [
            'text_version' => 'salon-2026-12', 'text' => PL_MANDATE, 'purposes' => ['balance'],
            'max_amount' => ['amount_minor' => 50000, 'currency' => 'HUF'],
        ],
    ]);

    $this->post('/m/pay/'.$token)->assertStatus(303);
    [$payment] = pl_payments($linkId);

    expect($payment->save_for)->toBeNull()
        ->and($payment->mandate_accepted_at)->toBeNull()
        ->and($payment->mandate_text)->toBeNull();
});

it('a visszavonás lejáratja az élő Checkoutot is; idegen link 404', function () {
    [$linkId, $token] = pl_link();
    $this->post('/m/pay/'.$token)->assertStatus(303);
    [$payment] = pl_payments($linkId);

    $this->withHeaders(pl_headers() + ['Idempotency-Key' => 'rv-1'])->postJson("/v1/merchant-payment-links/{$linkId}/revoke")
        ->assertOk()->assertJsonPath('data.status', 'revoked')->assertJsonPath('data.url', null);

    expect($this->gateway->expiredCheckouts)->toBe([$payment->checkout_reference]);

    $this->withHeaders(pl_headers('other') + ['Idempotency-Key' => 'rv-2'])->postJson("/v1/merchant-payment-links/{$linkId}/revoke")
        ->assertStatus(404)->assertJsonPath('type', 'https://ventpay.app/problems/merchant-payment-link-not-found');
});

it('kifizetett linket nem lehet visszavonni (409)', function () {
    [$linkId, $token] = pl_link();
    pl_pay($linkId, $token);

    $this->withHeaders(pl_headers() + ['Idempotency-Key' => 'rv-3'])->postJson("/v1/merchant-payment-links/{$linkId}/revoke")
        ->assertStatus(409)->assertJsonPath('type', 'https://ventpay.app/problems/merchant-payment-link-not-open');
});

it('mind a hét nyelv fordítása ugyanazokat a kulcsokat hordozza', function () {
    $keys = function (array $tree, string $prefix = '') use (&$keys): array {
        $out = [];
        foreach ($tree as $key => $value) {
            $out = [...$out, ...(is_array($value) ? $keys($value, $prefix.$key.'.') : [$prefix.$key])];
        }
        sort($out);

        return $out;
    };
    $english = $keys(require lang_path('en/pay.php'));

    foreach ((array) config('ventpay.locales.supported') as $locale) {
        expect($keys(require lang_path("{$locale}/pay.php")))->toBe($english);
    }
});

it('review SHOULD 1: a válasz nélkül maradt lejáratás után a következő kísérlet ÚJ kulccsal kérdez — a tárolt hiba nem ragasztja be a linket', function () {
    [$linkId, $token] = pl_link();
    $this->post('/m/pay/'.$token)->assertStatus(303);
    [$first] = pl_payments($linkId);

    $this->gateway->onMerchantCheckoutExpire = fn () => throw GatewayCallFailed::because('expire a merchant checkout', GatewayFailure::TemporarilyUnavailable);
    $this->post('/m/pay/'.$token)->assertStatus(503);

    $this->gateway->onMerchantCheckoutExpire = null;
    $this->post('/m/pay/'.$token)->assertStatus(303);

    $keys = array_values(array_filter($this->gateway->connectKeys, fn (string $k) => str_contains($k, 'checkout-expire')));
    expect($keys)->toHaveCount(2)
        ->and($keys[0])->not->toBe($keys[1])
        ->and($keys[0])->toStartWith("merchant-payment:{$first->id}:checkout-expire:")
        ->and(count(pl_payments($linkId)))->toBe(2);
});

it('review SHOULD 2: egy link legfeljebb a beállított számú Checkoutot nyitja', function () {
    config()->set('ventpay.connect.payment_link_max_openings', 2);
    [$linkId, $token] = pl_link();

    $this->post('/m/pay/'.$token)->assertStatus(303);
    $this->post('/m/pay/'.$token)->assertStatus(303);
    // Re-review NIT: final for this link — its own 410 page, not the
    // transient "try again" one.
    $this->post('/m/pay/'.$token)->assertStatus(410)->assertSee('data-state="exhausted"', false);

    expect(count(pl_payments($linkId)))->toBe(2)
        ->and((int) pl_link_row($linkId)->openings)->toBe(2);
});

it('review SHOULD 2: a token-oldal tokenenként fojtott, és címenként — a kulcs HMAC, nyers IP nincs benne', function () {
    config()->set('ventpay.connect.payment_link_rate_limit_per_minute', 3);
    [, $token] = pl_link();
    [, $other] = pl_link();

    foreach (range(1, 3) as $_) {
        $this->get('/m/pay/'.$token)->assertOk();
    }
    $this->get('/m/pay/'.$token)->assertStatus(429);
    $this->get('/m/pay/'.$other)->assertOk();

    $request = Request::create('/m/pay/'.$token, 'GET', server: ['REMOTE_ADDR' => '203.0.113.7']);
    $request->setRouteResolver(fn () => app('router')->getRoutes()->match($request));
    $limits = RateLimiter::limiter('ventpay-pay-link')($request);
    $keys = array_map(fn ($limit) => $limit->key, is_array($limits) ? $limits : [$limits]);

    $secret = hash_hmac('sha256', 'pay-link-throttle', (string) config('app.key'));
    expect($keys)->toContain('pay-link:'.hash_hmac('sha256', $token, $secret))
        ->and(implode(' ', $keys))->not->toContain('203.0.113.7')
        ->and(implode(' ', $keys))->not->toContain($token);
});

it('review SHOULD 3: a Checkout lejárata max(most+30 perc, min(most+24 óra, a link lejárata))', function (int $linkMinutes, int $expectMinutes) {
    $this->freezeSecond();
    [, $token] = pl_link(['expires_at' => Carbon::now()->addMinutes($linkMinutes)->toIso8601String()]);
    pl_record_checkouts();

    $this->post('/m/pay/'.$token)->assertStatus(303);

    expect($this->requests[0]->expiresAt?->getTimestamp())->toBe(Carbon::now()->addMinutes($expectMinutes)->getTimestamp());
})->with([
    // Re-review 3: a margin over the provider's 30-minute floor.
    'a link 11 perc múlva jár le → 32 perc' => [11, 32],
    'a link 2 óra múlva jár le → 2 óra' => [120, 120],
    'a link 3 nap múlva jár le → 24 óra' => [3 * 24 * 60, 24 * 60],
]);

it('review SHOULD 3: lejárt linket, aminek még él a Checkoutja, a visszavonás lezárja (nem 409)', function () {
    [$linkId, $token] = pl_link();
    $this->post('/m/pay/'.$token)->assertStatus(303);
    [$payment] = pl_payments($linkId);
    $this->travel(8)->days();

    $this->withHeaders(pl_headers() + ['Idempotency-Key' => 'rv-exp'])->postJson("/v1/merchant-payment-links/{$linkId}/revoke")
        ->assertOk()->assertJsonPath('data.status', 'revoked');

    expect($this->gateway->expiredCheckouts)->toBe([$payment->checkout_reference]);
});

it('review NIT: feldolgozás alatt álló fizetésű link visszavonása nem mondja, hogy kifizetett', function () {
    [$linkId, $token] = pl_link();
    $this->post('/m/pay/'.$token)->assertStatus(303);
    $this->gateway->onMerchantCheckoutExpire = fn () => MerchantCheckoutState::Processing;

    $this->withHeaders(pl_headers() + ['Idempotency-Key' => 'rv-pr'])->postJson("/v1/merchant-payment-links/{$linkId}/revoke")
        ->assertStatus(409)->assertJsonPath('type', 'https://ventpay.app/problems/merchant-payment-link-not-open')
        ->assertJsonMissing(['detail' => 'The payment link is paid.']);

    expect(pl_link_row($linkId)->status)->toBe('open');
});

it('review SHOULD 4: ugyanaz az Idempotency-Key más törzzsel 422 idempotency-key-reused', function (array $change) {
    pl_create(pl_body($this->merchant), key: 'pl-same')->assertCreated();

    pl_create(array_replace_recursive(pl_body($this->merchant), $change), key: 'pl-same')
        ->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/idempotency-key-reused');

    pl_create(pl_body($this->merchant), key: 'pl-same')->assertSuccessful()->assertJsonPath('data.url', null);
})->with([
    'összeg' => [['amount' => ['amount_minor' => 9999]]],
    'cél' => [['purpose' => 'balance']],
    'ügyfél' => [['customer_ref' => 'vemoa:guest-other']],
]);

it('review NIT: idegen előtagú customer_ref a keresés ELŐTT elutasítva — létezés nem szivárog', function () {
    pl_create(pl_body($this->merchant), 'other')->assertStatus(404);
    $queries = [];
    DB::listen(function ($q) use (&$queries) {
        $queries[] = $q->sql;
    });

    pl_create(pl_body($this->merchant, ['customer_ref' => 'other:guest-1']))
        ->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/external-ref-prefix-mismatch');

    expect(array_filter($queries, fn (string $sql) => str_contains($sql, 'from "customers"')))->toBe([]);
});

it('review SHOULD 10: ha a második fizetés már nem téríthető vissza (vitatott), az esemény rendeződik egy kritikus naplóval', function () {
    [$linkId, $token] = pl_link();
    $this->post('/m/pay/'.$token)->assertStatus(303);
    $this->gateway->onMerchantCheckoutExpire = fn () => MerchantCheckoutState::Expired;
    $this->post('/m/pay/'.$token)->assertStatus(303);
    [$first, $second] = pl_payments($linkId);
    $this->gateway->onMerchantCheckoutRead = fn (string $account, string $reference) => pl_paid($reference === $first->checkout_reference ? $first : $second);

    $real = app(MerchantRefunds::class);
    app()->instance(MerchantRefunds::class, new class($real) implements MerchantRefunds
    {
        public function __construct(private readonly MerchantRefunds $inner) {}

        public function refund(string $paymentId, ?Money $amount, ?MerchantRefundReason $reason, ?string $requestKey = null): MerchantRefundView
        {
            throw MerchantPaymentNotRefundable::in(MerchantPaymentStatus::Succeeded);
        }

        public function syncRefund(string $provider, string $accountReference, string $refundReference, bool $livemode): CheckoutSettlement
        {
            return $this->inner->syncRefund($provider, $accountReference, $refundReference, $livemode);
        }

        public function syncChargeRefunds(string $provider, string $accountReference, string $chargeReference, bool $livemode): CheckoutSettlement
        {
            return $this->inner->syncChargeRefunds($provider, $accountReference, $chargeReference, $livemode);
        }

        public function sweep(): array
        {
            return $this->inner->sweep();
        }

        public function reconcile(DateTimeInterface $since): array
        {
            return $this->inner->reconcile($since);
        }
    });
    // Built anew, with the refusing refunds.
    app()->forgetInstance(MerchantCheckouts::class);
    Log::spy();

    pl_settle($first);
    pl_settle($second);

    expect(pl_link_row($linkId)->merchant_payment_id)->toBe($first->id)
        ->and(pl_as_tenant(fn () => DB::table('merchant_payments')->where('id', $second->id)->value('status')))->toBe('succeeded')
        ->and($this->gateway->merchantRefunds)->toBe([]);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $message, array $context) => ($context['merchant_payment_id'] ?? null) === $second->id)->once();
});

it('review SHOULD 11: az ügyfél elfelejtése a linkjei szabad szövegét (leírás, external_ref) is üríti', function () {
    [$linkId] = pl_link();
    [$otherLink] = pl_link(['customer_ref' => 'vemoa:guest_2']);
    $customer = pl_link_row($linkId)->customer_id;

    pl_as_tenant(fn () => app(ForgetCustomer::class)->handle($customer));

    $forgotten = pl_link_row($linkId);
    expect([$forgotten->description, $forgotten->external_ref])->toBe([null, null])
        ->and(pl_link_row($otherLink)->description)->toBe('Foglaló — hajvágás');
});

it('re-review 5: az elfelejtés a linkről másolt fizetés-leírást is üríti', function () {
    [$linkId, $token] = pl_link();
    $this->post('/m/pay/'.$token)->assertStatus(303);
    [$payment] = pl_payments($linkId);
    // A hosted-page payment keeps no copy of the text today; should one be
    // written there (as an off-session charge's is), the forget erases it.
    pl_as_tenant(fn () => DB::table('merchant_payments')->where('id', $payment->id)->update(['description' => 'Foglaló — hajvágás']));

    $customer = pl_link_row($linkId)->customer_id;
    pl_as_tenant(fn () => app(ForgetCustomer::class)->handle($customer));

    expect(pl_as_tenant(fn () => DB::table('merchant_payments')->where('id', $payment->id)->value('description')))->toBeNull();
});

it('re-review 1: nem kanonikus alakú token-útvonal (százalék-kódolt) 404 — a napló-redakció csak a kanonikusat ismeri', function () {
    [, $token] = pl_link();
    $encoded = '%'.strtoupper(bin2hex($token[0])).substr($token, 1);

    $this->get('/m/pay/'.$encoded)->assertNotFound();
    $this->post('/m/pay/'.$encoded)->assertNotFound();
    $this->get('/m/pay/'.$token)->assertOk();
});

it('re-review 1: a /r átirányító is csak a kanonikus alakra válaszol', function () {
    [, $token] = pl_link();
    $path = (string) parse_url((string) $this->post('/m/pay/'.$token)->headers->get('Location'), PHP_URL_PATH);
    $rToken = substr($path, 3);

    $this->get('/r/%'.strtoupper(bin2hex($rToken[0])).substr($rToken, 1))->assertNotFound();
    $this->get($path)->assertStatus(302);
});

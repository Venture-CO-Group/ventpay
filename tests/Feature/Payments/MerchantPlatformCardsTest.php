<?php

declare(strict_types=1);

use App\Modules\Customers\Application\ForgetCustomer;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\MerchantCharges;
use App\Modules\Payments\Domain\Contracts\MerchantPaymentMethods;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountState;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountUnreachable;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\GatewayRequestNotSent;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutRequest;
use App\Modules\Payments\Domain\Gateway\MerchantIntentReadback;
use App\Modules\Payments\Domain\Gateway\MerchantIntentState;
use App\Modules\Payments\Domain\MerchantPayment\CheckoutSettlement;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedGateway;

require_once __DIR__.'/../../Support/platform_cards.php';

uses(RefreshesSchema::class);

/*
 * Connect V6b (ADR 0012 14. (a), HUMAN-QUEUE #169 — owner decision (b), 2026-12-13):
 * a guest's platform-level saved card is CLONED onto the merchant's account and
 * ATTACHED to the guest's customer there — but only after the guest accepted
 * the merchant-addressed mandate on ventPay's own page (`/m/pay/{token}`), and
 * only the guest's OWN cards are offered. A refused or unanswered clone leaves
 * no partial state; the mandate's caps (#161/#168) hold for the clone like for
 * any saved card; revoking the mandate and offboarding the merchant detach it.
 */

const PC_SCOPES = 'merchants.read merchants.write merchant_payments.read merchant_payments.write merchant_refunds.write';
const PC_TEXT = 'A szalon a foglalás maradékát és a lemondási díjat erről a kártyáról terhelheti, legfeljebb a megadott összegig.';

beforeEach(function () {
    Http::preventStrayRequests();
    $this->withoutVite();
    config()->set('ventpay.payments.driver', 'null');
    // The return addresses a payment keeps are https (a stored constraint); production's APP_URL is.
    config()->set('app.url', 'https://pay.ventureco.app');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'pc-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $scopes = explode(' ', PC_SCOPES);
    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => $scopes, 'customer_ref_prefix' => 'vemoa']);
    $this->context->forget();

    $this->null = app(NullGateway::class);
    $this->gateway = new ScriptedGateway($this->null);
    app()->instance(NullGateway::class, $this->gateway);

    $this->merchant = pc_merchant();
    $this->guestCard = pc_platform_card('vemoa:guest_1');
});

function pc_headers(): array
{
    return ['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'vemoa', 'tenant_id' => test()->tenant->id, 'scope' => PC_SCOPES,
    ])), 'Accept' => 'application/json'];
}

function pc_merchant(string $ref = 'vemoa:salon_1'): string
{
    $id = (string) test()->withHeaders(pc_headers() + ['Idempotency-Key' => 'm-'.Str::random(12)])
        ->postJson('/v1/merchants', [
            'external_ref' => $ref, 'legal_form' => 'company', 'legal_name' => 'Szalon Kft.',
            'display_name' => 'Anna Szalon', 'email' => 'salon@example.test', 'business_category' => 'hair_salon',
            'country' => 'HU', 'currency' => 'HUF',
        ])->assertCreated()->json('data.id');

    pc_as_tenant(fn () => DB::table('merchants')->where('id', $id)->update(['status' => 'active', 'charges_enabled' => true]));

    return $id;
}

/** @return array{0: string, 1: string} the link id and its token */
function pc_link(array $overrides = [], bool $offer = true, int $perDay = 1): array
{
    $body = $overrides + [
        'merchant' => test()->merchant,
        'customer_ref' => 'vemoa:guest_1',
        'amount' => ['amount_minor' => 12000, 'currency' => 'HUF'],
        'purpose' => 'deposit',
        'description' => 'Foglaló — hajvágás',
        'metadata' => ['external_ref' => 'booking_1'],
        'save_payment_method_for' => 'off_session',
        'mandate' => [
            'text_version' => 'salon-2026-12', 'text' => PC_TEXT, 'purposes' => ['balance', 'pass'],
            'max_amount' => ['amount_minor' => 50000, 'currency' => 'HUF'], 'max_charges_per_day' => $perDay,
        ],
    ] + ($offer ? ['offer_saved_cards' => true] : []);

    $response = test()->withHeaders(pc_headers() + ['Idempotency-Key' => 'pl-'.Str::random(12)])
        ->postJson('/v1/merchant-payment-links', array_filter($body, fn ($v) => $v !== null))->assertCreated();
    $url = (string) $response->json('data.url');

    return [(string) $response->json('data.id'), substr($url, strrpos($url, '/') + 1)];
}

/** What the page puts in the form: the mandate digest and a fresh attempt. */
function pc_form(string $token, string $card, array $over = []): array
{
    $html = (string) test()->get('/m/pay/'.$token)->assertOk()->getContent();
    preg_match('/name="mandate_digest" value="([0-9a-f]{64})"/', $html, $digest);
    preg_match('/name="attempt" value="([0-9a-f-]{36})"/', $html, $attempt);

    return $over + [
        'payment_method' => $card, 'accept_mandate' => '1',
        'mandate_digest' => $digest[1] ?? '', 'attempt' => $attempt[1] ?? (string) Str::uuid(),
    ];
}

function pc_pay(string $token, array $form)
{
    return test()->post('/m/pay/'.$token.'/card', $form);
}

/** @return list<object> */
function pc_rows(string $table): array
{
    return pc_as_tenant(fn () => DB::table($table)->orderBy('created_at')->orderBy('id')->get()->all());
}

function pc_calls(): int
{
    return count(test()->gateway->cardSequence);
}

it('az oldal csak a vendég SAJÁT, mandátummal mentett kártyáit listázza — márka, utolsó négy számjegy, lejárat', function () {
    pc_platform_card('vemoa:guest_2', ['last_four' => '1111']);            // másik vendég
    pc_platform_card('vemoa:guest_1', ['last_four' => '2222', 'detached_at' => now(), 'detached_reason' => 'replaced']);  // leválasztott
    pc_platform_card('vemoa:guest_1', ['last_four' => '3333', 'provider' => 'elavon']);  // másik szolgáltató
    pc_platform_card('vemoa:guest_1', ['last_four' => '4444'], mandate: false);          // nem mentett (mandátum nélkül)
    [, $token] = pc_link();

    $html = (string) $this->get('/m/pay/'.$token)->assertOk()->getContent();

    expect($html)->toContain('4242')->and($html)->toContain('12/2030')->and($html)->toContain('name="payment_method"')
        ->and($html)->toContain('value="'.$this->guestCard.'"')
        ->and($html)->not->toContain('1111')->and($html)->not->toContain('2222')
        ->and($html)->not->toContain('3333')->and($html)->not->toContain('4444')
        // Se szolgáltatói token, se vendégnév: a link továbbítható.
        ->and($html)->not->toContain('null_ppm_')->and($html)->not->toContain('vemoa:guest_1');
});

it('a kártyaválasztó csak ott jelenik meg, ahol a fogyasztó kérte, és mandátum is tartozik hozzá', function () {
    [, $without] = pc_link(offer: false);
    [, $noMandate] = pc_link(['save_payment_method_for' => 'none', 'mandate' => null], offer: false);

    expect((string) $this->get('/m/pay/'.$without)->getContent())->not->toContain('name="payment_method"')
        ->and((string) $this->get('/m/pay/'.$noMandate)->getContent())->not->toContain('name="payment_method"');

    // Mandátum nélkül a kártyaválasztás kérése 422 a létrehozáskor.
    test()->withHeaders(pc_headers() + ['Idempotency-Key' => 'x-'.Str::random(8)])
        ->postJson('/v1/merchant-payment-links', [
            'merchant' => $this->merchant, 'customer_ref' => 'vemoa:guest_1', 'amount' => ['amount_minor' => 1000, 'currency' => 'HUF'],
            'purpose' => 'deposit', 'offer_saved_cards' => true,
        ])->assertUnprocessable();

    // A választó nélküli linken a kártyás POST semmit nem indít.
    $form = pc_form($without, $this->guestCard, ['mandate_digest' => str_repeat('a', 64)]);
    pc_pay($without, $form)->assertStatus(422);
    expect(pc_calls())->toBe(0)->and(pc_rows('merchant_mandates'))->toBe([]);
});

it('hozzájárulás után: kliens, klón, csatolás, terhelés — ebben a sorrendben, a mandátum és a kártya rögzül, a link kifizetett', function () {
    [$linkId, $token] = pc_link();

    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303)->assertRedirect('/m/pay/done');

    expect($this->gateway->cardSequence)->toBe(['customer', 'clone', 'charge'])->and($this->gateway->attaches)->toBe([]);

    $clone = $this->gateway->clones[0];
    $platformToken = pc_as_tenant(fn () => DB::table('payment_methods')->where('id', $this->guestCard)->value('gateway_token'));
    $platformCustomer = pc_as_tenant(fn () => DB::table('gateway_customers')->value('gateway_reference'));
    expect($clone->platformPaymentMethodReference)->toBe($platformToken)
        ->and($clone->platformCustomerReference)->toBe($platformCustomer)
        ->and($clone->idempotencyKey)->toStartWith('merchant-pm-clone:');

    [$mandate] = pc_rows('merchant_mandates');
    [$method] = pc_rows('merchant_payment_methods');
    [$payment] = pc_rows('merchant_payments');
    [$link] = pc_rows('merchant_payment_links');

    expect($mandate->merchant_id)->toBe($this->merchant)
        ->and($mandate->text)->toBe(PC_TEXT)->and($mandate->text_version)->toBe('salon-2026-12')
        ->and($mandate->accepted_country)->toBeNull()
        ->and($mandate->max_amount_minor)->toBe(50000)->and($mandate->max_charges_per_day)->toBe(1)
        ->and($mandate->revoked_at)->toBeNull()
        ->and($method->scope)->toBe('platform')->and($method->mandate_id)->toBe($mandate->id)
        ->and($method->brand)->toBe('visa')->and($method->last4)->toBe('4242')
        ->and($method->cloned_from_payment_method_id)->toBe($this->guestCard)
        ->and($method->provider_attached_at)->not->toBeNull()->and($method->detached_at)->toBeNull()
        ->and($method->provider_reference)->toStartWith('null_mpm_')->and($mandate->pending_since)->toBeNull()
        ->and($payment->status)->toBe('succeeded')->and($payment->payment_link_id)->toBe($linkId)
        ->and($payment->payment_method_id)->toBe($method->id)->and($payment->guest_present)->toBeTrue()
        ->and($link->status)->toBe('paid')->and($link->merchant_payment_id)->toBe($payment->id)
        ->and($this->gateway->connectKeys)->toContain("merchant-payment:{$payment->id}:charge");

    // A /v1 igazat mond: a vendég ott volt, ez nem off-session fizetés.
    $this->withHeaders(pc_headers())->getJson('/v1/merchant-payments/'.$payment->id)->assertOk()
        ->assertJsonPath('data.off_session', false)->assertJsonPath('data.status', 'succeeded');
});

it('az audit rögzíti a klónozást és a mandátumot — szolgáltatói azonosító nélkül', function () {
    [, $token] = pc_link();
    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303);

    $audits = pc_as_tenant(fn () => DB::table('audit_logs')->whereIn('action', ['merchant_payment_method.cloned', 'merchant_mandate.recorded'])->get());

    expect($audits->pluck('action')->all())->toContain('merchant_payment_method.cloned', 'merchant_mandate.recorded');

    foreach ($audits as $audit) {
        expect((string) $audit->changes)->not->toContain('null_')->and((string) $audit->changes)->not->toContain('4242');
    }
});

it('hozzájárulás nélkül nincs semmi: se szolgáltatói hívás, se sor', function () {
    [, $token] = pc_link();

    pc_pay($token, pc_form($token, $this->guestCard, ['accept_mandate' => '0']))->assertStatus(422);
    $form = pc_form($token, $this->guestCard);
    unset($form['accept_mandate']);
    pc_pay($token, $form)->assertStatus(422);

    expect(pc_calls())->toBe(0)
        ->and(pc_rows('merchant_mandates'))->toBe([])->and(pc_rows('merchant_payment_methods'))->toBe([])->and(pc_rows('merchant_payments'))->toBe([]);
});

it('a megjelenített szöveg lenyomata nélkül, vagy másikkal nincs mandátum', function () {
    [, $token] = pc_link();

    pc_pay($token, pc_form($token, $this->guestCard, ['mandate_digest' => hash('sha256', 'egy másik szöveg')]))->assertStatus(422);
    pc_pay($token, pc_form($token, $this->guestCard, ['mandate_digest' => '']))->assertStatus(422);

    expect(pc_calls())->toBe(0)->and(pc_rows('merchant_mandates'))->toBe([]);
});

it('másik vendég, leválasztott, mandátum nélküli vagy nem létező kártya egyformán elutasított — klónozás nélkül', function () {
    [, $token] = pc_link();
    $other = pc_platform_card('vemoa:guest_2');
    $detached = pc_platform_card('vemoa:guest_1', ['detached_at' => now(), 'detached_reason' => 'replaced']);
    $unsaved = pc_platform_card('vemoa:guest_1', [], mandate: false);

    foreach ([$other, $detached, $unsaved, (string) Str::uuid(), 'nem-uuid'] as $card) {
        pc_pay($token, pc_form($token, $card))->assertStatus(422);
    }

    expect(pc_calls())->toBe(0)->and(pc_rows('merchant_payment_methods'))->toBe([])->and(pc_rows('merchant_mandates'))->toBe([]);
});

it('elutasított klón: nincs részleges állapot — se mandátum, se kártya, se fizetés, a link nyitva, és újra lehet próbálni', function () {
    [$linkId, $token] = pc_link();
    $this->gateway->onClone = fn () => throw GatewayCallFailed::because('clone a saved card', GatewayFailure::RequestRejected);

    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(422);

    expect($this->gateway->cardSequence)->toBe(['customer', 'clone'])
        ->and(pc_rows('merchant_mandates'))->toBe([])->and(pc_rows('merchant_payment_methods'))->toBe([])->and(pc_rows('merchant_payments'))->toBe([])
        ->and(pc_rows('merchant_payment_links')[0]->status)->toBe('open');

    $this->gateway->onClone = null;
    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303);
    expect(pc_rows('merchant_payments'))->toHaveCount(1)->and(pc_rows('merchant_payment_links')[0]->status)->toBe('paid');
});

it('válasz nélküli klón: 503, semmi sem íródik, és nincs csatolás vagy terhelés', function () {
    [, $token] = pc_link();
    $this->gateway->onClone = fn () => throw GatewayCallFailed::unanswered('clone a saved card');

    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(503);

    expect($this->gateway->cardSequence)->toBe(['customer', 'clone'])
        ->and(pc_rows('merchant_mandates'))->toBe([])->and(pc_rows('merchant_payment_methods'))->toBe([])->and(pc_rows('merchant_payments'))->toBe([]);
});

it('a vendég kliense a merchant fiókján egyszer jön létre, és a következő mentésnél újrahasznosul', function () {
    [, $token] = pc_link();
    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303);
    expect(pc_rows('merchant_customers'))->toHaveCount(1);

    // A fizetett link után egy új link, másik kártyával: nincs második kliens.
    $second = pc_platform_card('vemoa:guest_1', ['last_four' => '9999']);
    [, $again] = pc_link();
    pc_pay($again, pc_form($again, $second))->assertStatus(303);

    expect(pc_rows('merchant_customers'))->toHaveCount(1)
        ->and(array_count_values($this->gateway->cardSequence)['customer'])->toBe(1);
});

it('a mandátum függő és a kártya csatolatlan a terhelés pillanatában: a ventPay maga sosem csatol, a vendég-jelenlétes terhelés kéri a szolgáltatót — a mandátum csak a siker után lép életbe', function () {
    [, $token] = pc_link();
    $during = [];
    $this->gateway->onMerchantCharge = function ($request) use (&$during) {
        // Already inside the tenant's context: read directly (pc_rows would leave it).
        $during = ['mandate' => DB::table('merchant_mandates')->first(), 'method' => DB::table('merchant_payment_methods')->first()];

        return $this->null->chargeMerchantOffSession($request);
    };

    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303);

    $customer = pc_as_tenant(fn () => DB::table('merchant_customers')->value('provider_reference'));
    [$request] = $this->gateway->charges;

    expect($during['mandate']->pending_since)->not->toBeNull()->and($during['method']->provider_attached_at)->toBeNull()
        ->and($request->guestPresent)->toBeTrue()->and($request->customerReference)->toBe($customer)
        ->and($request->paymentMethodReference)->toBe(pc_rows('merchant_payment_methods')[0]->provider_reference)
        ->and($this->gateway->attaches)->toBe([])
        ->and(pc_rows('merchant_mandates')[0]->pending_since)->toBeNull()
        ->and(pc_rows('merchant_payment_methods')[0]->provider_attached_at)->not->toBeNull()
        ->and(pc_as_tenant(fn () => DB::table('audit_logs')->where('action', 'merchant_mandate.activated')->count()))->toBe(1);
});

it('az elutasított első terhelés: a fizetés bukott, a klón leválasztva (a saját kulcsával), a mandátum visszavont, a link nyitva és újra próbálható', function () {
    [, $token] = pc_link();
    $this->gateway->onMerchantCharge = fn ($request) => throw GatewayCallFailed::because('charge a saved card', GatewayFailure::Declined);

    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(422);

    [$method] = pc_rows('merchant_payment_methods');

    expect(pc_rows('merchant_payments')[0]->status)->toBe('failed')->and(pc_rows('merchant_payments')[0]->failure_code)->toBe('card_declined')
        ->and($method->detached_at)->not->toBeNull()->and($method->provider_attached_at)->toBeNull()
        ->and(pc_rows('merchant_mandates')[0]->revoked_at)->not->toBeNull()
        ->and($this->gateway->attaches)->toBe([])
        ->and($this->gateway->detached)->toHaveCount(1)
        ->and($this->gateway->detached[0][2])->toBe("merchant-payment-method:{$method->id}:detach")
        ->and(pc_rows('merchant_payment_links')[0]->status)->toBe('open')
        ->and(pc_as_tenant(fn () => DB::table('audit_logs')->where('action', 'merchant_payment_method.detached')->count()))->toBe(1);

    // A következő próbálkozás friss klónnal indul (a régi sor leválasztott).
    $this->gateway->onMerchantCharge = null;
    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303);
    expect(pc_rows('merchant_payment_links')[0]->status)->toBe('paid')
        ->and(collect(pc_rows('merchant_payment_methods'))->whereNull('detached_at')->count())->toBe(1);
});

it('a meg nem küldött (canceled) első terhelés is visszavonja a klónt és a mandátumot', function () {
    [, $token] = pc_link();
    $this->gateway->onMerchantCharge = fn ($request) => throw new GatewayRequestNotSent('nem ment ki');

    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(503);

    expect(pc_rows('merchant_payments')[0]->status)->toBe('canceled')
        ->and(pc_rows('merchant_payment_methods')[0]->detached_at)->not->toBeNull()
        ->and(pc_rows('merchant_mandates')[0]->revoked_at)->not->toBeNull();
});

it('válasz nélküli első terhelés: a mandátum függő marad (a kártya se listázott, se terhelhető), a söprögető megismétli, és a siker aktiválja', function () {
    [, $token] = pc_link();
    $this->gateway->onMerchantCharge = fn ($request) => throw GatewayCallFailed::unanswered('charge a saved card');

    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303);

    $method = pc_rows('merchant_payment_methods')[0];
    expect(pc_rows('merchant_payments')[0]->status)->toBe('processing')
        ->and(pc_rows('merchant_mandates')[0]->pending_since)->not->toBeNull()->and($method->detached_at)->toBeNull();
    $this->withHeaders(pc_headers())->getJson("/v1/merchants/{$this->merchant}/customers/{$method->customer_id}/payment-methods")->assertOk()->assertJsonCount(0, 'data');

    // A folyamatban lévő terhelést a pending-söprés nem vágja el.
    pc_as_tenant(fn () => DB::table('merchant_mandates')->update(['pending_since' => now()->subDay()]));
    pc_as_tenant(fn () => DB::table('merchant_payments')->update(['created_at' => now()->subMinutes(30)]));
    expect(pc_as_tenant(fn () => app(MerchantPaymentMethods::class)->sweepPending()))->toBe(0);

    $this->gateway->onMerchantCharge = null;
    $this->artisan('ventpay:sweep-merchant-payments')->run();

    expect(pc_rows('merchant_payments')[0]->status)->toBe('succeeded')
        ->and(pc_rows('merchant_mandates')[0]->pending_since)->toBeNull()
        ->and(pc_rows('merchant_payment_methods')[0]->provider_attached_at)->not->toBeNull();
});

it('a félbehagyott kihívás (requires_action) után a határidőn túl a klón leválasztott és a mandátum visszavont; előtte függő', function () {
    [, $token] = pc_link();
    $this->gateway->onMerchantCharge = pc_challenge();
    pc_pay($token, pc_form($token, $this->guestCard))->assertOk();

    expect(pc_as_tenant(fn () => app(MerchantPaymentMethods::class)->sweepPending()))->toBe(0)
        ->and(pc_rows('merchant_payment_methods')[0]->detached_at)->toBeNull()
        ->and(pc_rows('merchant_mandates')[0]->pending_since)->not->toBeNull();

    pc_as_tenant(fn () => DB::table('merchant_mandates')->update(['pending_since' => now()->subHours(3)]));

    expect(pc_as_tenant(fn () => app(MerchantPaymentMethods::class)->sweepPending()))->toBe(1)
        ->and(pc_rows('merchant_payment_methods')[0]->detached_at)->not->toBeNull()
        ->and(pc_rows('merchant_mandates')[0]->revoked_at)->not->toBeNull()
        // The challenge left open is ended at the provider with the card.
        ->and($this->gateway->sequence)->toBe(['cancel-intent']);

    $this->artisan('ventpay:sweep-merchant-payments')->run();
    expect($this->gateway->detached)->toHaveCount(1);
});

it('a platform-kártya leválasztása (és a platform-mandátum visszavonása) minden merchant-klónt leválaszt és a mandátumukat visszavonja — az ügyfél elfelejtése is', function () {
    [, $token] = pc_link();
    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303);
    $second = (string) pc_platform_card('vemoa:guest_1', ['last_four' => '9999']);
    [, $again] = pc_link();
    pc_pay($again, pc_form($again, $second))->assertStatus(303);
    expect(collect(pc_rows('merchant_payment_methods'))->whereNull('detached_at')->count())->toBe(2);

    pc_as_tenant(fn () => app(Payments::class)->detachPaymentMethod($this->guestCard, 'guest_request'));

    $rows = collect(pc_rows('merchant_payment_methods'));
    $gone = $rows->firstWhere('cloned_from_payment_method_id', $this->guestCard);
    expect($gone->detached_at)->not->toBeNull()
        ->and(collect(pc_rows('merchant_mandates'))->firstWhere('id', $gone->mandate_id)->revoked_at)->not->toBeNull()
        ->and($rows->firstWhere('cloned_from_payment_method_id', $second)->detached_at)->toBeNull()
        ->and($this->gateway->detached)->toHaveCount(1);

    // Az ügyfél elfelejtése a megmaradt platform-kártyán át a másik klónt is viszi.
    $customer = pc_as_tenant(fn () => DB::table('customers')->value('id'));
    pc_as_tenant(fn () => app(ForgetCustomer::class)->handle($customer));

    expect(collect(pc_rows('merchant_payment_methods'))->whereNull('detached_at')->count())->toBe(0)
        ->and(collect(pc_rows('merchant_mandates'))->whereNull('revoked_at')->count())->toBe(0)
        ->and($this->gateway->detached)->toHaveCount(2);
});

it('két párhuzamos kísérlet ugyanazzal a kártyával: a második nem vágja el az elsőt — a függő klón nem klónozódik újra és nem választódik le', function () {
    [, $first] = pc_link();
    $this->gateway->onMerchantCharge = fn ($request) => throw GatewayCallFailed::unanswered('charge a saved card');
    pc_pay($first, pc_form($first, $this->guestCard))->assertStatus(303);
    $method = pc_rows('merchant_payment_methods')[0];
    $clonesBefore = count($this->gateway->clones);

    // Másik link, ugyanaz a vendég és kártya: az első még függő.
    [, $second] = pc_link();
    $this->gateway->onMerchantCharge = null;
    pc_pay($second, pc_form($second, $this->guestCard))->assertStatus(200);

    expect(count($this->gateway->clones))->toBe($clonesBefore)
        ->and(pc_rows('merchant_payment_methods'))->toHaveCount(1)
        ->and(pc_rows('merchant_payment_methods')[0]->detached_at)->toBeNull()
        ->and(pc_rows('merchant_payment_methods')[0]->id)->toBe($method->id)
        ->and($this->gateway->detached)->toBe([]);
});

/** The guest-present charge the issuer wants a challenge for: the intent's own page, named by the provider. */
function pc_challenge(): Closure
{
    return fn ($request) => new MerchantIntentReadback(
        'null_pi_sca', $request->accountReference, false, MerchantIntentState::RequiresAction, $request->amount, null, GatewayFailure::AuthenticationRequired,
        nextActionUrl: 'https://hooks.stripe.com/3d_secure_2/hosted?merchant=acct',
    );
}

/** The /r/ address an interstitial page links to. */
function pc_challenge_link($response): string
{
    expect((string) $response->getContent())->toMatch('#href="[^"]*/r/[^"]+"#');
    preg_match('#href="([^"]*/r/[^"]+)"#', (string) $response->getContent(), $m);

    return html_entity_decode($m[1]);
}

it('ha az kibocsátó a vendéget kéri: a POST NEM irányít át (se /r/-re, se idegen origre) — egy ventPay-oldal vezet tovább a /r/ linken; a szándék nem szakad meg, nincs mentés nélküli Checkout, a klón függő marad', function () {
    [, $token] = pc_link();
    $this->gateway->onMerchantCharge = pc_challenge();

    $response = pc_pay($token, pc_form($token, $this->guestCard))->assertOk();
    $link = pc_challenge_link($response);
    $rows = pc_rows('merchant_payments');
    $csp = (string) $response->headers->get('Content-Security-Policy');

    // form-action follows redirects: a POST answered by a redirect chain to the provider is blocked
    // by the page's own CSP. A plain page and a link (a new top-level navigation) is not.
    expect($response->isRedirect())->toBeFalse()->and($response->headers->get('Location'))->toBeNull()
        ->and($link)->toStartWith('https://pay.ventureco.app/r/')
        ->and((string) $response->getContent())->not->toContain('hooks.stripe.com')->and((string) $response->getContent())->not->toContain('<form')
        ->and($csp)->toContain("form-action 'self'")->not->toContain('hooks.stripe.com')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($rows[0]->status)->toBe('requires_action')->and($rows[0]->checkout_reference)->toBeNull()
        ->and($this->gateway->sequence)->toBe([])
        ->and(pc_rows('merchant_mandates')[0]->pending_since)->not->toBeNull()
        ->and(pc_rows('merchant_payment_methods')[0]->provider_attached_at)->toBeNull();

    // The link leads to the provider's own challenge page — only the /r/ resolve redirects off-origin.
    $follow = $this->get(Str::after($link, 'https://pay.ventureco.app'));
    expect($follow->getStatusCode())->toBe(302)->and((string) $follow->headers->get('Location'))->toBe('https://hooks.stripe.com/3d_secure_2/hosted?merchant=acct');
});

it('S2: a vendég-jelenlétes kihívás /r/ linkje a függő klón határidejéig él (pending_clone_minutes), nem az action_link_hours-ig', function () {
    config()->set('ventpay.connect.pending_clone_minutes', 45);
    config()->set('ventpay.payments.action_link_hours', 24);
    [, $token] = pc_link();
    $this->gateway->onMerchantCharge = pc_challenge();

    pc_pay($token, pc_form($token, $this->guestCard))->assertOk();

    $expires = Carbon::parse(pc_as_tenant(fn () => DB::table('payment_action_links')->value('expires_at')));
    expect((int) round(now()->diffInMinutes($expires, false)))->toBeBetween(44, 46);
});

it('N1: ha a fizetés már requires_action és élő kihívás-linkje van, a söprögető ismétlése nem ad ki másikat', function () {
    [, $token] = pc_link();
    $this->gateway->onMerchantCharge = pc_challenge();
    pc_pay($token, pc_form($token, $this->guestCard))->assertOk();
    $links = fn (): int => pc_as_tenant(fn () => DB::table('payment_action_links')->count());
    expect($links())->toBe(1);

    // The race: the replay finds the payment recorded as processing while its challenge link already lives.
    pc_as_tenant(fn () => DB::table('merchant_payments')->update(['status' => 'processing', 'intent_reference' => null, 'created_at' => now()->subMinutes(30)]));
    $this->artisan('ventpay:sweep-merchant-payments')->run();

    expect($links())->toBe(1);
});

it('az /m/pay/done és /m/pay/canceled a Stripe lekérdezésével (payment_intent_client_secret) 303-mal a lekérdezés nélküli címre vált, no-referrer és no-store mellett', function (string $page) {
    $response = $this->get("/m/pay/{$page}?payment_intent=pi_3Abc&payment_intent_client_secret=pi_3Abc_secret_XYZ&redirect_status=succeeded");

    expect($response->getStatusCode())->toBe(303)
        ->and($response->headers->get('Location'))->toEndWith("/m/pay/{$page}")->and((string) $response->headers->get('Location'))->not->toContain('?')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')->and($response->headers->get('Cache-Control'))->toContain('no-store');

    $this->get("/m/pay/{$page}")->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
})->with(['done', 'canceled']);

it('a kihívás sikere (a szolgáltató eseménye, visszakérdezve) aktiválja a mandátumot és csatol; egy ismételt esemény nem ad ki új linket', function () {
    [, $token] = pc_link();
    $this->gateway->onMerchantCharge = pc_challenge();
    pc_pay($token, pc_form($token, $this->guestCard))->assertOk();
    $row = pc_rows('merchant_payments')[0];
    $settle = fn () => pc_as_tenant(fn () => app(MerchantCharges::class)->settleIntent((string) $row->provider, (string) $row->account_reference, 'null_pi_sca', false));

    // The same challenge again (an event retry): no second link.
    $this->gateway->onMerchantIntentRead = fn (string $account, string $reference) => new MerchantIntentReadback(
        $reference, $account, false, MerchantIntentState::RequiresAction, Money::of((int) $row->amount_minor, app(Currencies::class)->get((string) $row->currency)), null, GatewayFailure::AuthenticationRequired,
        nextActionUrl: 'https://hooks.stripe.com/3d_secure_2/hosted?merchant=acct',
    );
    $settle();
    expect(pc_as_tenant(fn () => DB::table('outbox_events')->where('name', 'merchant_payment.requires_action')->count()))->toBe(1);

    $this->gateway->onMerchantIntentRead = fn (string $account, string $reference) => new MerchantIntentReadback(
        $reference, $account, false, MerchantIntentState::Succeeded, Money::of((int) $row->amount_minor, app(Currencies::class)->get((string) $row->currency)), 'null_ch_sca', null,
        paymentMethodReference: DB::table('merchant_payment_methods')->value('provider_reference'), paymentLabel: (string) $row->id,
    );

    expect($settle())->toBe(CheckoutSettlement::Settled)
        ->and(pc_rows('merchant_payments')[0]->status)->toBe('succeeded')
        ->and(pc_rows('merchant_mandates')[0]->pending_since)->toBeNull()
        ->and(pc_rows('merchant_payment_methods')[0]->provider_attached_at)->not->toBeNull()
        ->and(pc_rows('merchant_payment_links')[0]->status)->toBe('paid');
});

it('a kihívás kudarca: a mandátum visszavont, a klón leválasztva, az esemény nem hagy függő állapotot', function () {
    [, $token] = pc_link();
    $this->gateway->onMerchantCharge = pc_challenge();
    pc_pay($token, pc_form($token, $this->guestCard))->assertOk();
    $row = pc_rows('merchant_payments')[0];
    $this->gateway->onMerchantIntentRead = fn (string $account, string $reference) => new MerchantIntentReadback(
        $reference, $account, false, MerchantIntentState::Failed, Money::of((int) $row->amount_minor, app(Currencies::class)->get((string) $row->currency)), null, GatewayFailure::AuthenticationRequired,
    );

    pc_as_tenant(fn () => app(MerchantCharges::class)->settleIntent((string) $row->provider, (string) $row->account_reference, 'null_pi_sca', false));

    expect(pc_rows('merchant_payments')[0]->status)->toBe('failed')
        ->and(pc_rows('merchant_payment_methods')[0]->detached_at)->not->toBeNull()
        ->and(pc_rows('merchant_mandates')[0]->revoked_at)->not->toBeNull();
});

it('ugyanaz a kísérlet kétszer (dupla küldés): egy klón, egy csatolás, egy terhelés, ugyanaz a fizetés', function () {
    [, $token] = pc_link();
    $form = pc_form($token, $this->guestCard);

    pc_pay($token, $form)->assertStatus(303);
    $calls = $this->gateway->cardSequence;
    pc_pay($token, $form)->assertStatus(303);

    expect($this->gateway->cardSequence)->toBe($calls)
        ->and(pc_rows('merchant_payments'))->toHaveCount(1)->and(pc_rows('merchant_mandates'))->toHaveCount(1)
        ->and(pc_rows('merchant_payments')[0]->request_key)->toBe(hash('sha256', 'merchant-payment-link:'.pc_rows('merchant_payment_links')[0]->id.':saved-card:'.$form['attempt']));
});

it('ugyanaz a kísérlet másik kártyával kulcsütközés, nem újrajátszás', function () {
    [, $token] = pc_link();
    $form = pc_form($token, $this->guestCard);
    $other = pc_platform_card('vemoa:guest_1', ['last_four' => '9999']);

    pc_pay($token, $form)->assertStatus(303);
    pc_pay($token, ['payment_method' => $other] + $form)->assertStatus(409);

    expect(pc_rows('merchant_payments'))->toHaveCount(1);
});

it('a kifizetett link nem fogad második kártyás fizetést', function () {
    [, $token] = pc_link();
    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303);
    $calls = pc_calls();

    pc_pay($token, ['attempt' => (string) Str::uuid(), 'payment_method' => $this->guestCard, 'accept_mandate' => '1', 'mandate_digest' => str_repeat('0', 64)])->assertStatus(410);

    expect(pc_calls())->toBe($calls);
});

it('élő hosztolt oldal esetén előbb az lejár, és csak utána költ a ventPay a kártyán', function () {
    [, $token] = pc_link();
    $this->post('/m/pay/'.$token)->assertStatus(303);   // hosztolt oldal nyílik
    $this->gateway->sequence = [];

    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303);

    expect($this->gateway->sequence)->toBe(['expire'])
        ->and($this->gateway->cardSequence)->toBe(['customer', 'clone', 'charge']);
});

/** A guest who paid once (clone attached, mandate in force), then opens a second link: returns [older mandate id, second token]. */
function pc_reused(object $test): array
{
    [, $first] = pc_link();
    pc_pay($first, pc_form($first, $test->guestCard))->assertStatus(303);
    // By id, not by row order: two rows written in the same instant sort by their random ids.
    $older = pc_rows('merchant_mandates')[0]->id;
    [, $second] = pc_link();

    return [$older, $second];
}

it('a meglévő, csatolt klón újrafelhasználódik: nincs második klón és csatolás; a régi mandátum érvényben marad, amíg az új első terhelés nem sikerül, és akkor cserélődnek', function () {
    [, $first] = pc_link();
    pc_pay($first, pc_form($first, $this->guestCard))->assertStatus(303);
    $before = $this->gateway->cardSequence;
    $older = pc_rows('merchant_mandates')[0]->id;
    $held = null;
    // In the moment of the new charge the older consent is still the one in force.
    $this->gateway->onMerchantCharge = function ($request) use (&$held) {
        $held = DB::table('merchant_mandates')->whereNull('revoked_at')->whereNull('pending_since')->pluck('id')->all();

        return new MerchantIntentReadback('null_pi_reuse', $request->accountReference, false, MerchantIntentState::Succeeded, $request->amount, 'null_ch_reuse', null, $request->paymentMethodReference, $request->paymentId);
    };

    [, $second] = pc_link();
    pc_pay($second, pc_form($second, $this->guestCard))->assertStatus(303);

    $mandates = collect(pc_rows('merchant_mandates'));
    $newer = $mandates->first(fn ($m) => $m->id !== $older)->id;

    expect(array_slice($this->gateway->cardSequence, count($before)))->toBe(['charge'])
        ->and($held)->toBe([$older])
        ->and(pc_rows('merchant_payment_methods'))->toHaveCount(1)->and($mandates)->toHaveCount(2)
        ->and(pc_rows('merchant_payment_methods')[0]->mandate_id)->toBe($newer)
        ->and(pc_rows('merchant_payment_methods')[0]->pending_mandate_id)->toBeNull()
        ->and($mandates->firstWhere('id', $older)->revoked_at)->not->toBeNull()
        ->and($mandates->firstWhere('id', $newer)->revoked_at)->toBeNull()->and($mandates->firstWhere('id', $newer)->pending_since)->toBeNull()
        // The swap is audited, at the activation.
        ->and(pc_as_tenant(fn () => DB::table('audit_logs')->where('action', 'merchant_mandate.revoked')->where('resource_id', $older)->count()))->toBe(1);
});

it('újrafelhasznált klón, elbukó új első terhelés: a régi mandátum és a csatolt kártya marad, csak az új, függő mandátum vonódik vissza — leválasztás nincs', function () {
    [$older, $second] = pc_reused($this);
    $this->gateway->onMerchantCharge = fn ($request) => throw GatewayCallFailed::because('charge a saved card', GatewayFailure::Declined);

    pc_pay($second, pc_form($second, $this->guestCard))->assertStatus(422);

    $mandates = collect(pc_rows('merchant_mandates'));
    $method = pc_rows('merchant_payment_methods')[0];

    expect($method->detached_at)->toBeNull()->and($method->provider_attached_at)->not->toBeNull()
        ->and($method->mandate_id)->toBe($older)->and($method->pending_mandate_id)->toBeNull()
        ->and($mandates->firstWhere('id', $older)->revoked_at)->toBeNull()
        ->and($mandates->where('id', '!=', $older)->first()->revoked_at)->not->toBeNull()
        ->and($this->gateway->detached)->toBe([])
        // The guest's saved card is still offered and chargeable.
        ->and(pc_as_tenant(fn () => app(MerchantPaymentMethods::class)->sweepPending()))->toBe(0);
});

it('újrafelhasznált klón, a kihívás (3DS) elhagyva: a határidő után csak az új mandátum vonódik vissza, a kártya és a régi mandátum marad, a nyitott szándék megszakad', function () {
    [$older, $second] = pc_reused($this);
    $this->gateway->onMerchantCharge = pc_challenge();
    pc_pay($second, pc_form($second, $this->guestCard))->assertOk();
    pc_as_tenant(fn () => DB::table('merchant_mandates')->where('id', '!=', $older)->update(['pending_since' => now()->subHours(3)]));

    expect(pc_as_tenant(fn () => app(MerchantPaymentMethods::class)->sweepPending()))->toBe(1);

    $method = pc_rows('merchant_payment_methods')[0];
    expect($method->detached_at)->toBeNull()->and($method->mandate_id)->toBe($older)->and($method->pending_mandate_id)->toBeNull()
        ->and(collect(pc_rows('merchant_mandates'))->firstWhere('id', $older)->revoked_at)->toBeNull()
        ->and($this->gateway->detached)->toBe([])->and($this->gateway->sequence)->toBe(['cancel-intent']);
});

it('N2: az abandonPending nem mond le kihívást, ha nincs mit elhagyni (a függő mandátumot az aktiválás már elvitte)', function () {
    [$older, $second] = pc_reused($this);
    $this->gateway->onMerchantCharge = pc_challenge();
    pc_pay($second, pc_form($second, $this->guestCard))->assertOk();
    // The activation won the race: nothing is pending on the card any more.
    pc_as_tenant(fn () => DB::table('merchant_payment_methods')->update(['pending_mandate_id' => null]));
    $method = pc_rows('merchant_payment_methods')[0];

    expect(pc_as_tenant(fn () => app(MerchantPaymentMethods::class)->abandonPending($method->id, 'first_charge_not_succeeded')))->toBeFalse()
        ->and($this->gateway->sequence)->toBe([])->and($this->gateway->detached)->toBe([]);
});

it('sweepPending: egy RÉGEBBI bukott fizetés a újrahasznált, aktív klónon nem tesz végét az új, élő kihívásnak', function () {
    [$older, $second] = pc_reused($this);
    // An old, failed attempt on the same card — before the newer consent.
    pc_as_tenant(fn () => DB::table('merchant_payments')->update(['status' => 'failed', 'created_at' => now()->subDays(2)]));
    $this->gateway->onMerchantCharge = pc_challenge();
    pc_pay($second, pc_form($second, $this->guestCard))->assertOk();

    expect(pc_as_tenant(fn () => app(MerchantPaymentMethods::class)->sweepPending()))->toBe(0)
        ->and(pc_rows('merchant_payment_methods')[0]->pending_mandate_id)->not->toBeNull()
        ->and($this->gateway->sequence)->toBe([]);
});

it('a pending_mandate_id a kártya saját merchantjának és vendégének mandátumára mutathat, azonos világban (idegen kulcs)', function () {
    $constraint = pc_as_tenant(fn () => DB::selectOne("select pg_get_constraintdef(oid) as def from pg_constraint where conname = 'merchant_payment_methods_pending_mandate_owner'"));

    expect($constraint)->not->toBeNull()
        ->and($constraint->def)->toContain('tenant_id, livemode, merchant_id, customer_id, pending_mandate_id')->toContain('merchant_mandates');
});

it('a klónra a mandátum plafonja és napi korlátja ugyanúgy érvényes — és a vendég jelenlétében történt fizetés nem számít bele', function () {
    [, $token] = pc_link();
    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303);
    $card = pc_rows('merchant_payment_methods')[0]->id;

    $charge = fn (int $minor, string $purpose = 'balance') => $this->withHeaders(pc_headers() + ['Idempotency-Key' => 'c-'.Str::random(10)])
        ->postJson('/v1/merchant-payments', [
            'merchant' => $this->merchant, 'customer_ref' => 'vemoa:guest_1', 'purpose' => $purpose,
            'amount' => ['amount_minor' => $minor, 'currency' => 'HUF'], 'off_session' => true, 'payment_method' => $card,
            'success_url' => 'https://vemoa.test/ok', 'cancel_url' => 'https://vemoa.test/no',
        ]);

    pc_as_tenant(fn () => null);
    allow_return_origins($this->tenant->id);

    $charge(50001)->assertStatus(422)->assertJsonPath('type', fn ($t) => str_contains((string) $t, 'mandate-exceeded'));
    $charge(1000, 'full')->assertStatus(422)->assertJsonPath('type', fn ($t) => str_contains((string) $t, 'mandate-exceeded'));
    // A napi korlát 1, és az on-session foglaló ma már megtörtént — mégis ez az első off-session terhelés.
    $charge(20000)->assertCreated()->assertJsonPath('data.off_session', true);
    $charge(20000)->assertStatus(422)->assertJsonPath('type', fn ($t) => str_contains((string) $t, 'mandate-exceeded'));
});

it('csatolatlan klón (a csatolás még nem sikerült) nem listázható és off-session nem terhelhető', function () {
    [, $token] = pc_link();
    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303);
    $card = pc_rows('merchant_payment_methods')[0];
    pc_as_tenant(fn () => DB::table('merchant_payment_methods')->where('id', $card->id)->update(['provider_attached_at' => null]));
    allow_return_origins($this->tenant->id);

    $guest = $card->customer_id;
    $this->withHeaders(pc_headers())->getJson("/v1/merchants/{$this->merchant}/customers/{$guest}/payment-methods")->assertOk()->assertJsonCount(0, 'data');

    $this->withHeaders(pc_headers() + ['Idempotency-Key' => 'u-'.Str::random(8)])->postJson('/v1/merchant-payments', [
        'merchant' => $this->merchant, 'customer_ref' => 'vemoa:guest_1', 'purpose' => 'balance',
        'amount' => ['amount_minor' => 1000, 'currency' => 'HUF'], 'off_session' => true, 'payment_method' => $card->id,
        'success_url' => 'https://vemoa.test/ok', 'cancel_url' => 'https://vemoa.test/no',
    ])->assertStatus(422);
});

it('a mandátum visszavonása (a kártya törlése) itt visszavon, a szolgáltatónál a klónt leválasztja', function () {
    [, $token] = pc_link();
    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303);
    $card = pc_rows('merchant_payment_methods')[0];

    $this->withHeaders(pc_headers() + ['Idempotency-Key' => 'd-'.Str::random(8)])
        ->deleteJson("/v1/merchants/{$this->merchant}/customers/{$card->customer_id}/payment-methods/{$card->id}")->assertSuccessful();

    expect(pc_rows('merchant_payment_methods')[0]->detached_at)->not->toBeNull()
        ->and(pc_rows('merchant_mandates')[0]->revoked_at)->not->toBeNull()
        ->and(collect($this->gateway->detached)->pluck(1)->all())->toContain($card->provider_reference);
});

it('a merchant lekapcsolásakor (offboarding) a klónozott kártyák mandátuma visszavont és a kártyák leválasztottak', function () {
    [, $token] = pc_link();
    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303);
    $card = pc_rows('merchant_payment_methods')[0];

    $this->gateway->onRetrieveAccount = fn (string $reference) => new ConnectedAccountState(
        reference: $reference, chargesEnabled: false, payoutsEnabled: false, started: true, submitted: true, rejected: true,
        disconnected: false, currentlyDue: [], pastDue: [], eventuallyDue: [], pendingVerification: [], disabledReason: null, currentDeadline: null,
    );
    $account = pc_as_tenant(fn () => DB::table('merchant_gateway_accounts')->where('merchant_id', $this->merchant)->value('account_reference'));

    pc_as_tenant(fn () => app(Merchants::class)->syncAccount('null', (string) $account, false));

    // Helyben azonnal visszavont (a tranzakcióban nincs szolgáltatói hívás); a szolgáltatónál a söprögető választja le.
    expect(pc_rows('merchant_payment_methods')[0]->detached_at)->not->toBeNull()
        ->and(pc_rows('merchant_payment_methods')[0]->provider_detached_at)->toBeNull()
        ->and($this->gateway->detached)->toBe([]);

    pc_as_tenant(fn () => app(MerchantPaymentMethods::class)->sweep());

    expect(pc_rows('merchant_payment_methods')[0]->provider_detached_at)->not->toBeNull()
        ->and(pc_rows('merchant_mandates')[0]->revoked_at)->not->toBeNull()
        ->and(pc_as_tenant(fn () => DB::table('merchants')->where('id', $this->merchant)->value('status')))->toBe('rejected')
        ->and(collect($this->gateway->detached)->pluck(1)->all())->toContain($card->provider_reference);
});

it('lekapcsolt (disconnected) merchantnál a szolgáltatói hívás nem megy ki, a helyi visszavonás igen', function () {
    [, $token] = pc_link();
    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303);

    $this->gateway->onRetrieveAccount = fn (string $reference) => throw new ConnectedAccountUnreachable('gone');
    $account = pc_as_tenant(fn () => DB::table('merchant_gateway_accounts')->where('merchant_id', $this->merchant)->value('account_reference'));

    pc_as_tenant(fn () => app(Merchants::class)->syncAccount('null', (string) $account, true));

    expect(pc_rows('merchant_payment_methods')[0]->detached_at)->not->toBeNull()
        ->and(pc_rows('merchant_payment_methods')[0]->provider_detached_at)->not->toBeNull()
        ->and(pc_rows('merchant_mandates')[0]->revoked_at)->not->toBeNull()
        ->and($this->gateway->detached)->toBe([]);
});

it('a nem klónozott (merchant-scope) kártyákat az offboarding nem érinti', function () {
    $card = mr_saved_card_for_pc($this->merchant);

    $this->gateway->onRetrieveAccount = fn (string $reference) => new ConnectedAccountState(
        reference: $reference, chargesEnabled: false, payoutsEnabled: false, started: true, submitted: true, rejected: true,
        disconnected: false, currentlyDue: [], pastDue: [], eventuallyDue: [], pendingVerification: [], disabledReason: null, currentDeadline: null,
    );
    $account = pc_as_tenant(fn () => DB::table('merchant_gateway_accounts')->where('merchant_id', $this->merchant)->value('account_reference'));
    pc_as_tenant(fn () => app(Merchants::class)->syncAccount('null', (string) $account, false));

    expect(pc_as_tenant(fn () => DB::table('merchant_payment_methods')->where('id', $card)->value('detached_at')))->toBeNull();
});

function mr_saved_card_for_pc(string $merchant): string
{
    return pc_as_tenant(function () use ($merchant) {
        $customer = app(Customers::class)->findByExternalRef('vemoa:guest_1');
        $now = Carbon::now();
        $tenant = test()->tenant->id;
        $mandate = (string) Str::uuid();
        $card = (string) Str::uuid();
        DB::table('merchant_mandates')->insert([
            'id' => $mandate, 'tenant_id' => $tenant, 'livemode' => false, 'merchant_id' => $merchant, 'customer_id' => $customer->id,
            'text_version' => 'v1', 'text' => 'x', 'purposes' => json_encode(['balance']), 'max_amount_minor' => 1000, 'currency' => 'HUF',
            'accepted_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('merchant_payment_methods')->insert([
            'id' => $card, 'tenant_id' => $tenant, 'livemode' => false, 'merchant_id' => $merchant, 'customer_id' => $customer->id,
            'mandate_id' => $mandate, 'scope' => 'merchant', 'type' => 'card', 'brand' => 'visa', 'last4' => '4242',
            'exp_month' => 12, 'exp_year' => 2030, 'provider_reference' => 'null_pm_'.Str::random(8), 'created_at' => $now, 'updated_at' => $now,
        ]);

        return $card;
    });
}

it('az oldal nem mutat vendégadatot, a fejlécei a link oldaláéi: nincs keretezés, tárolás, hivatkozó', function () {
    [, $token] = pc_link();

    $response = pc_pay($token, pc_form($token, $this->guestCard, ['accept_mandate' => '0']));

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'")
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and((string) $response->getContent())->not->toContain('vemoa:guest_1')->and((string) $response->getContent())->not->toContain('null_ppm_');
});

it('a söprögető az első (vendég-jelenlétes) terhelést a csatolatlan klónon is megismétli — az az, ami csatol —, de a többi terhelést csatolatlan klónra emberre bízza', function () {
    [, $token] = pc_link();
    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303);
    $stranded = fn (bool $guestPresent) => pc_as_tenant(function () use ($guestPresent) {
        DB::table('merchant_mandates')->update(['pending_since' => now()]);
        DB::table('merchant_payment_methods')->update(['provider_attached_at' => null]);
        DB::table('merchant_payments')->update(['guest_present' => $guestPresent, 'status' => 'processing', 'intent_reference' => null, 'charge_reference' => null, 'succeeded_at' => null, 'created_at' => now()->subMinutes(30)]);
    });
    $charges = fn (): int => count($this->gateway->charges);

    // Nem vendég-jelenlétes, csatolatlan: nem a gép dolga.
    $stranded(false);
    $before = $charges();
    $this->artisan('ventpay:sweep-merchant-payments')->run();
    expect($charges())->toBe($before)->and(pc_rows('merchant_payments')[0]->needs_attention_at)->not->toBeNull();

    // Vendég-jelenlétes: ugyanazzal a kulccsal megismétli, a siker aktivál.
    pc_as_tenant(fn () => DB::table('merchant_payments')->update(['needs_attention_at' => null]));
    $stranded(true);
    $this->artisan('ventpay:sweep-merchant-payments')->run();
    expect($charges())->toBe($before + 1)->and(pc_rows('merchant_payments')[0]->status)->toBe('succeeded')
        ->and(pc_rows('merchant_mandates')[0]->pending_since)->toBeNull();
});

it('a MerchantCheckoutRequest továbbra sem visz kártyaadatot a kártyás úton (nincs hosztolt oldal a sikeres úton)', function () {
    [, $token] = pc_link();
    $seen = [];
    $this->gateway->onMerchantCheckout = function (MerchantCheckoutRequest $r) use (&$seen) {
        $seen[] = $r;

        return $this->null->createMerchantCheckout($r);
    };

    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303);

    expect($seen)->toBe([]);
});

it('a vendég-jelenlétes első terhelés 23 órán túl feldolgozás alatt: figyelmeztetés, és a szöveg kimondja, hogy a függő klón sorsa is emberi döntés', function () {
    [, $token] = pc_link();
    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(303);
    pc_as_tenant(function () {
        DB::table('merchant_mandates')->update(['pending_since' => now()->subHours(25)]);
        DB::table('merchant_payment_methods')->update(['provider_attached_at' => null]);
        DB::table('merchant_payments')->update(['guest_present' => true, 'status' => 'processing', 'intent_reference' => null, 'charge_reference' => null, 'succeeded_at' => null, 'created_at' => now()->subHours(25)]);
    });
    Log::spy();

    $this->artisan('ventpay:sweep-merchant-payments')->run();

    expect(pc_rows('merchant_payments')[0]->needs_attention_at)->not->toBeNull();
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => str_contains($m, 'pending cloned card and mandate') && str_contains($m, 'a person'))->once();
});

it('a soha nem csatolt klón leválasztásának szolgáltatói elutasítása figyelmeztetés, nem riasztás; a csatolté marad riasztás', function () {
    $this->gateway->onDetach = fn () => throw GatewayCallFailed::because('detach a saved card', GatewayFailure::RequestRejected);

    // Never attached: the first charge is declined.
    [, $token] = pc_link();
    $this->gateway->onMerchantCharge = fn ($request) => throw GatewayCallFailed::because('charge a saved card', GatewayFailure::Declined);
    Log::spy();
    pc_pay($token, pc_form($token, $this->guestCard))->assertStatus(422);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $m) => str_contains($m, 'refused the detach'))->once();
    Log::shouldNotHaveReceived('critical');

    // Attached: the same refusal on a card that was in use stays an alert.
    $this->gateway->onMerchantCharge = null;
    [, $again] = pc_link();
    pc_pay($again, pc_form($again, $this->guestCard))->assertStatus(303);
    $card = collect(pc_rows('merchant_payment_methods'))->whereNull('detached_at')->first();
    Log::spy();

    $this->withHeaders(pc_headers() + ['Idempotency-Key' => 'd-'.Str::random(8)])
        ->deleteJson("/v1/merchants/{$this->merchant}/customers/{$card->customer_id}/payment-methods/{$card->id}")->assertSuccessful();

    Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => str_contains($m, 'refused the detach'))->once();
});

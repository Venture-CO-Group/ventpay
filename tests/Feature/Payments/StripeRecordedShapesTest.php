<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\DisputeReason;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\OffSessionRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentStatus;
use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Payments\Infrastructure\Stripe\StripeErrorMapper;
use App\Modules\Payments\Infrastructure\Stripe\StripeGateway;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * The adapter against the RECORDED Stripe answers (HUMAN-QUEUE #21 / A4,
 * `tests/Fixtures/stripe/README.md`): files from a real test sandbox, not
 * hand-made arrays. Nothing in a recorded file is edited here; where a test
 * needs two objects to belong together, it says so next to the link.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'provider' => 'stripe',
        'external_account_id' => 'acct_probe',
        'livemode' => false,
        'credential_source' => 'env',
        'display_name' => 'Alpha sandbox',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->huf = new Currency('HUF', 0);
    $this->gateway = app(StripeGateway::class);
});

/**
 * @return array<string, mixed>
 */
function recorded(string $name): array
{
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode(
        (string) file_get_contents(base_path("tests/Fixtures/stripe/{$name}.json")),
        true, 512, JSON_THROW_ON_ERROR
    );

    return $decoded;
}

it('a rögzített vita (du_ azonosítóval) olvasható: összeg, elvitel napja, díj — a díj NEM a vitatott összeg', function () {
    // A sandbox vitái `du_…` azonosítót kapnak; az adapter korábban csak a
    // dokumentációs `dp_…` alakot fogadta el, és minden valódi vitánál hibát dobott.
    $dispute = recorded('dispute_needs_response');
    Http::fake(['api.stripe.com/v1/disputes/*' => Http::response($dispute)]);

    $found = $this->gateway->findDispute($dispute['id']);

    expect($found)->not->toBeNull()
        ->and($found->reference)->toBe($dispute['id'])
        ->and($found->paymentReference)->toBe($dispute['payment_intent'])
        ->and($found->state)->toBe(DisputeState::NeedsResponse)
        ->and($found->reason)->toBe(DisputeReason::Fraudulent)
        // `amount`: 3 100 000 (Stripe HUF-ot században ad) = 31 000 Ft.
        ->and($found->amount->amountMinor)->toBe(31_000)
        // `created` of the withdrawal, not the dispute's own date.
        ->and($found->withdrawnAt?->getTimestamp())->toBe($dispute['balance_transactions'][0]['created'])
        ->and($found->reinstatedAt)->toBeNull()
        ->and($found->respondBy?->getTimestamp())->toBe($dispute['evidence_details']['due_by'])
        // `fee`: 700 000 század = 7 000 Ft, a vitás összegtől külön tétel.
        ->and($found->fee?->amountMinor)->toBe(7_000)
        ->and($found->fee?->amountMinor)->not->toBe($found->amount->amountMinor);
});

it('a megnyert vita pozitív, pending dispute_reversal tételéből a visszaadás napja jön, a díj az ELVITELÉ marad', function () {
    $dispute = recorded('dispute_won');
    Http::fake(['api.stripe.com/v1/disputes/*' => Http::response($dispute)]);

    $found = $this->gateway->findDispute($dispute['id']);

    [$withdrawal, $reversal] = $dispute['balance_transactions'];

    expect($withdrawal['amount'])->toBeLessThan(0)
        ->and($reversal['amount'])->toBeGreaterThan(0)
        ->and($reversal['status'])->toBe('pending')
        ->and($found?->state)->toBe(DisputeState::Won)
        ->and($found?->withdrawnAt?->getTimestamp())->toBe($withdrawal['created'])
        ->and($found?->reinstatedAt?->getTimestamp())->toBe($reversal['created'])
        // The reversal carries `fee: 0`; the fee is the withdrawal's.
        ->and($found?->fee?->amountMinor)->toBe(7_000);
});

it('az elvesztett vita elvitele és díja olvasható, visszaadás nincs', function () {
    $dispute = recorded('dispute_lost');
    Http::fake(['api.stripe.com/v1/disputes/*' => Http::response($dispute)]);

    $found = $this->gateway->findDispute($dispute['id']);

    expect($found?->state)->toBe(DisputeState::Lost)
        ->and($found?->withdrawnAt?->getTimestamp())->toBe($dispute['balance_transactions'][0]['created'])
        ->and($found?->reinstatedAt)->toBeNull()
        ->and($found?->fee?->amountMinor)->toBe(7_000);
});

it('az érdeklődés (warning) nem mozgat pénzt: se elvitel, se díj', function () {
    $dispute = recorded('dispute_warning');
    Http::fake(['api.stripe.com/v1/disputes/*' => Http::response($dispute)]);

    $found = $this->gateway->findDispute($dispute['id']);

    expect($found?->state)->toBe(DisputeState::WarningNeedsResponse)
        ->and($found?->withdrawnAt)->toBeNull()
        ->and($found?->fee)->toBeNull();
});

it('a rögzített idempotency_error-nak nincs kódja, csak típusa — nem újrapróbálható elutasítás', function () {
    $error = recorded('idempotency_error')['error'];

    expect($error)->not->toHaveKey('code')
        ->and($error['type'])->toBe('idempotency_error');

    $failure = (new StripeErrorMapper)->map($error['type'], $error['code'] ?? null, $error['decline_code'] ?? null);

    expect($failure)->toBe(GatewayFailure::RequestRejected)
        ->and($failure->isRetryable())->toBeFalse();

    // And through the adapter: an unretryable refusal, not a charge in doubt.
    Http::fake(['api.stripe.com/*' => Http::response(recorded('idempotency_error'), 400)]);

    $result = $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-reused',
    ));

    expect($result->failureCode)->toBe(GatewayFailure::RequestRejected->value)
        ->and($result->status)->toBe(PaymentIntentStatus::Failed);
});

it('az általános (generic_decline) elutasítás újrapróbálható bukás, a szándék élő marad', function () {
    $declined = recorded('payment_intent_card_declined_generic');
    Http::fake(['api.stripe.com/*' => Http::response($declined, 402)]);

    $result = $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-generic',
    ));

    expect($result->status)->toBe(PaymentIntentStatus::RequiresPaymentMethod)
        ->and($result->failureCode)->toBe(GatewayFailure::Declined->value)
        ->and($result->reference)->toBe($declined['error']['payment_intent']['id']);
});

it('az off-session terhelés valódi authentication_required elutasítása ügyfélre váró fizetés — az intent requires_payment_method marad', function () {
    // A rögzített hiba intentje `requires_payment_method` (nem `requires_action`).
    // Az elutasítás OKA mondja ki, hogy az ügyfél jelenléte a gyógyír.
    $refusal = recorded('payment_intent_authentication_required');

    expect($refusal['error']['payment_intent']['status'])->toBe('requires_payment_method');

    Http::fake(['api.stripe.com/*' => Http::response($refusal, 402)]);

    $result = $this->gateway->confirmOffSession(new OffSessionRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        paymentMethodToken: 'pm_probe',
        mandateReference: 'mandate-1',
        idempotencyKey: 'renewal-sca',
    ));

    expect($result->status)->toBe(PaymentIntentStatus::RequiresAction)
        ->and($result->failureCode)->toBe(GatewayFailure::AuthenticationRequired->value)
        ->and($result->reference)->toBe($refusal['error']['payment_intent']['id']);
});

it('a sikeres off-session terhelés rögzített válasza Succeeded, a teljes összeggel', function () {
    $intent = recorded('payment_intent_off_session_succeeded');
    Http::fake(['api.stripe.com/*' => Http::response($intent)]);

    $result = $this->gateway->confirmOffSession(new OffSessionRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        paymentMethodToken: 'pm_probe',
        mandateReference: 'mandate-1',
        idempotencyKey: 'renewal-ok',
    ));

    expect($result->status)->toBe(PaymentIntentStatus::Succeeded)
        ->and($result->reference)->toBe($intent['id'])
        ->and($result->amount->amountMinor)->toBe(31_000);
});

it('a visszatérítés bukása (failed, failure_balance_transaction) bukottként olvasódik, a visszavonás napjával', function () {
    $list = recorded('refunds_list_failed');
    $refund = $list['data'][0];

    // The link between our refund and the recorded one is this test's own:
    // the recording was made without our `ventpay_refund_id` metadata.
    $list['data'][0] = array_replace($refund, ['metadata' => ['ventpay_refund_id' => 'refund:ours']]);
    Http::fake(['api.stripe.com/v1/refunds*' => Http::response($list)]);

    $found = $this->gateway->findRefund($refund['payment_intent'], 'refund:ours', Money::of(31_000, $this->huf));

    expect($refund['status'])->toBe('failed')
        ->and($refund['failure_reason'])->toBe('expired_or_canceled_card')
        ->and($found)->not->toBeNull()
        ->and($found->reference)->toBe($refund['id'])
        ->and($found->status)->toBe(PaymentIntentStatus::Failed)
        // The day the money went out, and the day it came back.
        ->and($found->settledAt?->getTimestamp())->toBe($refund['balance_transaction']['created'])
        ->and($found->reversedAt?->getTimestamp())->toBe($refund['failure_balance_transaction']['created']);
});

it('a sikeres visszatérítés rögzített listája: Succeeded, a pénzmozgás napjával, visszavonás nélkül', function () {
    $list = recorded('refunds_list');
    $refund = $list['data'][0];
    $list['data'][0] = array_replace($refund, ['metadata' => ['ventpay_refund_id' => 'refund:ours']]);
    Http::fake(['api.stripe.com/v1/refunds*' => Http::response($list)]);

    $found = $this->gateway->findRefund($refund['payment_intent'], 'refund:ours', Money::of(10_000, $this->huf));

    expect($found?->status)->toBe(PaymentIntentStatus::Succeeded)
        ->and($found?->reference)->toBe($refund['id'])
        ->and($found?->settledAt?->getTimestamp())->toBe($refund['balance_transaction']['created'])
        ->and($found?->reversedAt)->toBeNull();
});

it('a rögzített kibontott intent: a pénzmozgás ideje a charge-é, díj nincs — a balance transaction még nem létezett', function () {
    // The recording was made right after confirmation (`capture_method:
    // automatic_async`): `latest_charge.balance_transaction` was still null.
    // The adapter must say "fee unknown", not zero and not invented, and fall
    // back to the charge's own moment.
    $intent = recorded('payment_intent_succeeded_expanded');

    expect($intent['latest_charge']['balance_transaction'])->toBeNull();

    Http::fake(['api.stripe.com/v1/payment_intents/*' => Http::response($intent)]);

    $found = $this->gateway->findPaymentIntent($intent['id'], Money::of(31_000, $this->huf));

    expect($found?->status)->toBe(PaymentIntentStatus::Succeeded)
        ->and($found?->amount->amountMinor)->toBe(31_000)
        ->and($found?->settledAt?->getTimestamp())->toBe($intent['latest_charge']['created'])
        ->and($found?->fee)->toBeNull();
});

it('a rögzített, ELSZÁMOLT intent: a pénzmozgás ideje a balance transaction-é, a díj 1061,50 Ft felfelé kerekítve 1062 Ft', function () {
    // The same intent re-read about an hour later: the balance transaction
    // exists now. 106 150 hundredths = 1 061,50 Ft; the one allowed rounding
    // (half up, at the Stripe boundary) gives 1 062.
    $intent = recorded('payment_intent_settled_expanded');
    $transaction = $intent['latest_charge']['balance_transaction'];

    expect($transaction['fee'])->toBe(106_150);

    Http::fake(['api.stripe.com/v1/payment_intents/*' => Http::response($intent)]);

    $found = $this->gateway->findPaymentIntent($intent['id'], Money::of(31_000, $this->huf));

    expect($found?->status)->toBe(PaymentIntentStatus::Succeeded)
        ->and($found?->settledAt?->getTimestamp())->toBe($transaction['created'])
        ->and($found?->fee?->amountMinor)->toBe(1_062)
        ->and($found?->fee?->currency->code)->toBe('HUF');
});

it('a rögzített setup intent kibontott kártyájából csak márka, utolsó négy, ország és token marad — semmi más nem szivárog', function () {
    $setup = recorded('setup_intent_expanded');
    $card = $setup['payment_method']['card'];
    Http::fake(['api.stripe.com/v1/setup_intents/*' => Http::response($setup)]);

    $found = $this->gateway->findSetup($setup['id']);

    expect($found)->not->toBeNull()
        ->and($found->usable())->toBeTrue()
        ->and($found->customerReference)->toBe($setup['customer'])
        ->and($found->paymentMethodToken)->toBe($setup['payment_method']['id'])
        ->and($found->brand)->toBe($card['brand'])
        ->and($found->lastFour)->toBe($card['last4'])
        ->and($found->country)->toBe($card['country'])
        ->and($found->expMonth)->toBe($card['exp_month'])
        ->and($found->expYear)->toBe($card['exp_year']);

    // Nothing else from the card object is carried into our storage.
    // D1 (owner decision 2026-10-14): the expiry month/year ride along with
    // the brand and last four — read from this queried-back object only.
    $carried = json_encode(get_object_vars($found), JSON_THROW_ON_ERROR);

    expect($carried)->not->toContain((string) $card['fingerprint'])
        ->and(array_keys(get_object_vars($found)))->not->toContain('fingerprint', 'funding', 'checks', 'networks', 'wallet');
});

it('a frissen létrehozott, még meg nem erősített setup intent nem használható kártya', function () {
    $setup = recorded('setup_intent_created');
    Http::fake(['api.stripe.com/v1/setup_intents/*' => Http::response($setup)]);

    $found = $this->gateway->findSetup($setup['id']);

    expect($found?->succeeded)->toBeFalse()
        ->and($found?->usable())->toBeFalse()
        ->and($found?->paymentMethodToken)->toBeNull();
});

/**
 * The GET of an intent after an off-session `authentication_required` refusal.
 * No recorded GET of that state exists, so it is composed from the recorded
 * error's own `payment_intent` object — the same object Stripe returns for the
 * intent, nothing in it edited. The recorded file stays untouched.
 *
 * @return array<string, mixed>
 */
function authentication_required_intent(): array
{
    /** @var array<string, mixed> $intent */
    $intent = recorded('payment_intent_authentication_required')['error']['payment_intent'];

    return $intent;
}

it('a webhook utáni visszakérdezés ugyanazt mondja, mint a hiba: authentication_required → RequiresAction, nem RequiresPaymentMethod', function () {
    $intent = authentication_required_intent();

    expect($intent['status'])->toBe('requires_payment_method')
        ->and($intent['last_payment_error']['code'])->toBe('authentication_required');

    Http::fake(['api.stripe.com/*' => Http::response($intent)]);

    $found = $this->gateway->findPaymentIntent($intent['id'], Money::of(31_000, $this->huf));

    expect($found?->status)->toBe(PaymentIntentStatus::RequiresAction)
        ->and($found?->failureCode)->toBe(GatewayFailure::AuthenticationRequired->value)
        ->and($found?->reference)->toBe($intent['id']);
});

it('a decline_code önmagában is elég az authentication_required-hez, a `code` lehet általános', function () {
    $intent = authentication_required_intent();
    $intent['last_payment_error']['code'] = 'card_declined';
    Http::fake(['api.stripe.com/*' => Http::response($intent)]);

    expect($this->gateway->findPaymentIntent($intent['id'], Money::of(31_000, $this->huf))?->status)
        ->toBe(PaymentIntentStatus::RequiresAction);
});

it('egy későbbi valódi elutasítás a visszakérdezésnél már nem RequiresAction (a siker a kibontott intent tesztjében marad Succeeded)', function () {
    // Egy másik, rögzített elutasítás intentje: sima bukás, a szándék élő marad.
    $declined = recorded('payment_intent_card_declined_generic')['error']['payment_intent'];
    Http::fake(['api.stripe.com/*' => Http::response($declined)]);

    $failed = $this->gateway->findPaymentIntent($declined['id'], Money::of(31_000, $this->huf));

    expect($failed?->status)->toBe(PaymentIntentStatus::RequiresPaymentMethod)
        ->and($failed?->failureCode)->toBe(GatewayFailure::Declined->value);
});

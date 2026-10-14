<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Gateway\CancelResult;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Payments\Domain\Gateway\OffSessionRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentResult;
use App\Modules\Payments\Domain\Gateway\PaymentIntentStatus;
use App\Modules\Payments\Domain\Payment\GatewayWouldNotCancel;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedGateway;

uses(RefreshesSchema::class);

/**
 * HUMAN-QUEUE #30 és a dunning maradék rése. Egy újrapróbálás lemondja a
 * régi intentet a szolgáltatónál: különben egy nyitva hagyott fizetési oldalon
 * az is megerősíthető, és a vevő kétszer fizet. Egy portálról indított,
 * elutasított fizetés pedig nem égethet dunning-fokot kártyakérdezés nélkül.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
    $this->customer = untaxed_customer(app(Customers::class)->create('Fizető Kft.')->id);
    $subscription = app(Subscriptions::class)->create($this->customer, $version->id, 'HUF');
    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'fizetve');
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());
    $this->documentId = (string) DB::table('billing_documents')->value('id');
    app(BillingDocuments::class)->finalize($this->documentId);

    $this->gateway = new ScriptedGateway(app(NullGateway::class));
    app()->instance(NullGateway::class, $this->gateway);

    $this->payments = app(Payments::class);
    $this->method = $this->payments->storePaymentMethod($this->customer, 'pm_teszt', 'visa', '4242');
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');
});

afterEach(fn () => Carbon::setTestNow());

function declined(string $reference, Money $amount): PaymentIntentResult
{
    return new PaymentIntentResult($reference, PaymentIntentStatus::RequiresPaymentMethod, $amount, failureCode: 'insufficient_funds');
}

/** Egy off-session elutasítás: a fizetés `requires_payment_method` állapotban marad. */
function declined_off_session(): string
{
    test()->gateway->onOffSession = fn (OffSessionRequest $r) => declined('pi_regi', $r->amount);
    $payment = test()->payments->chargeOffSession(test()->documentId, test()->method->id);
    test()->gateway->onOffSession = null;

    expect($payment->state)->toBe(PaymentState::RequiresPaymentMethod);

    return $payment->id;
}

it('az újrapróbálás előbb lemondja a régi intentet a szolgáltatónál', function () {
    $paymentId = declined_off_session();

    $retried = $this->payments->retryWith($paymentId, $this->method->id);

    expect($retried->state)->toBe(PaymentState::Succeeded)
        ->and(array_column($this->gateway->cancels, 0))->toBe(['pi_regi'])
        ->and($this->gateway->offSession)->toHaveCount(2);
});

it('ha a régi intent közben sikerült, azt rendezi, és nem terhel másodszor', function () {
    $paymentId = declined_off_session();
    $this->gateway->onCancel = fn (string $reference) => new CancelResult($reference, PaymentIntentStatus::Succeeded);

    $retried = $this->payments->retryWith($paymentId, $this->method->id);

    expect($retried->state)->toBe(PaymentState::Succeeded)
        ->and($this->gateway->offSession)->toHaveCount(1)
        ->and(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('paid')
        ->and(DB::table('payment_attempts')->where('gateway_reference', 'pi_regi')->value('state'))->toBe('succeeded');
});

it('ha a régi intent nem mondható le, nem indít második élő intentet, és a foglalást pontosan visszaadja', function () {
    $paymentId = declined_off_session();
    $before = (array) DB::table('payments')->where('id', $paymentId)->first(['state', 'payment_method_id', 'mandate_id', 'failure_code', 'gateway_reference']);

    // Másik kártyával és mandátummal próbál: a visszaadásnak azokat is vissza kell írnia.
    $other = $this->payments->storePaymentMethod($this->customer, 'pm_masik', 'mastercard', '5555');
    $this->payments->acceptMandate($other->id, 'v1', 'Hozzájárulok.', 'HU');
    $this->gateway->onCancel = fn (string $reference) => new CancelResult($reference, PaymentIntentStatus::Processing);

    expect(fn () => $this->payments->retryWith($paymentId, $other->id))->toThrow(GatewayWouldNotCancel::class);

    expect($this->gateway->offSession)->toHaveCount(1)
        ->and((array) DB::table('payments')->where('id', $paymentId)->first(['state', 'payment_method_id', 'mandate_id', 'failure_code', 'gateway_reference']))->toBe($before);
});

it('ha a lemondás maga hibát dob, a foglalás akkor is visszaáll', function () {
    $paymentId = declined_off_session();
    $this->gateway->onCancel = fn () => throw new RuntimeException('a fiók letiltva');

    expect(fn () => $this->payments->retryWith($paymentId, $this->method->id))->toThrow(RuntimeException::class);

    expect(DB::table('payments')->where('id', $paymentId)->value('state'))->toBe('requires_payment_method')
        ->and(DB::table('payments')->where('id', $paymentId)->value('gateway_reference'))->toBe('pi_regi');
});

it('a saját lemondásunk webhookja az új kísérlet közben NEM zárja le a fizetést — nincs második terhelés', function () {
    $paymentId = declined_off_session();

    // A Stripe a lemondásra azonnal `payment_intent.canceled` eseményt küld;
    // itt a szolgáltatói hívás közben, szinkron dolgozzuk fel.
    $this->gateway->onOffSession = function (OffSessionRequest $r) {
        $this->gateway->onFind = fn (string $reference, Money $expected) => new PaymentIntentResult($reference, PaymentIntentStatus::Canceled, $expected);
        $this->payments->syncFromProvider('pi_regi', GatewayObjectKind::PaymentIntent);
        $this->gateway->onFind = null;

        return new PaymentIntentResult('pi_uj', PaymentIntentStatus::Succeeded, $r->amount);
    };

    $retried = $this->payments->retryWith($paymentId, $this->method->id);

    expect($retried->state)->toBe(PaymentState::Succeeded)
        ->and(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('paid')
        ->and(DB::table('payment_attempts')->where('gateway_reference', 'pi_regi')->value('state'))->toBe('canceled');
});

it('a portálon elutasított fizetés után a dunning-terhelés lemondja azt, és valódi off-session kísérletet indít', function () {
    // A vevő a portálon próbált fizetni, a kártyáját elutasították.
    $this->gateway->onCreate = fn (PaymentIntentRequest $r) => declined('pi_portal', $r->amount);
    $portal = $this->payments->payDocument($this->documentId, $this->method->id);
    $this->gateway->onCreate = null;

    expect($portal->state)->toBe(PaymentState::RequiresPaymentMethod)
        ->and($portal->mandateId)->toBeNull();

    // A dunning következő foka: régen a portálfizetést kapta vissza, kártya
    // megkérdezése nélkül — és egy fokot égetett.
    $charged = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    expect($charged->id)->not->toBe($portal->id)
        ->and($charged->state)->toBe(PaymentState::Succeeded)
        ->and($charged->mandateId)->not->toBeNull()
        ->and(array_column($this->gateway->cancels, 0))->toBe(['pi_portal'])
        ->and($this->gateway->offSession)->toHaveCount(1)
        ->and(DB::table('payments')->where('id', $portal->id)->value('state'))->toBe('canceled');
});

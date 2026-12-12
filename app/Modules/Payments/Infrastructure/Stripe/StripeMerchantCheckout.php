<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Payments\Domain\Gateway\ConfirmedSetup;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutReadback;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutRequest;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutSession;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutState;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Stripe Checkout on a MERCHANT'S connected account (Connect V4a, ADR 0012
 * 2., 7.): a direct charge — the platform's key with the `Stripe-Account`
 * header, so the PaymentIntent, the charge and the Stripe fee all live on the
 * merchant's account.
 *
 * The mandate (12.3) is shown as the hosted page's own text beside the pay
 * button (`custom_text[submit][message]`, at most 1200 characters per the API
 * reference). Not `consent_collection[terms_of_service]`: that one needs a
 * terms-of-service URL in the CONNECTED account's dashboard settings, which
 * ventPay neither sets nor can promise. ⚠️ Documentation-derived until the
 * sandbox (#150) shows it; whether the read-back echoes the message is not
 * documented, so a missing echo is not read as a different text.
 */
final class StripeMerchantCheckout
{
    /** The API's own limit for `custom_text[submit][message]`. */
    public const MANDATE_TEXT_LIMIT = 1200;

    /** The hosted Checkout page's host (Create a Session: `url`). */
    private const HOSTED_PAGE_HOST = 'checkout.stripe.com';

    private const SESSION = '/^cs_(test|live)_[A-Za-z0-9]{1,200}\z/';

    public function __construct(
        private readonly StripeClient $client,
        private readonly StripeAmountMapper $amounts,
        private readonly StripeErrorMapper $errors,
    ) {}

    public function create(MerchantCheckoutRequest $request): MerchantCheckoutSession
    {
        // The text is shown on the hosted page unless the guest already
        // accepted it on ventPay's own page (V4c) — then it is not repeated.
        if ($request->saveCard !== ($request->mandateText !== null || $request->consentOnVentPayPage)
            || ($request->consentOnVentPayPage && $request->mandateText !== null)) {
            throw new InvalidArgumentException('A saved card needs the mandate text or the guest\'s consent on ventPay\'s page, and only a saved card has either.');
        }

        if ($request->mandateText !== null && mb_strlen($request->mandateText) > self::MANDATE_TEXT_LIMIT) {
            throw new InvalidArgumentException('The mandate text is longer than the hosted page can show.');
        }

        $payload = [
            'mode' => 'payment',
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => strtolower($request->amount->currency->code),
                    'unit_amount' => $this->amounts->toStripe($request->amount),
                    'product_data' => ['name' => $request->description],
                ],
            ]],
            'success_url' => $request->successUrl,
            'cancel_url' => $request->cancelUrl,
            // Labels for whoever reads the merchant's dashboard. Never a
            // lookup key: an event is resolved by the session's own id
            // (ADR 0012 14., B1).
            'client_reference_id' => $request->paymentId,
            'metadata' => ['ventpay_merchant_payment' => $request->paymentId],
            'payment_intent_data' => array_filter([
                'metadata' => ['ventpay_merchant_payment' => $request->paymentId],
                // Zero is not sent at all (ADR 0012 2.).
                'application_fee_amount' => $request->platformFee->isZero() ? null : $this->amounts->toStripe($request->platformFee),
                'setup_future_usage' => $request->saveCard ? 'off_session' : null,
            ], fn (mixed $v): bool => $v !== null),
        ];

        if ($request->saveCard) {
            // The card is attached to a customer on the MERCHANT'S account:
            // the one already known there, or one Checkout creates.
            if ($request->customerReference !== null) {
                $payload['customer'] = $request->customerReference;
            } else {
                $payload['customer_creation'] = 'always';
            }

            if ($request->mandateText !== null) {
                $payload['custom_text'] = ['submit' => ['message' => $request->mandateText]];
            }
        }

        $body = $this->client->post('checkout/sessions', $payload, 'merchant-checkout', $request->idempotencyKey, $request->accountReference);
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            throw GatewayCallFailed::because('open a merchant checkout', $failure);
        }

        $reference = is_string($body['id'] ?? null) ? $body['id'] : '';
        $url = is_string($body['url'] ?? null) ? $body['url'] : '';

        // Only the provider's own hosted page goes behind ventPay's `/r/` link.
        if (preg_match(self::SESSION, $reference) !== 1 || ! self::isHostedPage($url)) {
            throw GatewayCallFailed::because('open a merchant checkout', GatewayFailure::TemporarilyUnavailable);
        }

        return new MerchantCheckoutSession(
            reference: $reference,
            url: $url,
            expiresAt: is_int($body['expires_at'] ?? null) ? Carbon::createFromTimestampUTC($body['expires_at']) : Carbon::now()->addDay(),
        );
    }

    private static function isHostedPage(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'https'
            && ($parts['host'] ?? null) === self::HOSTED_PAGE_HOST
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port']);
    }

    /**
     * `POST /v1/checkout/sessions/{id}/expire` on the merchant's account
     * (V4c). Only an open session can be expired; a refusal is not trusted
     * to say why — the session is read back, and its own state answers. No
     * answer, or a read that fails, propagates: the caller opens nothing.
     */
    public function expire(string $accountReference, string $reference, string $idempotencyKey): MerchantCheckoutState
    {
        if (preg_match(self::SESSION, $reference) !== 1) {
            throw new InvalidArgumentException('Not a checkout-session reference.');
        }

        $body = $this->client->post("checkout/sessions/{$reference}/expire", [], 'merchant-checkout-expire', $idempotencyKey, $accountReference);
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure === GatewayFailure::TemporarilyUnavailable) {
            throw GatewayCallFailed::because('expire a merchant checkout', $failure);
        }

        if ($failure === null && ($body['id'] ?? null) === $reference && ($body['status'] ?? null) === 'expired') {
            return MerchantCheckoutState::Expired;
        }

        return $this->retrieve($accountReference, $reference)->state;
    }

    public function retrieve(string $accountReference, string $reference): MerchantCheckoutReadback
    {
        if (preg_match(self::SESSION, $reference) !== 1) {
            throw new InvalidArgumentException('Not a checkout-session reference.');
        }

        $body = $this->client->get("checkout/sessions/{$reference}", [
            'expand' => ['payment_intent', 'payment_intent.payment_method'],
        ], $accountReference);

        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            throw GatewayCallFailed::because('read a merchant checkout', $failure);
        }

        if (($body['id'] ?? null) !== $reference || ! is_int($body['amount_total'] ?? null) || ! is_string($body['currency'] ?? null)) {
            throw GatewayCallFailed::unanswered('read a merchant checkout');
        }

        $intent = is_array($body['payment_intent'] ?? null) ? $body['payment_intent'] : null;
        $intentStatus = is_string($intent['status'] ?? null) ? $intent['status'] : null;
        $error = is_array($intent['last_payment_error'] ?? null) ? $intent['last_payment_error'] : null;

        $state = match (true) {
            ($body['status'] ?? null) === 'expired' => MerchantCheckoutState::Expired,
            ($body['status'] ?? null) !== 'complete' => MerchantCheckoutState::Open,
            ($body['payment_status'] ?? null) === 'paid' && $intentStatus === 'succeeded' => MerchantCheckoutState::Paid,
            $intentStatus === 'requires_payment_method' || $intentStatus === 'canceled' => MerchantCheckoutState::Failed,
            default => MerchantCheckoutState::Processing,
        };

        $customText = is_array($body['custom_text'] ?? null) ? $body['custom_text'] : [];
        $submit = is_array($customText['submit'] ?? null) ? $customText['submit'] : [];

        return new MerchantCheckoutReadback(
            reference: $reference,
            // Asked on this account; the read answered for it.
            accountReference: $accountReference,
            livemode: ($body['livemode'] ?? null) === true,
            state: $state,
            amount: $this->amounts->fromStripe($body['amount_total'], strtoupper($body['currency'])),
            intentReference: is_string($intent['id'] ?? null) ? $intent['id'] : null,
            chargeReference: is_string($intent['latest_charge'] ?? null) ? $intent['latest_charge'] : null,
            customerReference: is_string($body['customer'] ?? null) ? $body['customer'] : null,
            savedCard: $state === MerchantCheckoutState::Paid ? $this->savedCard($intent, $body) : null,
            shownMandateText: is_string($submit['message'] ?? null) ? $submit['message'] : null,
            failure: $state === MerchantCheckoutState::Failed
                ? $this->errors->map(
                    is_string($error['type'] ?? null) ? $error['type'] : null,
                    is_string($error['code'] ?? null) ? $error['code'] : null,
                    is_string($error['decline_code'] ?? null) ? $error['decline_code'] : null,
                )
                : null,
        );
    }

    /**
     * The card, as the provider says it was kept: only when the intent was set
     * up for off-session use AND the method is attached to the session's
     * customer. Brand, last four and expiry — never more (2nd prohibition).
     *
     * @param  array<string, mixed>|null  $intent
     * @param  array<string, mixed>  $session
     */
    private function savedCard(?array $intent, array $session): ?ConfirmedSetup
    {
        if ($intent === null) {
            return null;
        }

        $method = is_array($intent['payment_method'] ?? null) ? $intent['payment_method'] : null;
        $card = is_array($method['card'] ?? null) ? $method['card'] : null;
        $customer = is_string($session['customer'] ?? null) ? $session['customer'] : null;

        if (($intent['setup_future_usage'] ?? null) !== 'off_session'
            || $method === null || $card === null || $customer === null
            || ($method['customer'] ?? null) !== $customer
            || ! is_string($method['id'] ?? null)) {
            return null;
        }

        return new ConfirmedSetup(
            reference: (string) ($intent['id'] ?? ''),
            succeeded: true,
            offSession: true,
            customerReference: $customer,
            paymentMethodToken: $method['id'],
            brand: is_string($card['brand'] ?? null) ? $card['brand'] : null,
            lastFour: is_string($card['last4'] ?? null) ? $card['last4'] : null,
            mandateReference: null,
            country: is_string($card['country'] ?? null) ? $card['country'] : null,
            expMonth: is_int($card['exp_month'] ?? null) ? $card['exp_month'] : null,
            expYear: is_int($card['exp_year'] ?? null) ? $card['exp_year'] : null,
        );
    }
}

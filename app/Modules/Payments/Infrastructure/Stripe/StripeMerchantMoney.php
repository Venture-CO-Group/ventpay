<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\MerchantChargeRequest;
use App\Modules\Payments\Domain\Gateway\MerchantIntentReadback;
use App\Modules\Payments\Domain\Gateway\MerchantIntentState;
use App\Modules\Payments\Domain\Gateway\MerchantRefundReadback;
use App\Modules\Payments\Domain\Gateway\MerchantRefundRequest;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundReason;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use InvalidArgumentException;

/**
 * Off-session charges and refunds on a MERCHANT'S connected account (Connect
 * V4b, ADR 0012 2.): the platform's key with the `Stripe-Account` header, so
 * the PaymentIntent, the charge and the refund all live on the merchant's
 * account.
 *
 * The off-session charge is ONE call — created and confirmed with
 * `off_session=true` ([Direct charges on multiple accounts]) — so one key
 * covers it. A card refusal arrives as an error carrying the intent
 * (`error.payment_intent`): that is an answer, not a failure to answer. An
 * off-session `authentication_required` leaves the intent in
 * `requires_payment_method` (recorded on the platform's own account,
 * HUMAN-QUEUE #21); the refusal's reason, not the status, says the guest is
 * the cure.
 *
 * ⚠️ Documentation-derived until the sandbox (#150) shows it
 * (`tests/Fixtures/stripe/connect/README.md`).
 */
final class StripeMerchantMoney
{
    private const INTENT = '/^pi_[A-Za-z0-9]{1,200}\z/';

    private const CHARGE = '/^(ch|py)_[A-Za-z0-9]{1,200}\z/';

    private const REFUND = '/^(re|pyr)_[A-Za-z0-9]{1,200}\z/';

    private const CUSTOMER = '/^cus_[A-Za-z0-9]{1,200}\z/';

    private const METHOD = '/^(pm|card|src)_[A-Za-z0-9]{1,200}\z/';

    /** The most refunds one charge's list is read through: a ceiling, not a page. */
    private const LIST_PAGES = 10;

    public function __construct(
        private readonly StripeClient $client,
        private readonly StripeAmountMapper $amounts,
        private readonly StripeErrorMapper $errors,
        private readonly TenantContext $tenants,
    ) {}

    public function charge(MerchantChargeRequest $request): MerchantIntentReadback
    {
        if (preg_match(self::CUSTOMER, $request->customerReference) !== 1 || preg_match(self::METHOD, $request->paymentMethodReference) !== 1) {
            throw new InvalidArgumentException('Not a customer and saved-card reference of this provider.');
        }

        $payload = [
            'amount' => $this->amounts->toStripe($request->amount),
            'currency' => $this->amounts->currencyFor($request->amount),
            'customer' => $request->customerReference,
            'payment_method' => $request->paymentMethodReference,
            // One call, not create-then-confirm: two calls are two keys and a
            // window where the first worked and the second did not.
            'confirm' => 'true',
            // Merchant-initiated under the guest's mandate (12.3): the guest
            // is not here to answer a challenge.
            'off_session' => 'true',
            // A label for the merchant's dashboard; never a lookup key (B1).
            'metadata' => ['ventpay_merchant_payment' => $request->paymentId],
        ];

        if (! $request->platformFee->isZero()) {
            // Zero is not sent at all (ADR 0012 2.).
            $payload['application_fee_amount'] = $this->amounts->toStripe($request->platformFee);
        }

        $body = $this->client->post('payment_intents', $payload, 'merchant-charge', $request->idempotencyKey, $request->accountReference);
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            /** @var array<string, mixed> $error */
            $error = $body['error'];
            $intent = is_array($error['payment_intent'] ?? null) ? $error['payment_intent'] : null;

            if ($intent !== null && is_string($intent['id'] ?? null) && preg_match(self::INTENT, $intent['id']) === 1) {
                // A refusal of THIS charge, with the intent it left behind.
                return $this->intent($intent, $request->accountReference, $failure);
            }

            throw $this->failed('charge a saved card', $failure);
        }

        return $this->intent($body, $request->accountReference, null);
    }

    public function retrieveIntent(string $accountReference, string $reference): MerchantIntentReadback
    {
        if (preg_match(self::INTENT, $reference) !== 1) {
            throw new InvalidArgumentException('Not a payment-intent reference.');
        }

        $body = $this->client->get("payment_intents/{$reference}", [], $accountReference);
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            throw GatewayCallFailed::because('read a merchant charge', $failure);
        }

        $read = $this->intent($body, $accountReference, null);

        if ($read->reference !== $reference) {
            throw GatewayCallFailed::unanswered('read a merchant charge');
        }

        return $read;
    }

    public function refund(MerchantRefundRequest $request): MerchantRefundReadback
    {
        if (preg_match(self::INTENT, $request->intentReference) !== 1) {
            throw new InvalidArgumentException('Not a payment-intent reference.');
        }

        $payload = [
            'payment_intent' => $request->intentReference,
            'amount' => $this->amounts->toStripe($request->amount),
            'metadata' => ['ventpay_merchant_refund' => $request->refundId],
        ];

        if ($request->reason !== null) {
            $payload['reason'] = self::reason($request->reason);
        }

        if ($request->refundPlatformFee) {
            // The fee's proportional part goes back with the charge (ADR 0012
            // 2., HUMAN-QUEUE #153 (d)); asked only when there is a fee.
            $payload['refund_application_fee'] = 'true';
        }

        $body = $this->client->post('refunds', $payload, 'merchant-refund', $request->idempotencyKey, $request->accountReference);
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            throw $this->failed('refund a merchant payment', $failure);
        }

        return $this->refundFrom($body, $request->accountReference);
    }

    public function retrieveRefund(string $accountReference, string $reference): MerchantRefundReadback
    {
        if (preg_match(self::REFUND, $reference) !== 1) {
            throw new InvalidArgumentException('Not a refund reference.');
        }

        $body = $this->client->get("refunds/{$reference}", [], $accountReference);
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            throw GatewayCallFailed::because('read a merchant refund', $failure);
        }

        $read = $this->refundFrom($body, $accountReference);

        if ($read->reference !== $reference) {
            throw GatewayCallFailed::unanswered('read a merchant refund');
        }

        return $read;
    }

    /**
     * @return list<MerchantRefundReadback>
     */
    public function listChargeRefunds(string $accountReference, string $chargeReference): array
    {
        if (preg_match(self::CHARGE, $chargeReference) !== 1) {
            throw new InvalidArgumentException('Not a charge reference.');
        }

        $refunds = [];
        $after = null;

        for ($page = 0; $page < self::LIST_PAGES; $page++) {
            $body = $this->client->get('refunds', array_filter([
                'charge' => $chargeReference,
                'limit' => 100,
                'starting_after' => $after,
            ], fn (mixed $v): bool => $v !== null), $accountReference);
            $failure = $this->client->failureIn($body, $this->errors);

            if ($failure !== null) {
                throw GatewayCallFailed::because('list a merchant charge\'s refunds', $failure);
            }

            if (($body['object'] ?? null) !== 'list' || ! is_array($body['data'] ?? null)) {
                throw GatewayCallFailed::unanswered('list a merchant charge\'s refunds');
            }

            foreach ($body['data'] as $refund) {
                if (! is_array($refund)) {
                    throw GatewayCallFailed::unanswered('list a merchant charge\'s refunds');
                }

                $read = $this->refundFrom($refund, $accountReference);

                // Only this charge's: a list is the provider's word about it.
                if ($read->chargeReference !== $chargeReference) {
                    throw GatewayCallFailed::unanswered('list a merchant charge\'s refunds');
                }

                $refunds[] = $read;
                $after = $read->reference;
            }

            if (($body['has_more'] ?? false) !== true) {
                return $refunds;
            }
        }

        // Incomplete is not "complete": the caller decides on the whole list.
        throw GatewayCallFailed::unanswered('list a merchant charge\'s refunds');
    }

    public function detach(string $accountReference, string $reference, string $idempotencyKey): void
    {
        if (preg_match(self::METHOD, $reference) !== 1) {
            throw new InvalidArgumentException('Not a saved-card reference.');
        }

        $body = $this->client->post("payment_methods/{$reference}/detach", [], 'merchant-card-detach', $idempotencyKey, $accountReference);
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            throw $this->failed('detach a saved card', $failure);
        }
    }

    /**
     * @param  array<string, mixed>  $intent
     */
    private function intent(array $intent, string $accountReference, ?GatewayFailure $refusal): MerchantIntentReadback
    {
        $id = $intent['id'] ?? null;
        $status = $intent['status'] ?? null;

        if (! is_string($id) || preg_match(self::INTENT, $id) !== 1 || ! is_string($status)
            || ! is_int($intent['amount'] ?? null) || ! is_string($intent['currency'] ?? null)) {
            throw GatewayCallFailed::unanswered('say what became of a merchant charge');
        }

        $error = is_array($intent['last_payment_error'] ?? null) ? $intent['last_payment_error'] : null;
        $failure = $refusal ?? ($error === null ? null : $this->errors->map(
            is_string($error['type'] ?? null) ? $error['type'] : null,
            is_string($error['code'] ?? null) ? $error['code'] : null,
            is_string($error['decline_code'] ?? null) ? $error['decline_code'] : null,
        ));

        $state = match ($status) {
            'succeeded' => MerchantIntentState::Succeeded,
            'requires_action' => MerchantIntentState::RequiresAction,
            'canceled' => MerchantIntentState::Canceled,
            'requires_payment_method' => $failure === GatewayFailure::AuthenticationRequired
                ? MerchantIntentState::RequiresAction
                : MerchantIntentState::Failed,
            // `processing`, and the states an automatic capture passes through.
            default => MerchantIntentState::Processing,
        };

        return new MerchantIntentReadback(
            reference: $id,
            // Asked on this account; the answer is for it.
            accountReference: $accountReference,
            livemode: ($intent['livemode'] ?? null) === true,
            state: $state,
            amount: $this->amounts->fromStripe($intent['amount'], strtoupper($intent['currency'])),
            chargeReference: is_string($intent['latest_charge'] ?? null) && preg_match(self::CHARGE, $intent['latest_charge']) === 1 ? $intent['latest_charge'] : null,
            failure: in_array($state, [MerchantIntentState::Failed, MerchantIntentState::RequiresAction], true) ? $failure : null,
        );
    }

    /**
     * @param  array<string, mixed>  $refund
     */
    private function refundFrom(array $refund, string $accountReference): MerchantRefundReadback
    {
        $id = $refund['id'] ?? null;

        if (! is_string($id) || preg_match(self::REFUND, $id) !== 1
            || ! is_int($refund['amount'] ?? null) || ! is_string($refund['currency'] ?? null) || ! is_string($refund['status'] ?? null)) {
            throw GatewayCallFailed::unanswered('say what became of a merchant refund');
        }

        $charge = $refund['charge'] ?? null;

        return new MerchantRefundReadback(
            reference: $id,
            accountReference: $accountReference,
            // The Refund object has no `livemode`: the world is the one of the
            // key it was read with — a test key cannot read a live object.
            livemode: $this->tenants->has() && $this->tenants->mode()->isLive(),
            chargeReference: is_string($charge) && preg_match(self::CHARGE, $charge) === 1 ? $charge : null,
            amount: $this->amounts->fromStripe($refund['amount'], strtoupper($refund['currency'])),
            status: match ($refund['status']) {
                'succeeded' => MerchantRefundStatus::Succeeded,
                'failed' => MerchantRefundStatus::Failed,
                'canceled' => MerchantRefundStatus::Canceled,
                // `pending`, `requires_action`: the money has not settled.
                default => MerchantRefundStatus::Pending,
            },
        );
    }

    /**
     * No readable answer, or one that is not the provider's decision, is "we
     * do not know" — the operation may have happened; anything else is the
     * provider's refusal.
     */
    private function failed(string $operation, GatewayFailure $failure): GatewayCallFailed
    {
        return in_array($failure, [GatewayFailure::TemporarilyUnavailable, GatewayFailure::Unknown], true)
            ? GatewayCallFailed::unanswered($operation)
            : GatewayCallFailed::because($operation, $failure);
    }

    private static function reason(MerchantRefundReason $reason): string
    {
        return match ($reason) {
            MerchantRefundReason::CustomerRequest, MerchantRefundReason::AppointmentCanceledByMerchant => 'requested_by_customer',
            MerchantRefundReason::Duplicate => 'duplicate',
            MerchantRefundReason::SuspectedFraud => 'fraudulent',
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\GatewayRequestNotSent;
use App\Modules\Payments\Domain\Gateway\MerchantChargeRequest;
use App\Modules\Payments\Domain\Gateway\MerchantDisputeReadback;
use App\Modules\Payments\Domain\Gateway\MerchantIntentReadback;
use App\Modules\Payments\Domain\Gateway\MerchantIntentState;
use App\Modules\Payments\Domain\Gateway\MerchantRefundReadback;
use App\Modules\Payments\Domain\Gateway\MerchantRefundRequest;
use App\Modules\Payments\Domain\MerchantPayment\DisputeReasonCode;
use App\Modules\Payments\Domain\MerchantPayment\MerchantDisputeStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundReason;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\Config;
use Throwable;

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

    /** `du_…` is what the sandbox issues (HUMAN-QUEUE #21); `dp_…` the older documented shape. */
    private const DISPUTE = '/^(du|dp)_[A-Za-z0-9]{1,200}\z/';

    /**
     * The provider's dispute reasons in ventPay's closed list (ADR 0012 13.:
     * `reason_code`, never the provider's code). A reason this table has no
     * reading for is still a real dispute: `other`, not a refusal.
     *
     * @var array<string, DisputeReasonCode>
     */
    private const DISPUTE_REASONS = [
        'fraudulent' => DisputeReasonCode::Fraudulent,
        'product_not_received' => DisputeReasonCode::NotReceived,
        'product_unacceptable' => DisputeReasonCode::NotAsDescribed,
        'duplicate' => DisputeReasonCode::Duplicate,
        'subscription_canceled' => DisputeReasonCode::Canceled,
        'credit_not_processed' => DisputeReasonCode::CreditNotProcessed,
        'unrecognized' => DisputeReasonCode::Unrecognized,
    ];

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
            throw new GatewayRequestNotSent('Not a customer and saved-card reference of this provider.');
        }

        $payload = [
            'amount' => $this->notSent(fn (): int => $this->amounts->toStripe($request->amount)),
            'currency' => $this->notSent(fn (): string => $this->amounts->currencyFor($request->amount)),
            'customer' => $request->customerReference,
            'payment_method' => $request->paymentMethodReference,
            // One call, not create-then-confirm: two calls are two keys and a
            // window where the first worked and the second did not.
            'confirm' => 'true',
            // A label for the merchant's dashboard; never a lookup key (B1).
            'metadata' => ['ventpay_merchant_payment' => $request->paymentId],
        ];

        if ($request->guestPresent) {
            // V6b: the guest is on ventPay's page with a card just cloned and
            // attached. A customer-present charge — it may be challenged — that
            // also sets the card up for the mandate's later off-session ones.
            // `card` only: a redirect-based method has nowhere to return to.
            $payload['setup_future_usage'] = 'off_session';
            $payload['payment_method_types'] = ['card'];
            // 3-D Secure asked for on this first charge (review): the guest is here to
            // answer it, and a card saved for later charges is better saved with it.
            $payload['payment_method_options'] = ['card' => ['request_three_d_secure' => 'any']];
            // The challenge happens on the provider's page and comes back to ventPay's.
            if ($request->returnUrl !== null) {
                $payload['return_url'] = $request->returnUrl;
            }
        } else {
            // Merchant-initiated under the guest's mandate (12.3): the guest
            // is not here to answer a challenge.
            $payload['off_session'] = 'true';
        }

        if (! $request->platformFee->isZero()) {
            // Zero is not sent at all (ADR 0012 2.).
            $payload['application_fee_amount'] = $this->notSent(fn (): int => $this->amounts->toStripe($request->platformFee));
        }

        // The client's own checks (the tenant's account on record, the
        // key's world, the account's shape) run before anything leaves.
        $this->notSent(fn () => $this->client->assertSendable($request->accountReference));
        $body = $this->client->post('payment_intents', $payload, 'merchant-charge', $request->idempotencyKey, $request->accountReference);
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null && self::keyConflict($body)) {
            // The key is in use or was used with other parameters: the
            // provider did not decide about the CHARGE (S1).
            throw GatewayCallFailed::unanswered('charge a saved card');
        }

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
            throw new GatewayRequestNotSent('Not a payment-intent reference.');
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
            throw new GatewayRequestNotSent('Not a payment-intent reference.');
        }

        $payload = [
            'payment_intent' => $request->intentReference,
            'amount' => $this->notSent(fn (): int => $this->amounts->toStripe($request->amount)),
            'metadata' => ['ventpay_merchant_refund' => $request->refundId],
        ];

        $reason = $request->reason === null ? null : self::reason($request->reason);

        if ($reason !== null) {
            $payload['reason'] = $reason;
        }

        if ($request->refundPlatformFee) {
            // The fee's proportional part goes back with the charge (ADR 0012
            // 2., HUMAN-QUEUE #153 (d)); asked only when there is a fee.
            $payload['refund_application_fee'] = 'true';
        }

        // The client's own checks (the tenant's account on record, the
        // key's world, the account's shape) run before anything leaves.
        $this->notSent(fn () => $this->client->assertSendable($request->accountReference));
        $body = $this->client->post('refunds', $payload, 'merchant-refund', $request->idempotencyKey, $request->accountReference);
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null && self::keyConflict($body)) {
            throw GatewayCallFailed::unanswered('refund a merchant payment');
        }

        if ($failure !== null) {
            throw $this->failed('refund a merchant payment', $failure);
        }

        return $this->refundFrom($body, $request->accountReference);
    }

    public function retrieveRefund(string $accountReference, string $reference): MerchantRefundReadback
    {
        if (preg_match(self::REFUND, $reference) !== 1) {
            throw new GatewayRequestNotSent('Not a refund reference.');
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
            throw new GatewayRequestNotSent('Not a charge reference.');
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
            throw new GatewayRequestNotSent('Not a saved-card reference.');
        }

        // The client's own checks (the tenant's account on record, the
        // key's world, the account's shape) run before anything leaves.
        $this->notSent(fn () => $this->client->assertSendable($accountReference));
        $body = $this->client->post("payment_methods/{$reference}/detach", [], 'merchant-card-detach', $idempotencyKey, $accountReference);
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            throw $this->failed('detach a saved card', $failure);
        }
    }

    public function cancelIntent(string $accountReference, string $reference, string $idempotencyKey): void
    {
        if (preg_match(self::INTENT, $reference) !== 1) {
            throw new GatewayRequestNotSent('Not a payment-intent reference.');
        }

        // The client's own checks (the tenant's account on record, the
        // key's world, the account's shape) run before anything leaves.
        $this->notSent(fn () => $this->client->assertSendable($accountReference));
        $body = $this->client->post("payment_intents/{$reference}/cancel", [], 'merchant-intent-cancel', $idempotencyKey, $accountReference);
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            throw $this->failed('cancel a merchant charge', $failure);
        }
    }

    /**
     * An idempotency conflict — the key in use by a request still running,
     * or used with other parameters — is not the provider's decision about
     * the money: the first request's outcome is still the one that counts.
     *
     * @param  array<string, mixed>  $body
     */
    private static function keyConflict(array $body): bool
    {
        $error = is_array($body['error'] ?? null) ? $body['error'] : [];

        return ($error['type'] ?? null) === 'idempotency_error'
            || ($error['code'] ?? null) === 'idempotency_key_in_use';
    }

    /**
     * Building the request: a failure here means nothing left.
     *
     * @template T
     *
     * @param  callable(): T  $build
     * @return T
     */
    private function notSent(callable $build): mixed
    {
        try {
            return $build();
        } catch (Throwable $e) {
            throw new GatewayRequestNotSent($e->getMessage(), 0, $e);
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
            paymentMethodReference: self::methodOf($intent['payment_method'] ?? null),
            paymentLabel: self::labelOf($intent['metadata'] ?? null),
            nextActionUrl: $this->challengeOf($intent['next_action'] ?? null),
        );
    }

    /**
     * The card a charge used — the provider's plain id, or the expanded object's.
     * Anything that is not a card reference is no answer, not a guess.
     */
    /**
     * The bank's challenge page, named by the intent. Only an https address on a host of the
     * configured list (`ventpay.connect.challenge_hosts`) is one: ventPay hands the guest to it,
     * so a provider answer naming anything else is no next step — the sweeper ends the attempt.
     */
    private function challengeOf(mixed $action): ?string
    {
        $url = is_array($action) && is_array($action['redirect_to_url'] ?? null) ? ($action['redirect_to_url']['url'] ?? null) : null;

        if (! is_string($url) || strlen($url) > 2048 || ! str_starts_with($url, 'https://')) {
            return null;
        }

        $parts = parse_url($url);
        $host = is_array($parts) && ($parts['host'] ?? null) !== null && ! isset($parts['user']) && ! isset($parts['pass']) ? strtolower($parts['host']) : null;

        /** @var list<string> $allowed */
        $allowed = array_map('strtolower', (array) Config::get('ventpay.connect.challenge_hosts', []));

        return $host !== null && in_array($host, $allowed, true) ? $url : null;
    }

    private static function labelOf(mixed $metadata): ?string
    {
        $label = is_array($metadata) ? ($metadata['ventpay_merchant_payment'] ?? null) : null;

        return is_string($label) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $label) === 1 ? $label : null;
    }

    private static function methodOf(mixed $method): ?string
    {
        $id = is_array($method) ? ($method['id'] ?? null) : $method;

        return is_string($id) && preg_match(self::METHOD, $id) === 1 ? $id : null;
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
     * A dispute on the merchant's account, read with the `Stripe-Account`
     * header (V4c, ADR 0012 2.: the dispute lives on the merchant's account).
     *
     * The status in ventPay's words: a `warning_*` is an INQUIRY — no money
     * moved, and it may never become a chargeback; `warning_closed` ends one
     * without a chargeback, which is `won` here (nothing was taken), with
     * `fundsWithdrawn` false to tell it from a recovered chargeback. A status
     * this mapping has no reading for is not guessed: the answer is
     * unreadable, and the event is retried.
     */
    public function retrieveDispute(string $accountReference, string $reference): MerchantDisputeReadback
    {
        if (preg_match(self::DISPUTE, $reference) !== 1) {
            throw new GatewayRequestNotSent('Not a dispute reference.');
        }

        $body = $this->client->get("disputes/{$reference}", [], $accountReference);
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            throw $this->failed('read a merchant dispute', $failure);
        }

        $stripeStatus = $body['status'] ?? null;
        $status = match ($stripeStatus) {
            'warning_needs_response', 'needs_response' => MerchantDisputeStatus::NeedsResponse,
            'warning_under_review', 'under_review' => MerchantDisputeStatus::UnderReview,
            'warning_closed', 'won' => MerchantDisputeStatus::Won,
            'lost' => MerchantDisputeStatus::Lost,
            default => null,
        };

        if (($body['id'] ?? null) === $reference && $status === null) {
            // A state ventPay has no word for (`prevented`, a new one): the
            // provider's answer, not a missing one — failed, not retried.
            throw GatewayCallFailed::because('read a merchant dispute', GatewayFailure::Unknown);
        }

        if (($body['id'] ?? null) !== $reference || $status === null
            || ! is_int($body['amount'] ?? null) || ! is_string($body['currency'] ?? null) || ! is_bool($body['livemode'] ?? null)) {
            throw GatewayCallFailed::unanswered('read a merchant dispute');
        }

        $charge = $body['charge'] ?? null;
        $evidence = is_array($body['evidence_details'] ?? null) ? $body['evidence_details'] : [];
        $reason = $body['reason'] ?? null;

        return new MerchantDisputeReadback(
            reference: $reference,
            accountReference: $accountReference,
            livemode: $body['livemode'],
            chargeReference: is_string($charge) && preg_match(self::CHARGE, $charge) === 1 ? $charge : null,
            amount: $this->amounts->fromStripe($body['amount'], strtoupper($body['currency'])),
            status: $status,
            reason: is_string($reason) ? (self::DISPUTE_REASONS[$reason] ?? DisputeReasonCode::Other) : DisputeReasonCode::Other,
            evidenceDueBy: is_int($evidence['due_by'] ?? null) ? new DateTimeImmutable('@'.$evidence['due_by']) : null,
            fundsWithdrawn: $this->withdrawn($body['balance_transactions'] ?? null),
            inquiry: str_starts_with($stripeStatus, 'warning_'),
        );
    }

    /**
     * Whether the provider ever took the disputed money from the merchant's
     * balance: a negative movement on the dispute's own balance transactions.
     */
    private function withdrawn(mixed $movements): bool
    {
        if (! is_array($movements)) {
            return false;
        }

        foreach ($movements as $movement) {
            if (is_array($movement) && is_int($movement['amount'] ?? null) && $movement['amount'] < 0) {
                return true;
            }
        }

        return false;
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

    private static function reason(MerchantRefundReason $reason): ?string
    {
        return match ($reason) {
            MerchantRefundReason::CustomerRequest => 'requested_by_customer',
            // The merchant's own decision: none of the provider's reasons says
            // it, and "requested by customer" would not be true.
            MerchantRefundReason::AppointmentCanceledByMerchant => null,
            MerchantRefundReason::Duplicate => 'duplicate',
            MerchantRefundReason::SuspectedFraud => 'fraudulent',
        };
    }
}

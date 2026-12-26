<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Payments\Domain\Contracts\ConnectEventSource;
use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Contracts\HostedCheckoutGateway;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Contracts\PayoutReporting;
use App\Modules\Payments\Domain\Gateway\AccountSessionRequest;
use App\Modules\Payments\Domain\Gateway\AccountSessionResult;
use App\Modules\Payments\Domain\Gateway\BalanceTransaction;
use App\Modules\Payments\Domain\Gateway\BalanceTransactionPage;
use App\Modules\Payments\Domain\Gateway\BalanceTransactionType;
use App\Modules\Payments\Domain\Gateway\CancelResult;
use App\Modules\Payments\Domain\Gateway\CheckoutSessionRequest;
use App\Modules\Payments\Domain\Gateway\CheckoutSessionResult;
use App\Modules\Payments\Domain\Gateway\CheckoutStatus;
use App\Modules\Payments\Domain\Gateway\ClonedPaymentMethod;
use App\Modules\Payments\Domain\Gateway\ClonePaymentMethodRequest;
use App\Modules\Payments\Domain\Gateway\ConfirmedSetup;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountRequest;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountState;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountUpdate;
use App\Modules\Payments\Domain\Gateway\DisputeResult;
use App\Modules\Payments\Domain\Gateway\EmbeddedComponentSources;
use App\Modules\Payments\Domain\Gateway\ExpectedPayout;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayCapabilities;
use App\Modules\Payments\Domain\Gateway\GatewayContradiction;
use App\Modules\Payments\Domain\Gateway\GatewayCustomerRequest;
use App\Modules\Payments\Domain\Gateway\GatewayEvent;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\MerchantChargeRequest;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutReadback;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutRequest;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutSession;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutState;
use App\Modules\Payments\Domain\Gateway\MerchantDisputeReadback;
use App\Modules\Payments\Domain\Gateway\MerchantIntentReadback;
use App\Modules\Payments\Domain\Gateway\MerchantRefundReadback;
use App\Modules\Payments\Domain\Gateway\MerchantRefundRequest;
use App\Modules\Payments\Domain\Gateway\OffSessionRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentResult;
use App\Modules\Payments\Domain\Gateway\PaymentIntentStatus;
use App\Modules\Payments\Domain\Gateway\RefundRequest;
use App\Modules\Payments\Domain\Gateway\RefundResult;
use App\Modules\Payments\Domain\Gateway\SetupIntentRequest;
use App\Modules\Payments\Domain\Gateway\SetupIntentResult;
use App\Modules\Payments\Domain\Gateway\UnsupportedAmount;
use App\Modules\Payments\Domain\Gateway\WebhookVerification;
use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Payments\Infrastructure\TestModeCapable;
use App\Modules\Platform\Domain\ConnectionOutcome;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\UnknownCurrency;
use App\Modules\Platform\Domain\ReadsPayloadDepth;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Stripe, behind the core's own interface.
 *
 * Nothing Stripe-shaped crosses back out: not a field name, not a status
 * string, not an error code. That is the seventh prohibition, and it is also
 * the only reason a second provider is an adapter rather than a rewrite.
 *
 * The HUF conversion (specifikáció 6.2) lives in {@see StripeAmountMapper} and
 * the refusal vocabulary in {@see StripeErrorMapper}; this class is the shape
 * of the conversation.
 */
final class StripeGateway implements ConnectEventSource, ConnectGateway, HostedCheckoutGateway, PaymentGateway, PayoutReporting, TestModeCapable
{
    use ReadsPayloadDepth;

    public static function configuredForTestMode(): bool
    {
        return StripeKeyGuard::isTestKey((string) Config::get('ventpay.payments.stripe.secret', ''));
    }

    public static function assertBootable(bool $live): void
    {
        StripeKeyGuard::assertBootable(
            $live,
            (string) Config::get('ventpay.payments.stripe.secret', ''),
            (string) Config::get('ventpay.payments.stripe.live_secret', ''),
        );
    }

    /** The provider's maximum, so a month takes as few round trips as it can. */
    private const BALANCE_PAGE = 100;

    public function __construct(
        private readonly StripeClient $client,
        private readonly StripeAmountMapper $amounts,
        private readonly StripeErrorMapper $errors,
        private readonly StripeWebhookVerifier $webhooks,
        private readonly StripeDisputeReasonMapper $disputeReasons,
        private readonly StripeConnect $connect,
        private readonly StripeMerchantCheckout $merchantCheckouts,
        private readonly StripeMerchantMoney $merchantMoney,
        private readonly StripeMerchantCards $merchantCards,
    ) {}

    public function capabilities(): GatewayCapabilities
    {
        // What this adapter actually implements, not what Stripe can do.
        // `delayed_capture` is a Stripe feature with no code here, and a
        // capability claimed without an implementation is a caller finding out
        // at the worst moment.
        //
        // `payout_reporting` used to be on that list of absences, and it was
        // wrong: `balanceTransactions()` below is fully implemented — it pages,
        // it expands sources, and the whole reconciliation runs on it. The list
        // denied a capability the adapter has. It could drift that far because
        // nothing in the application ever READ it: `capabilities()` was
        // declared by every adapter and required by nobody, so the declaration
        // was documentation, and documentation rots.
        return new GatewayCapabilities([
            'recurring', 'mit', 'three_ds', 'partial_refund', 'multi_currency',
            'payout_reporting', 'disputes', 'hosted_checkout', 'connect',
        ]);
    }

    public function createSetupIntent(SetupIntentRequest $request): SetupIntentResult
    {
        $payload = [
            'customer' => $request->customerReference,
            'usage' => 'off_session',
            'payment_method_types' => ['card'],
        ];

        if ($request->returnUrl !== null) {
            $payload['return_url'] = $request->returnUrl;
        }

        $body = $this->client->post('setup_intents', $payload, 'setup_intent', $request->idempotencyKey);

        return new SetupIntentResult(
            reference: $this->reference($body, 'setup_intent'),
            status: $this->status($body),
            clientSecret: $this->string($body, 'client_secret'),
        );
    }

    /**
     * No `expand` on this request, and the reason is worth the paragraph.
     *
     * The settlement moment would be useful here too — but this is an
     * idempotent POST, and the provider compares an incoming request's
     * parameters against the original's and refuses when they differ. A key
     * issued before a deployment and retried after it would come back as an
     * `idempotency_error`, which this adapter maps to a non-retryable refusal:
     * the payment ends permanently failed while the first request may well
     * have charged the customer.
     *
     * Versioning the idempotency key would avoid that refusal and buy
     * something worse — a fresh key is a *new* request to the provider, so the
     * retry of a call that already charged charges again.
     *
     * So the expansion lives on the read (findPaymentIntent), which is where
     * the moment actually matters: a synchronous confirm settles inside this
     * round trip, where our clock and the provider's differ by milliseconds. A
     * payment that settles later does so through a webhook, and that path
     * reads the expanded intent.
     */
    public function createPaymentIntent(PaymentIntentRequest $request): PaymentIntentResult
    {
        $payload = [
            'amount' => $this->amounts->toStripe($request->amount),
            'currency' => $this->amounts->currencyFor($request->amount),
            'customer' => $request->customerReference,
            'payment_method_types' => ['card'],
            'metadata' => ['ventpay_operation' => $this->operationHandle($request->idempotencyKey)],
        ];

        if ($request->paymentMethodToken !== null) {
            $payload['payment_method'] = $request->paymentMethodToken;
            $payload['confirm'] = 'true';
        }

        if ($request->description !== null) {
            $payload['description'] = $request->description;
        }

        $body = $this->client->post('payment_intents', $payload, 'payment_intent', $request->idempotencyKey);

        return $this->intentResult($body, $request->amount);
    }

    public function confirmOffSession(OffSessionRequest $request): PaymentIntentResult
    {
        // One call, not create-then-confirm: two calls mean two idempotency
        // keys and a window where the first succeeded and the second did not,
        // which is a charge nobody can find.
        $body = $this->client->post('payment_intents', [
            'amount' => $this->amounts->toStripe($request->amount),
            'currency' => $this->amounts->currencyFor($request->amount),
            'customer' => $request->customerReference,
            'payment_method' => $request->paymentMethodToken,
            'confirm' => 'true',
            // Merchant-initiated: the customer is not here to answer a
            // challenge, and saying so is what lets the issuer apply the
            // exemption the mandate was taken for.
            'off_session' => 'true',
            'metadata' => ['ventpay_operation' => $this->operationHandle($request->idempotencyKey)],
        ] + $this->mandateParameter($request->mandateReference), 'payment_intent', $request->idempotencyKey);

        return $this->intentResult($body, $request->amount);
    }

    /**
     * The `mandate` parameter, only when it names one of the provider's own.
     *
     * A card saved for off-session use carries its consent on the provider's
     * side without a separate mandate object — the saved card IS the mandate.
     * The consent record we keep has our own id, and quoting that to the
     * provider is a charge refused with "no such mandate": every renewal would
     * have failed on it. The provider's mandates have their own shape; anything
     * else stays home.
     *
     * @return array<string, string>
     */
    private function mandateParameter(string $reference): array
    {
        return preg_match('/^mandate_[A-Za-z0-9]+$/', $reference) === 1 ? ['mandate' => $reference] : [];
    }

    public function createCustomer(GatewayCustomerRequest $request): string
    {
        $payload = [
            // Our id, so the provider's dashboard can be read back to us. Not
            // the tenant's: the account already is the tenant.
            'metadata' => ['ventpay_customer' => $request->customerId],
        ];

        if ($request->email !== null) {
            $payload['email'] = $request->email;
        }

        $body = $this->client->post('customers', $payload, 'customer', $request->idempotencyKey);
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            throw GatewayCallFailed::because('create a customer', $failure);
        }

        return $this->customerReference($this->reference($body, 'customer'));
    }

    /**
     * Setup mode, card only, and our checkout's id on every object it makes.
     *
     * No Price, no line item, no provider-side subscription: ventPay is the
     * subscription engine, and the provider keeps the card (deploy-test-mode
     * D4).
     */
    public function createCheckoutSession(CheckoutSessionRequest $request): CheckoutSessionResult
    {
        // The terms, accepted on the page with a box the customer ticks
        // (HUMAN-QUEUE #113). Stripe's own sentence under the button says the
        // card is charged "in accordance with their terms" — these are those
        // terms, and the acceptance is what makes the two one statement.
        // Stripe refuses this unless the account has a terms URL in its
        // public details, so it is asked for only when one is configured.
        $terms = $request->termsText === null ? [] : [
            'consent_collection' => ['terms_of_service' => 'required'],
        ];
        $termsText = $request->termsText === null ? [] : [
            'terms_of_service_acceptance' => ['message' => $request->termsText],
        ];

        $body = $this->client->post('checkout/sessions', $terms + [
            'mode' => 'setup',
            'customer' => $this->customerReference($request->customerReference),
            'payment_method_types' => ['card'],
            'success_url' => $request->successUrl,
            'cancel_url' => $request->cancelUrl,
            'client_reference_id' => $request->checkoutId,
            'metadata' => ['ventpay_checkout' => $request->checkoutId],
            'setup_intent_data' => ['metadata' => ['ventpay_checkout' => $request->checkoutId]],
            // The consent the customer sees is the text we record as the
            // mandate, word for word: a dispute is answered with what was
            // shown, not with our paraphrase of the provider's wording.
            'custom_text' => ['submit' => ['message' => $request->consentText]] + $termsText,
            // Before the subscription stops waiting (24 h): a card saved in
            // the page's last hour would otherwise land on an expired one.
            'expires_at' => Carbon::now()->addHours(23)->getTimestamp(),
        ], 'checkout_session', $request->idempotencyKey);

        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            throw GatewayCallFailed::because('open a checkout', $failure);
        }

        $result = $this->checkoutResult($body);

        if ($result === null || $result->url === null) {
            throw GatewayCallFailed::because('open a checkout', GatewayFailure::TemporarilyUnavailable);
        }

        return $result;
    }

    public function findCheckoutSession(string $reference): ?CheckoutSessionResult
    {
        $body = $this->client->get('checkout/sessions/'.$this->assertShape($reference, 'cs'), []);

        if ($this->client->failureIn($body, $this->errors) !== null) {
            return null;
        }

        $result = $this->checkoutResult($body);

        if ($result !== null && $result->reference !== $reference) {
            throw GatewayContradiction::differentObject($reference, $result->reference);
        }

        return $result;
    }

    public function findSetup(string $reference): ?ConfirmedSetup
    {
        $body = $this->client->get('setup_intents/'.$this->assertShape($reference, 'seti'), [
            'expand' => ['payment_method'],
        ]);

        if ($this->client->failureIn($body, $this->errors) !== null) {
            return null;
        }

        $answered = $this->string($body, 'id');

        if ($answered === null) {
            return null;
        }

        if ($answered !== $reference) {
            throw GatewayContradiction::differentObject($reference, $answered);
        }

        $method = $body['payment_method'] ?? null;

        if (! is_array($method) || ($method['type'] ?? null) !== 'card') {
            // Only a card. The provider's card page offers whatever the
            // account has switched on — BLIK, Kakao Pay, Link — and every
            // charge here asks for `card`: a method of another kind, stored,
            // is a renewal refused a month later. Measured on the test
            // account, 2026-10-13. Apple Pay and Google Pay ARE `card` (with
            // `card.wallet`) and pass, rightly: they charge as cards.
            if (is_array($method)) {
                Log::warning('A payment method that is not a card was saved at the provider and is not used.', [
                    'setup' => $reference,
                    'type' => is_string($method['type'] ?? null) ? $method['type'] : null,
                ]);
            }

            $method = null;
        }

        $card = is_array($method) && is_array($method['card'] ?? null) ? $method['card'] : [];
        $lastFour = is_string($card['last4'] ?? null) && preg_match('/^\d{4}$/', $card['last4']) === 1 ? $card['last4'] : null;
        $brand = is_string($card['brand'] ?? null) ? substr($card['brand'], 0, 32) : null;
        // The issuing country (#107 (a)) — from the provider's answer about
        // the card, never from the page's metadata.
        $country = is_string($card['country'] ?? null) && preg_match('/^[A-Z]{2}$/', $card['country']) === 1 ? $card['country'] : null;

        // The expiry (UI v2 D1): from THIS object, which we asked the provider
        // for — a month 1–12 and a four-digit year, both whole numbers, or
        // neither. Never logged here, and never taken from a webhook.
        $expMonth = is_int($card['exp_month'] ?? null) && $card['exp_month'] >= 1 && $card['exp_month'] <= 12 ? $card['exp_month'] : null;
        $expYear = is_int($card['exp_year'] ?? null) && $card['exp_year'] >= 1000 && $card['exp_year'] <= 9999 ? $card['exp_year'] : null;

        if ($expMonth === null || $expYear === null) {
            $expMonth = $expYear = null;
        }

        return new ConfirmedSetup(
            reference: $answered,
            succeeded: ($body['status'] ?? null) === 'succeeded',
            offSession: ($body['usage'] ?? null) === 'off_session',
            customerReference: $this->string($body, 'customer'),
            paymentMethodToken: is_array($method) ? $this->string($method, 'id') : null,
            brand: $brand,
            lastFour: $lastFour,
            mandateReference: $this->string($body, 'mandate'),
            country: $country,
            expMonth: $expMonth,
            expYear: $expYear,
        );
    }

    /**
     * The card-replacement flow and nothing else: the provider's portal can
     * also cancel and change subscriptions — the provider's subscriptions,
     * which we do not have — and show invoices that are not ours.
     */
    public function createPortalSession(string $customerReference, string $returnUrl, string $idempotencyKey): string
    {
        [$configuration, $slot] = $this->client->portalConfiguration();

        if (preg_match('/^bpc_[A-Za-z0-9]+$/', $configuration) !== 1) {
            // Fail closed. The account's default page may let the customer
            // edit their details, read invoices that are not ours or cancel a
            // provider-side subscription — the card-only configuration is the
            // one this system may hand out (deploy/stripe-portal-configuration.sh).
            throw new RuntimeException("No card-only portal configuration is set for this world ({$slot}).");
        }

        $payload = [
            'customer' => $this->customerReference($customerReference),
            'configuration' => $configuration,
            'return_url' => $returnUrl,
            // Back to the app when the card is replaced, not on to the
            // portal's home page.
            'flow_data' => [
                'type' => 'payment_method_update',
                'after_completion' => ['type' => 'redirect', 'redirect' => ['return_url' => $returnUrl]],
            ],
        ];

        $body = $this->client->post('billing_portal/sessions', $payload, 'portal_session', $idempotencyKey);
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            throw GatewayCallFailed::because('open the card page', $failure);
        }

        $url = $this->string($body, 'url');

        if ($url === null || ! str_starts_with($url, 'https://')) {
            throw GatewayCallFailed::because('open the card page', GatewayFailure::TemporarilyUnavailable);
        }

        return $url;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function checkoutResult(array $body): ?CheckoutSessionResult
    {
        $id = $this->string($body, 'id');
        $status = match ($body['status'] ?? null) {
            'open' => CheckoutStatus::Open,
            'complete' => CheckoutStatus::Complete,
            'expired' => CheckoutStatus::Expired,
            default => null,
        };

        if ($id === null || $status === null || ($body['mode'] ?? null) !== 'setup') {
            // Not a setup checkout, or not one we can read: no state is
            // better than a guessed one.
            return null;
        }

        $setup = $body['setup_intent'] ?? null;
        $url = $this->string($body, 'url');

        return new CheckoutSessionResult(
            reference: $id,
            status: $status,
            url: $url !== null && str_starts_with($url, 'https://') ? $url : null,
            customerReference: $this->string($body, 'customer'),
            setupReference: is_array($setup) ? $this->string($setup, 'id') : (is_string($setup) ? $setup : null),
            expiresAt: is_int($body['expires_at'] ?? null) ? Carbon::createFromTimestampUTC($body['expires_at']) : null,
            termsAccepted: is_array($body['consent'] ?? null) && ($body['consent']['terms_of_service'] ?? null) === 'accepted',
        );
    }

    private function customerReference(string $reference): string
    {
        // About to be sent where the provider expects ITS customer. Our own
        // uuid there is the bug this check is the scar of: every charge
        // refused with "no such customer".
        return $this->assertShape($reference, 'cus');
    }

    /**
     * A provider reference with the prefix its kind carries, and nothing that
     * changes a request path when interpolated into one.
     */
    private function assertShape(string $reference, string $prefix): string
    {
        if (preg_match('/^'.$prefix.'_[A-Za-z0-9_]+$/', $reference) !== 1) {
            throw new InvalidArgumentException("'{$reference}' is not a {$prefix}_… reference.");
        }

        return $reference;
    }

    public function refund(RefundRequest $request): RefundResult
    {
        $body = $this->client->post('refunds', [
            'payment_intent' => $request->paymentReference,
            'amount' => $this->amounts->toStripe($request->amount),
            // Our own id travels with the refund, because after a timeout it
            // is the only handle we have on it — the provider's reference
            // never reached us.
            'metadata' => ['ventpay_refund_id' => $request->idempotencyKey]
                + ($request->reason === null ? [] : ['reason' => $request->reason]),
        ], 'refund', $request->idempotencyKey);

        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            /** @var array<string, mixed> $error */
            $error = $body['error'];

            return new RefundResult(
                reference: '',
                amount: $request->amount,
                // The same question as for a charge: did the provider decide,
                // or did it come apart mid-answer? A timed-out refund left the
                // machine and may well have gone back — recorded as `failed`
                // it drops out of the refundable ceiling, and the next attempt
                // sends the money a second time.
                status: $this->statusAfterFailure([], $error),
                failureCode: $failure->value,
            );
        }

        return new RefundResult(
            reference: $this->reference($body, 'refund'),
            amount: $this->settledAmount($body, $request->amount),
            status: $this->refundStatus($body),
        );
    }

    public function cancelPaymentIntent(string $reference, string $idempotencyKey): CancelResult
    {
        $body = $this->client->post(
            "payment_intents/{$this->assertIntentReference($reference)}/cancel",
            [],
            'payment_intent_cancel',
            $idempotencyKey,
        );

        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            /** @var array<string, mixed> $error */
            $error = $body['error'];
            $intent = is_array($error['payment_intent'] ?? null) ? $error['payment_intent'] : [];

            return new CancelResult(
                reference: $reference,
                // The intent's own state, not "failed" assumed from the
                // refusal. A cancel refused because the customer finished the
                // challenge a second earlier comes back carrying `succeeded`,
                // and that is the most important thing the provider will ever
                // tell us about this payment.
                status: $this->statusAfterFailure($intent, $error),
                failureCode: $failure->value,
            );
        }

        return new CancelResult(
            reference: $this->reference($body, 'payment_intent'),
            status: $this->status($body),
        );
    }

    /**
     * A provider reference that is about to be part of a request path.
     *
     * Same reasoning as the payment method token: a `../` resolves to another
     * endpoint entirely, and these references travel through the system from
     * webhook payloads.
     */
    private function assertIntentReference(string $reference): string
    {
        if (preg_match('/^pi_[A-Za-z0-9_]+$/', $reference) !== 1) {
            throw new InvalidArgumentException(
                'A payment intent reference has the shape pi_… and nothing else. This one does not, '
                .'and it was about to be interpolated into a request path.'
            );
        }

        return $reference;
    }

    public function findDispute(string $reference): ?DisputeResult
    {
        // `du_…` is what the sandbox actually issues for a dispute (recorded,
        // HUMAN-QUEUE #21); `dp_…` is the older shape the documentation shows.
        // Both are real, so both pass — and nothing else.
        if (preg_match('/^(?:dp|du)_[A-Za-z0-9_]+$/', $reference) !== 1) {
            // The same guard as every other reference headed for a path.
            throw new InvalidArgumentException(
                'A dispute reference has the shape dp_… or du_… and nothing else. This one does not, '
                .'and it was about to be interpolated into a request path.'
            );
        }

        // `balance_transactions` is on the dispute object itself: the money the
        // provider took (negative) and, for a won dispute, gave back (positive)
        // — each with its own moment, which is what the reconciliation windows
        // on (HUMAN-QUEUE #35).
        $body = $this->client->get('disputes/'.$reference, []);

        if ($this->client->failureIn($body, $this->errors) !== null) {
            return null;
        }

        try {
            $answered = is_string($body['id'] ?? null) ? $body['id'] : '';

            if ($answered !== $reference) {
                throw GatewayContradiction::differentObject($reference, $answered);
            }

            $intent = $body['payment_intent'] ?? null;
            $amount = $body['amount'] ?? null;
            $currency = $body['currency'] ?? null;

            if (! is_string($intent) || ! is_int($amount) || ! is_string($currency)) {
                // A dispute we cannot tie to a payment, or without a figure,
                // is not an answer to record.
                return null;
            }

            [$withdrawnAt, $reinstatedAt] = $this->disputeMovements($body);
            $evidence = is_array($body['evidence_details'] ?? null) ? $body['evidence_details'] : [];

            return new DisputeResult(
                reference: $answered,
                paymentReference: $intent,
                state: $this->disputeState($body['status'] ?? null),
                amount: $this->amounts->fromStripe($amount, $currency),
                // HUMAN-QUEUE #92 (a): mapped, never Stripe's own word past
                // this point — `Other` when Stripe sends none or one this
                // table has no reading for yet.
                reason: $this->disputeReasons->map(is_string($body['reason'] ?? null) ? $body['reason'] : null),
                respondBy: is_int($evidence['due_by'] ?? null) ? Carbon::createFromTimestampUTC($evidence['due_by']) : null,
                withdrawnAt: $withdrawnAt,
                reinstatedAt: $reinstatedAt,
                // HUMAN-QUEUE #96 (c): the same balance_transactions array
                // $withdrawnAt is read from.
                fee: $this->disputeFee($body),
            );
        } catch (InvalidArgumentException) {
            // An unmapped status or an amount the mapper refuses: could not
            // read the answer, which the processor retries.
            return null;
        }
    }

    /**
     * Stripe's dispute statuses in the core's words.
     *
     * `warning_*` is an INQUIRY: no money has moved, and it may never become a
     * chargeback. `warning_under_review` is still one. `warning_closed` ends
     * one without a chargeback — nothing was taken and nothing is owed, which
     * is what `won` means here; with no money movement it is recorded without
     * being a reconciliation item. Anything else is not guessed.
     */
    private function disputeState(mixed $status): DisputeState
    {
        return match ($status) {
            'warning_needs_response', 'warning_under_review' => DisputeState::WarningNeedsResponse,
            'warning_closed', 'won' => DisputeState::Won,
            'needs_response' => DisputeState::NeedsResponse,
            'under_review' => DisputeState::UnderReview,
            'lost' => DisputeState::Lost,
            default => throw new InvalidArgumentException('Unmapped dispute status.'),
        };
    }

    /**
     * The first withdrawal and the first reinstatement on a dispute.
     *
     * @param  array<string, mixed>  $body
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function disputeMovements(array $body): array
    {
        $withdrawn = null;
        $reinstated = null;
        $movements = is_array($body['balance_transactions'] ?? null) ? $body['balance_transactions'] : [];

        foreach ($movements as $movement) {
            if (! is_array($movement) || ! is_int($movement['amount'] ?? null) || ! is_int($movement['created'] ?? null)) {
                continue;
            }

            $at = Carbon::createFromTimestampUTC($movement['created']);

            if ($movement['amount'] < 0) {
                $withdrawn = $withdrawn === null || $at->lessThan($withdrawn) ? $at : $withdrawn;
            } elseif ($movement['amount'] > 0) {
                $reinstated = $reinstated === null || $at->lessThan($reinstated) ? $at : $reinstated;
            }
        }

        return [$withdrawn, $reinstated];
    }

    /**
     * The chargeback fee, from the EARLIEST withdrawal movement on the
     * dispute (HUMAN-QUEUE #96 c) — the same entry `disputeMovements()`
     * reads `$withdrawnAt` from, so the two stay about the same fact. A
     * dispute with no withdrawal yet (a warning, or one asked about before
     * the network's own fee posting) answers null, not zero: the fee is
     * unknown, not free.
     *
     * The fee's OWN currency, not the dispute's (HUMAN-QUEUE #97 b, owner
     * decision 2026-10-01) — the two may differ (a HUF balance, a EUR
     * dispute), and this adapter neither converts nor rejects that: it books
     * in whichever currency the provider actually charged the fee, and lets
     * the ledger open its own entry for it (`5200 D · 1100 K`, in that
     * currency — one journal entry holds one currency, so a mismatched fee
     * is simply its own entry, never an FX conversion). What used to be a
     * `currency_mismatch` refusal here is gone: the mismatch was never a
     * reason not to book, only a reason this adapter once assumed the wrong
     * currency.
     *
     * @param  array<string, mixed>  $body
     */
    private function disputeFee(array $body): ?Money
    {
        $earliestAt = null;
        $fee = null;
        $feeCurrency = null;
        $movements = is_array($body['balance_transactions'] ?? null) ? $body['balance_transactions'] : [];

        foreach ($movements as $movement) {
            if (! is_array($movement)
                || ! is_int($movement['amount'] ?? null)
                || ! is_int($movement['created'] ?? null)
                || ! is_int($movement['fee'] ?? null)
                || ! is_string($movement['currency'] ?? null)
                || $movement['amount'] >= 0) {
                continue;
            }

            if ($earliestAt === null || $movement['created'] < $earliestAt) {
                $earliestAt = $movement['created'];
                $fee = $movement['fee'];
                $feeCurrency = $movement['currency'];
            }
        }

        if ($fee === null || $fee === 0 || $feeCurrency === null) {
            return null;
        }

        if ($fee < 0) {
            // A chargeback fee is the provider's cut, always taken — never
            // given — so a negative figure is not a direction this adapter
            // has a meaning for (PR #103 review 3). Inventing a sign would be
            // guessing; booking the magnitude would book the wrong side of a
            // journal entry. Logged and refused, the same shape as every
            // other "this adapter cannot read it" branch below.
            Log::error('A dispute fee arrived with an unexpected sign; the dispute was recorded without a booked fee.', [
                'dispute' => is_string($body['id'] ?? null) ? $body['id'] : null,
                'reason' => 'unexpected_fee_sign',
            ]);

            return null;
        }

        try {
            // feeFromStripe(), not signedFromStripe(): the ONE rounding a PSP
            // fee is allowed (HUMAN-QUEUE #97 a) lives there, and only there.
            $converted = $this->amounts->feeFromStripe($fee, $feeCurrency);
        } catch (InvalidArgumentException|UnknownCurrency) {
            // HUMAN-QUEUE #96 (c), PR #91 review (B2): a fee this adapter
            // genuinely cannot read — an unregistered currency, or a HUF
            // registry misconfigured at the wrong exponent — must not fail
            // the WHOLE dispute. The dispute is real and still has to be
            // recorded; only the fee is unknown. HUMAN-QUEUE #97 (a) took the
            // ONE case this used to cover that was not a genuine error — a
            // HUF fee not divisible by a hundred — out of this branch
            // entirely: feeFromStripe() rounds that, half up, instead of
            // throwing. What is left here is a real configuration fault, so
            // it is still logged and still null, never invented. Ids only in
            // the log — the raw fee figure is the provider's own, not ours
            // to echo into a log line by habit.
            Log::error('A dispute fee could not be converted; the dispute was recorded without a booked fee.', [
                'dispute' => is_string($body['id'] ?? null) ? $body['id'] : null,
                'reason' => 'unbookable_fee',
            ]);

            return null;
        }

        // A fillér figure of 1-49 rounds DOWN to nothing (PR #103 review 2):
        // not the same fact as the `$fee === 0` guard above, which is the
        // provider reporting no fee at all. Here the provider reported one,
        // and this adapter's own rounding is what erased it — so the event
        // this would otherwise produce (`fee_minor: 0`) is not published:
        // a zero fee is not a fact to announce, in either source.
        return $converted->isZero() ? null : $converted;
    }

    public function findPaymentIntent(string $reference, Money $expected): ?PaymentIntentResult
    {
        // GET, not another POST. Re-posting the create endpoint looks like a
        // question only while the provider's idempotency key is alive, and
        // becomes a second payment the moment it expires.
        $body = $this->client->get('payment_intents/'.$this->assertIntentReference($reference), [
            'expand' => ['latest_charge.balance_transaction'],
        ]);

        if ($this->client->failureIn($body, $this->errors) !== null) {
            // We could not ask. Returning a state here would be inventing one,
            // and the caller reads a state as the provider's word.
            return null;
        }

        try {
            $answered = $this->reference($body, 'payment_intent');

            if ($answered !== $reference) {
                // Asked about one intent, told about another. Written down, it
                // repoints our payment at somebody else's money — and every
                // later question about it asks the wrong object.
                throw GatewayContradiction::differentObject($reference, $answered);
            }

            return new PaymentIntentResult(
                reference: $answered,
                status: $this->queriedStatus($body),
                amount: $this->settledAmount($body, $expected),
                requiresActionUrl: $this->redirectUrl($body),
                failureCode: $this->lastFailureCode($body),
                settledAt: $this->providerMoment($body),
                // HUMAN-QUEUE #96 (c): the same expanded balance transaction
                // `providerMoment()` already reads the date from.
                fee: $this->chargeFee($body),
            );
        } catch (InvalidArgumentException) {
            // An unmapped status or a body with no id. Null rather than an
            // exception: the caller is a webhook processor, and "could not
            // read the answer" is a thing it must be able to retry, not a
            // stack trace in a queue worker.
            return null;
        }
    }

    /**
     * When the money moved, on the provider's clock.
     *
     * Deliberately *not* the intent's own `created`. That is when the intent
     * was opened, and the reconciliation windows on the balance transaction —
     * when the charge hit the provider's books. On a 3DS payment the two sit
     * on either side of the customer's challenge: an intent opened at 23:50
     * and completed at 00:10 is one correct payment reported as an unknown
     * transaction in March and a missing event in April. Through
     * findPaymentIntent(), which is the asynchronous path this dating exists
     * for, the gap runs from minutes to days.
     *
     * So: the balance transaction if it is expanded, the charge if only that
     * is, and otherwise nothing. Nothing rather than the intent's timestamp —
     * a wrong moment stated confidently is worse than an absent one the caller
     * knows it is falling back from.
     *
     * @param  array<string, mixed>  $body
     */
    private function providerMoment(array $body): ?Carbon
    {
        $charge = $body['latest_charge'] ?? null;

        if (! is_array($charge)) {
            return null;
        }

        $balanceTransaction = $charge['balance_transaction'] ?? null;

        if (is_array($balanceTransaction) && is_int($balanceTransaction['created'] ?? null)) {
            // The exact field the reconciliation compares against.
            return Carbon::createFromTimestampUTC($balanceTransaction['created']);
        }

        return is_int($charge['created'] ?? null)
            ? Carbon::createFromTimestampUTC($charge['created'])
            : null;
    }

    /**
     * The provider's own cut on the settled charge (HUMAN-QUEUE #96 c).
     *
     * Read from the same expanded `latest_charge.balance_transaction`
     * `providerMoment()` reads its date from — one expansion, two facts.
     * Null whenever that expansion is missing (an intent that never settled,
     * or one asked about before Stripe finished computing it) or the fee is
     * genuinely zero, which is not the same fact as "unknown" but is nothing
     * for a producer to announce either.
     *
     * The fee's OWN currency, not the payment's (HUMAN-QUEUE #97 b, owner
     * decision 2026-10-01) — see `disputeFee()`'s twin docblock for the full
     * reasoning: a HUF-balance fee on a EUR charge is booked in HUF, its own
     * entry (`5100 D · 1100 K`), never converted and never refused for the
     * mismatch alone. What used to take `$expectedCurrency` to compare
     * against is gone with that comparison.
     *
     * @param  array<string, mixed>  $body
     */
    private function chargeFee(array $body): ?Money
    {
        $charge = $body['latest_charge'] ?? null;
        $balanceTransaction = is_array($charge) ? ($charge['balance_transaction'] ?? null) : null;

        if (! is_array($balanceTransaction)
            || ! is_int($balanceTransaction['fee'] ?? null)
            || ! is_string($balanceTransaction['currency'] ?? null)) {
            return null;
        }

        $fee = $balanceTransaction['fee'];

        if ($fee === 0) {
            return null;
        }

        if ($fee < 0) {
            // A PSP fee is the provider's cut, always taken — never given —
            // so a negative figure is not a direction this adapter has a
            // meaning for (PR #103 review 3). See disputeFee()'s twin for the
            // full reasoning. Logged and refused, not guessed at.
            Log::error('A payment fee arrived with an unexpected sign; the payment settled without a booked fee.', [
                'payment_intent' => is_string($body['id'] ?? null) ? $body['id'] : null,
                'reason' => 'unexpected_fee_sign',
            ]);

            return null;
        }

        try {
            // feeFromStripe(), not signedFromStripe(): the ONE rounding a PSP
            // fee is allowed (HUMAN-QUEUE #97 a) lives there, and only there.
            $converted = $this->amounts->feeFromStripe($fee, $balanceTransaction['currency']);
        } catch (InvalidArgumentException|UnknownCurrency) {
            // HUMAN-QUEUE #96 (c), PR #91 review (B2): isolated from
            // findPaymentIntent()'s own outer catch — a fee this adapter
            // genuinely cannot read must not null the WHOLE settlement. See
            // disputeFee()'s twin for the full reasoning, including why a
            // non-divisible HUF fee no longer reaches this branch at all.
            Log::error('A payment fee could not be converted; the payment settled without a booked fee.', [
                'payment_intent' => is_string($body['id'] ?? null) ? $body['id'] : null,
                'reason' => 'unbookable_fee',
            ]);

            return null;
        }

        // A fillér figure of 1-49 rounds DOWN to nothing (PR #103 review 2):
        // see disputeFee()'s twin for why this is not the `$fee === 0` guard
        // above, and why the zero that comes OUT of rounding is not published
        // as `fee_minor: 0` either.
        return $converted->isZero() ? null : $converted;
    }

    /**
     * Why the last attempt on this intent did not go through.
     *
     * Stripe puts it on `last_payment_error`, which is the same shape as the
     * error body a failed create returns — so it goes through the same mapper
     * and the core never sees the provider's own code.
     *
     * @param  array<string, mixed>  $body
     */
    private function lastFailureCode(array $body): ?string
    {
        $error = $body['last_payment_error'] ?? null;

        if (! is_array($error)) {
            return null;
        }

        return $this->client->failureIn(['error' => $error], $this->errors)?->value;
    }

    /**
     * A handle on the operation, for finding a charge we lost the answer to.
     *
     * When the create call comes apart before its response reaches us, the
     * provider's reference never arrives and this is the only way back to a
     * charge that may exist — the same reason our own id travels with every
     * refund.
     *
     * Hashed rather than sent as it is. The key is `payment:{uuid}:{ordinal}`,
     * so sending it plain would put our internal payment identifier into the
     * provider's object and, through the webhook, into `gateway_events` — a
     * table with no tenant column on it. A digest is exactly as findable,
     * because the side looking for it can compute the same one, and it says
     * nothing to anyone who cannot.
     */
    private function operationHandle(string $idempotencyKey): string
    {
        return 'vp_'.substr(hash('sha256', $idempotencyKey), 0, 32);
    }

    public function findRefund(string $paymentReference, string $ourReference, Money $expected): ?RefundResult
    {
        // A read, not another write. The refund we are asking about may have
        // no provider reference — a timeout leaves us only our own id, which
        // is why it goes out as metadata on every refund we make.
        $body = $this->client->get('refunds', [
            'payment_intent' => $this->assertIntentReference($paymentReference),
            'limit' => 100,
            // A read, so the expansion is free of the idempotency hazard that
            // keeps it off the create call: this is where the moment the money
            // went back can be had, and it is the path a webhook drives.
            'expand' => ['data.balance_transaction', 'data.failure_balance_transaction'],
        ]);

        if ($this->client->failureIn($body, $this->errors) !== null) {
            // We could not ask. Saying "no such refund" would be a claim we
            // have no basis for, and the caller would read it as proof that
            // nothing happened.
            return null;
        }

        $refunds = is_array($body['data'] ?? null) ? $body['data'] : [];

        foreach ($refunds as $refund) {
            if (! is_array($refund)) {
                continue;
            }

            $metadata = is_array($refund['metadata'] ?? null) ? $refund['metadata'] : [];

            if (($metadata['ventpay_refund_id'] ?? null) !== $ourReference) {
                continue;
            }

            $amount = $refund['amount'] ?? null;
            $currency = $refund['currency'] ?? null;

            if (! is_int($amount) || ! is_string($currency)) {
                // A label without a figure is not evidence. Inventing one here
                // would record as settled a number nobody sent.
                return null;
            }

            // Held to what we asked for, exactly as the write path is. This is
            // the only layer that sees the question and the answer together,
            // and a read that skips the check is the weaker proof of the two —
            // in the one place we reach for after losing the truth.
            try {
                $settled = $this->amounts->fromStripe($amount, $currency);
            } catch (UnsupportedAmount) {
                // A figure this adapter cannot convert is unreadable in the
                // same sense as a missing one: no evidence, not an exception
                // escaping a query. The rule "an unreadable amount proves
                // nothing" has to hold for both kinds of unreadable.
                return null;
            }

            if ($settled->amountMinor !== $expected->amountMinor
                || $settled->currency->code !== $expected->currency->code) {
                throw GatewayContradiction::amount($expected, $settled);
            }

            $status = $this->knownRefundStatus($refund);

            // A status we do not map is not evidence either: acting on a guess
            // here books money against a state we have never seen.
            return $status === null ? null : new RefundResult(
                reference: is_string($refund['id'] ?? null) ? $refund['id'] : '',
                amount: $settled,
                status: $status,
                settledAt: $this->refundMoment($refund),
                reversedAt: $this->refundReversalMoment($refund),
            );
        }

        // Not found on this page. `has_more` means there are older refunds we
        // did not look at — a payment with more than a hundred partial refunds
        // is not a thing today, and when it is, this is where paging goes.
        return null;
    }

    /**
     * When the money went back, on the provider's clock.
     *
     * The balance transaction first, because that is the field the
     * reconciliation windows on, then the refund's own `created`, then
     * nothing. The last of the four moments this adapter had to learn to read,
     * and the only one whose path is live today.
     *
     * @param  array<string, mixed>  $refund
     */
    private function refundMoment(array $refund): ?Carbon
    {
        $balanceTransaction = $refund['balance_transaction'] ?? null;

        if (is_array($balanceTransaction) && is_int($balanceTransaction['created'] ?? null)) {
            return Carbon::createFromTimestampUTC($balanceTransaction['created']);
        }

        return is_int($refund['created'] ?? null)
            ? Carbon::createFromTimestampUTC($refund['created'])
            : null;
    }

    /**
     * When a refund that had moved money came back: its failure balance
     * transaction's own moment (HUMAN-QUEUE #37), which is the day the
     * reconciliation looks for the `refund_failure`.
     *
     * @param  array<string, mixed>  $refund
     */
    private function refundReversalMoment(array $refund): ?Carbon
    {
        $failure = $refund['failure_balance_transaction'] ?? null;

        return is_array($failure) && is_int($failure['created'] ?? null)
            ? Carbon::createFromTimestampUTC($failure['created'])
            : null;
    }

    /**
     * A refund status we have a meaning for, or null.
     *
     * @param  array<string, mixed>  $refund
     */
    private function knownRefundStatus(array $refund): ?PaymentIntentStatus
    {
        try {
            return $this->refundStatus($refund);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public function assertUsable(): void
    {
        $this->client->assertAccountUsable();
    }

    public function balanceTransactions(
        Carbon $from,
        Carbon $until,
        ?string $currency = null,
        ?string $cursor = null,
    ): BalanceTransactionPage {
        $query = [
            // The provider's window is inclusive at the start and exclusive at
            // the end here, matching how every other window in this system is
            // written — a day counted twice is a day reconciled twice.
            'created' => ['gte' => $from->getTimestamp(), 'lt' => $until->getTimestamp()],
            'limit' => self::BALANCE_PAGE,
            // The source object in the same call. Fetched separately it is one
            // request per transaction, which on a real month is tens of
            // thousands of calls and a rate limit.
            'expand' => ['data.source'],
        ];

        if ($currency !== null) {
            // Asked for, not filtered afterwards. One provider account holds a
            // balance per settlement currency, and a reconciliation is always
            // about one of them: without this the caller sums minor units
            // across currencies, which is not a number.
            $query['currency'] = strtolower($currency);
        }

        if ($cursor !== null) {
            $query['starting_after'] = $cursor;
        }

        $body = $this->client->get('balance_transactions', $query);

        if ($this->client->failureIn($body, $this->errors) !== null) {
            throw GatewayCallFailed::unanswered('what moved on its balance in this window');
        }

        $rows = is_array($body['data'] ?? null) ? $body['data'] : [];
        $transactions = [];
        $unreadable = [];
        $last = null;

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            // The cursor comes off the raw row, not off what we managed to
            // parse. A row we skipped would otherwise be paged over twice, and
            // a page we skipped entirely would end the walk while the provider
            // says there is more — a partial answer that looks complete, which
            // is what the paging exists to prevent.
            $last = is_string($row['id'] ?? null) ? $row['id'] : $last;

            try {
                $transactions[] = $this->balanceTransaction($row);
            } catch (InvalidArgumentException|UnsupportedAmount|UnknownCurrency) {
                // Named, not swallowed and not fatal. This list is the whole
                // platform's, so throwing here stops every tenant's
                // reconciliation over one row in a shape this adapter has not
                // been taught — and nobody's month closes until it is.
                $unreadable[] = is_string($row['id'] ?? null) ? $row['id'] : 'unknown';
            }
        }

        return new BalanceTransactionPage(
            transactions: $transactions,
            // The provider's own paging signal, not a guess from the page
            // size: a full last page would otherwise look like there is more,
            // and a short page caused by a filter would look like the end.
            nextCursor: ($body['has_more'] ?? false) === true ? $last : null,
            unreadable: $unreadable,
        );
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function balanceTransaction(array $row): BalanceTransaction
    {
        $currency = $row['currency'] ?? null;
        $amount = $row['amount'] ?? null;
        $fee = $row['fee'] ?? null;
        $created = $row['created'] ?? null;

        if (! is_string($currency) || ! is_int($amount) || ! is_int($fee) || ! is_int($created)) {
            // Refused, not read as zero. Everywhere else this adapter declines
            // an answer it cannot read; here a silent zero would surface as a
            // full-amount difference against a figure the provider never sent,
            // and a 1970 timestamp would put the movement in the wrong month.
            throw new InvalidArgumentException(
                'A balance transaction arrived without a readable amount, fee, currency or moment.'
            );
        }

        $presented = $this->presentedAmount($row);

        // Signed: on the provider's own ledger a refund, a payout and a
        // dispute are negative, and that is their meaning rather than a fault.
        //
        // A CONVERTED movement is the exception (E2E 2026-10-13, BACKLOG
        // "settlement currency"): charged in EUR, settled in HUF, Stripe books
        // the converted amount to the fillér — 20.32 EUR became 739841, i.e.
        // 7 398.41 Ft, not divisible by the HUF scale factor. Read strictly,
        // that threw and took the WHOLE transaction out of the reconciliation
        // as unreadable, and our succeeded EUR payment surfaced as an
        // `unknown_transaction`. What `compare()` reads for such a movement is
        // the presentment (`presented ?? gross`), exact; the settlement figure
        // is rounded to whole forints once, the way the fee already is. A
        // same-currency movement stays strict: there a remainder still means
        // the conversion rule changed.
        $gross = $presented !== null && $presented->currency->code !== strtoupper($currency)
            ? $this->amounts->feeFromStripe($amount, $currency)
            : $this->amounts->signedFromStripe($amount, $currency);

        // feeFromStripe(), not signedFromStripe() (HUMAN-QUEUE #97 a, PR #103
        // review 1): a HUF fee not divisible by a hundred used to throw here,
        // and the exception was caught by `balanceTransactions()`'s own loop
        // as an UNREADABLE ROW — not just an unreadable fee, the WHOLE
        // transaction, including the `gross` figure above, which is the one
        // thing `DatabaseReconciliation::compare()` actually compares
        // (`comparableAmount()` reads `presented ?? gross`; it never reads
        // `fee` or `net`). One odd fee was taking a correct, comparable gross
        // amount out of the month's reconciliation with it.
        //
        // The rounding this introduces — at most ±0.50 Ft between the
        // provider's exact fillér figure and the whole-forint `fee`/`net`
        // below — needs no tolerance window in `compare()` for that same
        // reason: nothing there reads either field today. Documented here so
        // that changes: a FUTURE comparison keyed on `fee` or `net` must
        // treat a difference of up to 50 fillér — 100 on `net` for a
        // converted movement, whose gross is rounded as well — (rounding both sides can
        // independently incur) as within tolerance, not a mismatch.
        $feeAmount = $this->amounts->feeFromStripe($fee, $currency);

        return new BalanceTransaction(
            reference: $this->reference($row, 'balance_transaction'),
            sourceReference: $this->sourceReference($row),
            type: $this->balanceType($row),
            gross: $gross,
            fee: $feeAmount,
            net: $gross->minus($feeAmount),
            occurredAt: Carbon::createFromTimestampUTC($created),
            presented: $presented,
        );
    }

    /**
     * What the customer was actually charged, when that is not what settled.
     *
     * The provider keeps its balance in one currency and may have charged the
     * customer in another; the two figures are then supposed to differ, and
     * the reconciliation has to be able to say so instead of reporting every
     * cross-border payment as a wrong amount. Read off the expanded source,
     * because only the source knows what the customer saw.
     *
     * Null means the source names no presentment — the ordinary case, where
     * the customer was charged in the settlement currency. It does *not* mean
     * "we could not read one": since the reconciliation began deciding which
     * currency's run a movement belongs to from this value, a null that stood
     * for an unreadable answer would silently file the movement under the
     * settlement currency, producing exactly the pair of false items — a
     * missing event in one run, an unknown transaction in the other — that
     * this field exists to prevent. An answer we cannot read is refused, the
     * way this adapter refuses every other one.
     *
     * @param  array<string, mixed>  $row
     */
    private function presentedAmount(array $row): ?Money
    {
        $source = $row['source'] ?? null;

        if (! is_array($source)) {
            return null;
        }

        $currency = $source['currency'] ?? null;
        $amount = $source['amount'] ?? null;

        if ($currency === null && $amount === null) {
            // The source says nothing about a presentment. Not an unreadable
            // answer — no answer, which is what an ordinary same-currency
            // charge looks like.
            return null;
        }

        if (! is_string($currency) || ! is_int($amount)) {
            throw new InvalidArgumentException(
                'A balance transaction names a presentment we cannot read, and reading it as the '
                .'settlement currency would file the movement under the wrong reconciliation.'
            );
        }

        return $this->amounts->signedFromStripe($amount, $currency);
    }

    /**
     * What the movement is about, in the reference the rest of the system uses.
     *
     * A charge's balance transaction names the charge, and we key everything
     * on the payment intent — so the expanded source is read for the intent it
     * belongs to, and the charge id only when there is nothing better. Keyed
     * on the charge, every payment would look like a missing event.
     *
     * @param  array<string, mixed>  $row
     */
    private function sourceReference(array $row): ?string
    {
        $source = $row['source'] ?? null;

        if (is_string($source)) {
            return $source;
        }

        if (! is_array($source)) {
            return null;
        }

        $id = is_string($source['id'] ?? null) ? $source['id'] : null;

        // Which id we key on depends on what the source *is*, and reading the
        // payment intent off every source is the mistake that looks harmless:
        // a refund object carries `payment_intent` too, and so does a dispute.
        // Keyed on that, every refund would report twice — the charge as a
        // missing event and our own `re_…` as an unknown transaction — and a
        // monthly window would produce an amount mismatch of minus twice the
        // payment. We key refunds on `re_…` and disputes on `dp_…`, which is
        // what our own rows hold.
        return match ($source['object'] ?? null) {
            'charge' => is_string($source['payment_intent'] ?? null) ? $source['payment_intent'] : $id,
            default => $id,
        };
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function balanceType(array $row): BalanceTransactionType
    {
        return match ($row['type'] ?? null) {
            'charge', 'payment' => BalanceTransactionType::Charge,
            'refund', 'payment_refund' => BalanceTransactionType::Refund,
            // A refund that failed after it went out: the money comes back,
            // keyed on the refund's own `re_…` like the refund itself.
            'refund_failure' => BalanceTransactionType::RefundReversal,
            // A dispute and its reversal are both `adjustment`; the sign is
            // what tells them apart, because money leaving on a lost dispute
            // comes back when it is won. Read as one type, a won dispute
            // looked for a payment of ours that had already been counted.
            'adjustment' => (is_int($row['amount'] ?? null) ? $row['amount'] : 0) >= 0
                ? BalanceTransactionType::DisputeReversal
                : BalanceTransactionType::Dispute,
            'payout' => BalanceTransactionType::Payout,
            // Everything else is a movement we do not act on. Mapped to Other
            // rather than guessed: a type this adapter has not been taught is
            // one the reconciliation must not invent a counterpart for.
            default => BalanceTransactionType::Other,
        };
    }

    /**
     * When Stripe will pay a settled charge out (M7.12).
     *
     * TWO READ-BACKS, NO ARITHMETIC OF OURS. The balance transaction's
     * `available_on` is the day Stripe documents as the one its net funds
     * become available in the balance; the account's own
     * `settings.payouts.schedule` says which day an available balance is then
     * paid out. The date is the first payout day of the schedule on or after
     * `available_on`:
     *
     * - `daily`: that very day;
     * - `weekly`: the next `weekly_anchor` weekday;
     * - `monthly`: the next `monthly_anchor` day, the last day of a shorter
     *   month (Stripe: anchors 29-31 pay out on a short month's last day);
     * - `manual`, or any schedule this adapter does not know: null. A manual
     *   account pays out when its owner says, and a date for that would be
     *   an invention.
     *
     * `delay_days` is NOT added: the minimum delay is already inside
     * `available_on`, and adding it again would be the double count that
     * makes a date confidently wrong. The day is the one the payout is
     * created; the bank's own days after it are the bank's.
     *
     * Shown only while the transaction is `pending` AND the day is today or
     * later; otherwise null (no actual timestamp exists before the payout
     * engine). Never from a webhook payload (4. tiltás): both objects are
     * fetched, with a short, configurable timeout.
     */
    public function expectedPayout(string $paymentReference): ?ExpectedPayout
    {
        if (preg_match('/^pi_[A-Za-z0-9_]+$/', $paymentReference) !== 1) {
            return null;
        }

        // A screen's read: a short leash from config, on these two calls only.
        $timeouts = [
            'timeout' => max(1, (int) Config::get('ventpay.payments.expected_payout_timeout_seconds', 3)),
            'connect' => max(1, (int) Config::get('ventpay.payments.expected_payout_connect_timeout_seconds', 2)),
        ];

        $intent = $this->client->get('payment_intents/'.$paymentReference, [
            'expand' => ['latest_charge.balance_transaction'],
        ], null, $timeouts);

        if ($this->client->failureIn($intent, $this->errors) !== null || ($intent['id'] ?? null) !== $paymentReference) {
            return null;
        }

        $charge = $intent['latest_charge'] ?? null;
        $balanceTransaction = is_array($charge) ? ($charge['balance_transaction'] ?? null) : null;

        // A string id is an unexpanded object: Stripe has not given the date.
        if (! is_array($balanceTransaction) || ! is_int($balanceTransaction['available_on'] ?? null)) {
            return null;
        }

        // Only a transaction Stripe still holds as pending has a day ahead of
        // it. Anything else (`available`, or a status we do not know) may long
        // since have been paid out, and there is no stored payout to say so
        // until the payout engine (v2) exists: no date, not a guess.
        if (($balanceTransaction['status'] ?? null) !== 'pending') {
            return null;
        }

        $account = $this->client->get('account', [], null, $timeouts);

        if ($this->client->failureIn($account, $this->errors) !== null) {
            return null;
        }

        $settings = $account['settings'] ?? null;
        $payouts = is_array($settings) ? ($settings['payouts'] ?? null) : null;
        $schedule = is_array($payouts) ? ($payouts['schedule'] ?? null) : null;

        if (! is_array($schedule)) {
            return null;
        }

        $day = $this->payoutDay(Carbon::createFromTimestampUTC($balanceTransaction['available_on'])->startOfDay(), $schedule);

        // An "expected" day that is already behind us is an invention (an old
        // payment read against today's schedule): hidden.
        if ($day === null || $day->lt(Carbon::now('UTC')->startOfDay())) {
            return null;
        }

        return new ExpectedPayout($day);
    }

    /**
     * @param  array<array-key, mixed>  $schedule
     */
    private function payoutDay(Carbon $availableOn, array $schedule): ?Carbon
    {
        switch ($schedule['interval'] ?? null) {
            case 'daily':
                return $availableOn;

            case 'weekly':
                $weekdays = ['sunday' => 0, 'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6];
                $anchor = $schedule['weekly_anchor'] ?? null;

                if (! is_string($anchor) || ! isset($weekdays[$anchor])) {
                    return null;
                }

                return $availableOn->copy()->addDays(($weekdays[$anchor] - $availableOn->dayOfWeek + 7) % 7);

            case 'monthly':
                $anchor = $schedule['monthly_anchor'] ?? null;

                if (! is_int($anchor) || $anchor < 1 || $anchor > 31) {
                    return null;
                }

                $thisMonth = $availableOn->copy()->startOfMonth();
                $candidate = $thisMonth->copy()->addDays(min($anchor, $thisMonth->daysInMonth) - 1);

                if ($candidate->lt($availableOn)) {
                    $nextMonth = $thisMonth->copy()->addMonthNoOverflow();
                    $candidate = $nextMonth->copy()->addDays(min($anchor, $nextMonth->daysInMonth) - 1);
                }

                return $candidate;

            default:
                return null;
        }
    }

    public function checkConnection(): ConnectionOutcome
    {
        try {
            // `GET /v1/account`: who the key belongs to. Read only, nothing
            // created, and the same account gate as every other call.
            $body = $this->client->get('account', []);
        } catch (RuntimeException) {
            // No account on record for this world, or no key of the right
            // kind: there is nothing to test with. The message is not carried.
            return ConnectionOutcome::NotConfigured;
        }

        $error = $body['error'] ?? null;

        if (! is_array($error)) {
            return is_string($body['id'] ?? null) ? ConnectionOutcome::Ok : ConnectionOutcome::Unavailable;
        }

        // The key was refused: Stripe's own words for it, read here and
        // nowhere else.
        return in_array($error['type'] ?? null, ['authentication_error', 'permission_error'], true)
            ? ConnectionOutcome::AuthFailed
            : ConnectionOutcome::Unavailable;
    }

    public function detachPaymentMethod(string $token): void
    {
        // The token comes from the browser in the normal Stripe.js flow, and
        // it is about to become part of a URL path. A `../` in it resolves,
        // per RFC 3986, to a different endpoint entirely — `/v1/charges/ch_x
        // /detach` — and a `?` pushes `/detach` into the query string, so the
        // request reaches the payment method's *read* endpoint instead.
        //
        // Underscores are allowed: `pm_card_visa` is Stripe's own sandbox
        // token, and an alphanumeric-only rule would refuse exactly the
        // tokens somebody uses to check this path works. `_` is unreserved in
        // RFC 3986, so it changes no path.
        if (preg_match('/^pm_[A-Za-z0-9_]+$/', $token) !== 1) {
            throw new InvalidArgumentException(
                'A payment method token has the shape pm_… and nothing else. This one does not, and it '
                .'was about to be interpolated into a request path.'
            );
        }

        // Idempotent at the provider: detaching a detached method is a no-op,
        // so the key is derived from the token rather than from an operation
        // that may not exist by the time this is called.
        $body = $this->client->post("payment_methods/{$token}/detach", [], 'payment_method_detach', $token);

        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            // A void return would read as "the token is gone". It is not, and
            // the caller with a stolen card in hand needs to know that so the
            // removal can be retried — mustDetach() promises the method is off
            // file, and silence here breaks that promise a month later, at the
            // next renewal.
            throw GatewayCallFailed::because('detach a payment method', $failure);
        }
    }

    public function verifyWebhook(string $payload, array $headers): WebhookVerification
    {
        return $this->webhooks->verify($payload, $headers);
    }

    public function parseEvent(string $payload): GatewayEvent
    {
        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, self::maxPayloadDepth(), JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The webhook payload is not JSON.');
        }

        foreach (['id', 'type'] as $field) {
            if (! isset($decoded[$field]) || ! is_string($decoded[$field])) {
                throw new InvalidArgumentException("The webhook payload has no '{$field}'.");
            }
        }

        $object = $decoded['data']['object'] ?? null;

        if (! is_array($object) || ! isset($object['id']) || ! is_string($object['id'])) {
            throw new InvalidArgumentException('The webhook payload names no object.');
        }

        return new GatewayEvent(
            id: (string) $decoded['id'],
            type: (string) $decoded['type'],
            objectReference: (string) $object['id'],
            // The event's own moment, not ours: ordering is decided from the
            // provider's clock, and reading it here would make every replay
            // look newer than everything before it.
            occurredAt: Carbon::createFromTimestampUTC((int) ($decoded['created'] ?? 0))->toIso8601String(),
            // A dispute's `dp_…` is new to us; the payment it disputes is not.
            // Only for finding the tenant — the dispute itself is asked for.
            relatedReference: match (true) {
                ($object['object'] ?? null) === 'dispute' && is_string($object['payment_intent'] ?? null) => $object['payment_intent'],
                // A card saved on the provider's own page is new to us; the
                // customer it is saved for is not (HUMAN-QUEUE #119).
                ($object['object'] ?? null) === 'setup_intent' && is_string($object['customer'] ?? null) => $object['customer'],
                default => null,
            },
            // Connect's shape: every connected account's event carries a
            // top-level `account`; the platform's own events never do.
            forOtherAccount: is_string($decoded['account'] ?? null) && $decoded['account'] !== '',
        );
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function intentResult(array $body, Money $requested): PaymentIntentResult
    {
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            /** @var array<string, mixed> $error */
            $error = $body['error'];
            $intent = is_array($error['payment_intent'] ?? null) ? $error['payment_intent'] : [];

            return new PaymentIntentResult(
                reference: is_string($intent['id'] ?? null) ? $intent['id'] : '',
                // What the intent is now, from the provider — not "failed"
                // assumed from the error. An authentication_required refusal
                // is a payment the customer can still complete — see
                // statusAfterFailure().
                status: $this->statusAfterFailure($intent, $error, $failure),
                amount: $requested,
                failureCode: $failure->value,
            );
        }

        return new PaymentIntentResult(
            reference: $this->reference($body, 'payment_intent'),
            status: $this->status($body),
            amount: $this->settledAmount($body, $requested),
            clientSecret: $this->string($body, 'client_secret'),
            requiresActionUrl: $this->redirectUrl($body),
            settledAt: $this->providerMoment($body),
        );
    }

    /**
     * @param  array<string, mixed>  $intent
     * @param  array<string, mixed>  $error
     */
    private function statusAfterFailure(array $intent, array $error, ?GatewayFailure $failure = null): PaymentIntentStatus
    {
        $status = is_string($intent['status'] ?? null) ? $intent['status'] : null;

        // Recorded from the sandbox (HUMAN-QUEUE #21): an OFF-session confirm
        // refused with `authentication_required` leaves the intent in
        // `requires_payment_method`, not `requires_action`. Taken at its word
        // the payment became an ordinary decline, no `payment.requires_action`
        // event was raised, and the customer was never asked to come back —
        // the one thing specifikáció 12.3 requires here. The refusal's reason,
        // not the intent's status, says the customer's presence is the cure.
        if ($failure === GatewayFailure::AuthenticationRequired
            && in_array($status, ['requires_payment_method', 'requires_action'], true)) {
            return PaymentIntentStatus::RequiresAction;
        }

        if ($status !== null) {
            return PaymentIntentStatus::tryFrom($status) ?? PaymentIntentStatus::Failed;
        }

        // No intent in the error body, and two situations look identical from
        // here while being opposite in what they cost: the provider refused
        // the request and charged nothing, or the outcome was never
        // established and the charge may have gone through.
        //
        // The question is not whether the message was readable — a
        // `{"error":{"type":"api_error"}}` with a 500 parses perfectly and
        // proves nothing about whether a charge exists. The question is
        // whether the provider *decided*. A 4xx is a decision: the request was
        // rejected and nothing was taken. A 5xx is the provider failing
        // mid-answer, which is exactly when Stripe's own guidance is to retry
        // the same idempotency key — because the outcome is in doubt.
        //
        // Calling a 5xx `failed` frees the document and the customer pays
        // twice. Asking the provider is what resolves it (specifikáció 12.5).
        // Two error types mean the provider itself came apart mid-answer, and
        // they are the only ones that leave the outcome open. Everything else
        // — a rejected request, a bad key, a throttled call, a refused card —
        // is the provider deciding, and a decision means nothing was taken.
        $type = is_string($error['type'] ?? null) ? $error['type'] : null;

        return in_array($type, ['api_error', 'api_connection_error'], true)
            ? PaymentIntentStatus::Unknown
            : PaymentIntentStatus::Failed;
    }

    /**
     * A refund's status, which is not a payment intent's.
     *
     * Stripe's refund object has its own small state machine — `pending`,
     * `requires_action`, `succeeded`, `failed`, `canceled` — and `pending` is
     * not in the intent enum. Read through the intent's vocabulary it was an
     * unmapped status and an exception: the money had left, the `re_…`
     * reference was never recorded, and the caller got a stack trace.
     *
     * @param  array<string, mixed>  $body
     */
    private function refundStatus(array $body): PaymentIntentStatus
    {
        $status = $this->string($body, 'status');

        return match ($status) {
            // In flight at the provider. `Processing` is the core's word for
            // the same thing, and it is not final, so nothing settles on it.
            'pending' => PaymentIntentStatus::Processing,
            null => throw new InvalidArgumentException('The refund response carries no status.'),
            default => $this->status($body),
        };
    }

    /**
     * The status of an intent we ASKED about, held to the rule the refusal
     * itself follows (see `statusAfterFailure()`).
     *
     * An off-session confirm refused with `authentication_required` leaves the
     * intent in `requires_payment_method`, and the confirm path reads that as
     * RequiresAction. A webhook then asks again, and the answer is the same
     * intent with the same `last_payment_error` — read at its word it would
     * move the payment back to RequiresPaymentMethod, raise `payment.failed`
     * after `payment.requires_action`, and tell the customer twice. The
     * refusal's reason says the customer's presence is the cure, so it says so
     * here too. Only while the intent still sits in `requires_payment_method`:
     * a later success, cancel or different failure is a different fact.
     *
     * @param  array<string, mixed>  $body
     */
    private function queriedStatus(array $body): PaymentIntentStatus
    {
        $status = $this->status($body);
        $error = $body['last_payment_error'] ?? null;

        if ($status === PaymentIntentStatus::RequiresPaymentMethod && is_array($error)
            && $this->client->failureIn(['error' => $error], $this->errors) === GatewayFailure::AuthenticationRequired) {
            return PaymentIntentStatus::RequiresAction;
        }

        return $status;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function status(array $body): PaymentIntentStatus
    {
        $status = $this->string($body, 'status');

        if ($status === null) {
            throw new InvalidArgumentException('The gateway response carries no status.');
        }

        $mapped = PaymentIntentStatus::tryFrom($status);

        if ($mapped === null) {
            // A status we have never seen. Guessing would put a payment in a
            // state the core has rules for, on no evidence.
            throw new InvalidArgumentException(
                "The gateway returned a status this adapter does not map: '{$status}'."
            );
        }

        return $mapped;
    }

    /**
     * The settled amount, held to the one we asked for.
     *
     * This is the only layer that sees the request and the response together.
     * After it, the core has a number and no way to tell whether the provider
     * agreed to it: a refund of 99 000 HUF looks exactly like a refund of
     * 99 000 HUF somebody asked for.
     *
     * @param  array<string, mixed>  $body
     */
    private function settledAmount(array $body, Money $asked): Money
    {
        $amount = $body['amount'] ?? null;
        $currency = $body['currency'] ?? null;

        if (! is_int($amount) || ! is_string($currency)) {
            // Not a fallback to the requested figure: that records as settled
            // a number nobody confirmed.
            throw GatewayContradiction::missingAmount($asked);
        }

        if (strtoupper($currency) !== $asked->currency->code) {
            // Minor units are not interchangeable between currencies. Taken on
            // trust, 3 100 000 "eur" reads as 31 000,00 EUR against a request
            // for 31 000 Ft.
            throw GatewayContradiction::currency($asked->currency->code, strtoupper($currency));
        }

        $settled = $this->amounts->fromStripe($amount, $currency);

        if ($settled->amountMinor !== $asked->amountMinor) {
            throw GatewayContradiction::amount($asked, $settled);
        }

        return $settled;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function reference(array $body, string $kind): string
    {
        $id = $this->string($body, 'id');

        if ($id === null) {
            throw new InvalidArgumentException("The gateway returned a {$kind} with no id.");
        }

        return $id;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function redirectUrl(array $body): ?string
    {
        $action = $body['next_action'] ?? null;

        if (! is_array($action)) {
            return null;
        }

        $redirect = $action['redirect_to_url'] ?? null;

        return is_array($redirect) && is_string($redirect['url'] ?? null) ? $redirect['url'] : null;
    }

    public function verifyConnectWebhook(string $payload, array $headers): WebhookVerification
    {
        return $this->webhooks->verifyConnect($payload, $headers);
    }

    /**
     * A Connect event (ADR 0012 11.): every one carries a top-level `account`
     * ("Each event for a connected account contains a top-level account
     * property", Event object) — and one without it, or with anything but an
     * account id there, is refused. For the account events the account IS the
     * object; the rest (V4's payments) keep their own object and name the
     * account as the related reference.
     */
    public function parseConnectEvent(string $payload): GatewayEvent
    {
        $event = $this->parseEvent($payload);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($payload, true, self::maxPayloadDepth(), JSON_THROW_ON_ERROR);
        $account = $decoded['account'] ?? null;

        if (! is_string($account) || preg_match('/^acct_[A-Za-z0-9]{1,64}\z/', $account) !== 1) {
            throw new InvalidArgumentException('The Connect event names no connected account.');
        }

        // Exactly the account events processing acts on; any other type
        // (V4's payments, or `account.application.authorized`, which is not
        // subscribed) keeps its own object and is stored and ignored.
        $aboutTheAccount = in_array($event->type, ['account.updated', 'account.application.deauthorized', 'capability.updated'], true);

        return new GatewayEvent(
            id: $event->id,
            type: $event->type,
            objectReference: $aboutTheAccount ? $account : $event->objectReference,
            occurredAt: $event->occurredAt,
            relatedReference: $aboutTheAccount ? null : $account,
        );
    }

    public function createConnectedAccount(ConnectedAccountRequest $request): ConnectedAccountState
    {
        return $this->connect->create($request);
    }

    public function updateConnectedAccount(ConnectedAccountUpdate $update): ConnectedAccountState
    {
        return $this->connect->update($update);
    }

    public function retrieveConnectedAccount(string $reference): ConnectedAccountState
    {
        return $this->connect->retrieve($reference);
    }

    public function createAccountSession(AccountSessionRequest $request): AccountSessionResult
    {
        return $this->connect->session($request);
    }

    public function embeddedComponentSources(): EmbeddedComponentSources
    {
        return StripeConnect::embeddedComponentSources();
    }

    public function createMerchantCheckout(MerchantCheckoutRequest $request): MerchantCheckoutSession
    {
        return $this->merchantCheckouts->create($request);
    }

    public function retrieveMerchantCheckout(string $accountReference, string $reference): MerchantCheckoutReadback
    {
        return $this->merchantCheckouts->retrieve($accountReference, $reference);
    }

    public function expireMerchantCheckout(string $accountReference, string $reference, string $idempotencyKey): MerchantCheckoutState
    {
        return $this->merchantCheckouts->expire($accountReference, $reference, $idempotencyKey);
    }

    public function chargeMerchantOffSession(MerchantChargeRequest $request): MerchantIntentReadback
    {
        return $this->merchantMoney->charge($request);
    }

    public function retrieveMerchantIntent(string $accountReference, string $reference): MerchantIntentReadback
    {
        return $this->merchantMoney->retrieveIntent($accountReference, $reference);
    }

    public function refundMerchantPayment(MerchantRefundRequest $request): MerchantRefundReadback
    {
        return $this->merchantMoney->refund($request);
    }

    public function retrieveMerchantRefund(string $accountReference, string $reference): MerchantRefundReadback
    {
        return $this->merchantMoney->retrieveRefund($accountReference, $reference);
    }

    public function listMerchantChargeRefunds(string $accountReference, string $chargeReference): array
    {
        return $this->merchantMoney->listChargeRefunds($accountReference, $chargeReference);
    }

    public function detachMerchantPaymentMethod(string $accountReference, string $reference, string $idempotencyKey): void
    {
        $this->merchantMoney->detach($accountReference, $reference, $idempotencyKey);
    }

    public function cancelMerchantIntent(string $accountReference, string $reference, string $idempotencyKey): void
    {
        $this->merchantMoney->cancelIntent($accountReference, $reference, $idempotencyKey);
    }

    public function retrieveMerchantDispute(string $accountReference, string $reference): MerchantDisputeReadback
    {
        return $this->merchantMoney->retrieveDispute($accountReference, $reference);
    }

    public function createMerchantCustomer(string $accountReference, string $customerId, string $idempotencyKey): string
    {
        return $this->merchantCards->createCustomer($accountReference, $customerId, $idempotencyKey);
    }

    public function cloneMerchantPaymentMethod(ClonePaymentMethodRequest $request): ClonedPaymentMethod
    {
        return $this->merchantCards->clone($request);
    }

    public function attachMerchantPaymentMethod(string $accountReference, string $reference, string $customerReference, string $idempotencyKey): void
    {
        $this->merchantCards->attach($accountReference, $reference, $customerReference, $idempotencyKey);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function string(array $body, string $key): ?string
    {
        return is_string($body[$key] ?? null) ? $body[$key] : null;
    }
}

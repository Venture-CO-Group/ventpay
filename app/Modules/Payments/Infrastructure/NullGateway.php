<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Gateway\AccountSessionRequest;
use App\Modules\Payments\Domain\Gateway\AccountSessionResult;
use App\Modules\Payments\Domain\Gateway\BalanceTransactionPage;
use App\Modules\Payments\Domain\Gateway\CancelResult;
use App\Modules\Payments\Domain\Gateway\ClonedPaymentMethod;
use App\Modules\Payments\Domain\Gateway\ClonePaymentMethodRequest;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountRequest;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountState;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountUpdate;
use App\Modules\Payments\Domain\Gateway\DisputeResult;
use App\Modules\Payments\Domain\Gateway\EmbeddedComponentSources;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayCapabilities;
use App\Modules\Payments\Domain\Gateway\GatewayEvent;
use App\Modules\Payments\Domain\Gateway\MerchantChargeRequest;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutReadback;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutRequest;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutSession;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutState;
use App\Modules\Payments\Domain\Gateway\MerchantDisputeReadback;
use App\Modules\Payments\Domain\Gateway\MerchantIntentReadback;
use App\Modules\Payments\Domain\Gateway\MerchantIntentState;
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
use App\Modules\Payments\Domain\Gateway\WebhookVerification;
use App\Modules\Payments\Domain\Merchant\RequirementCode;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;
use App\Modules\Platform\Domain\ConnectionOutcome;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\ReadsPayloadDepth;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use JsonException;

/**
 * The gateway that does nothing, predictably.
 *
 * Deliberately boring: everything succeeds, every reference is derived from
 * the caller's own idempotency key, and no clock or random source is involved.
 * A Null driver that simulates failures, delays or 3DS challenges would let a
 * test pass against behaviour no real provider promises.
 *
 * The one thing it refuses is webhook verification. There is no signature
 * scheme here, so saying "verified" would teach the system to trust an
 * unsigned payload — which is the fourth prohibition.
 */
final class NullGateway implements ConnectGateway, PaymentGateway
{
    use ReadsPayloadDepth;

    public function __construct(private readonly TenantContext $tenants) {}

    public function capabilities(): GatewayCapabilities
    {
        // Enough to exercise the subscription path, and honestly missing the
        // things a fake cannot do.
        // `connect` (ADR 0012 10.): the whole merchant path runs with zero
        // credentials (V2a: the account and its onboarding session).
        return new GatewayCapabilities(['recurring', 'mit', 'partial_refund', 'multi_currency', 'connect']);
    }

    public function checkConnection(): ConnectionOutcome
    {
        // Nothing to authenticate against, and said so: "ok" here would read
        // as a provider that answered.
        return ConnectionOutcome::NotConfigured;
    }

    public function createSetupIntent(SetupIntentRequest $request): SetupIntentResult
    {
        return new SetupIntentResult(
            reference: $this->reference('seti', $request->idempotencyKey),
            status: PaymentIntentStatus::Succeeded,
        );
    }

    public function createPaymentIntent(PaymentIntentRequest $request): PaymentIntentResult
    {
        return new PaymentIntentResult(
            reference: $this->reference('pi', $request->idempotencyKey),
            status: PaymentIntentStatus::Succeeded,
            amount: $request->amount,
        );
    }

    public function confirmOffSession(OffSessionRequest $request): PaymentIntentResult
    {
        return new PaymentIntentResult(
            reference: $this->reference('pi', $request->idempotencyKey),
            status: PaymentIntentStatus::Succeeded,
            amount: $request->amount,
        );
    }

    public function refund(RefundRequest $request): RefundResult
    {
        return new RefundResult(
            reference: $this->reference('re', $request->idempotencyKey),
            amount: $request->amount,
            status: PaymentIntentStatus::Succeeded,
        );
    }

    public function cancelPaymentIntent(string $reference, string $idempotencyKey): CancelResult
    {
        return new CancelResult($reference, PaymentIntentStatus::Canceled);
    }

    public function findPaymentIntent(string $reference, Money $expected): ?PaymentIntentResult
    {
        // Nothing is stored, so there is nothing to ask about. Answering
        // "succeeded" would be the Null driver deciding a payment\'s outcome,
        // which is the one thing a fake must never do.
        return null;
    }

    public function findRefund(string $paymentReference, string $ourReference, Money $expected): ?RefundResult
    {
        // Nothing is stored, so there is nothing to find. Null means "the
        // provider has no such refund", which is true here and is what the
        // caller has to be able to act on.
        return null;
    }

    public function findDispute(string $reference): ?DisputeResult
    {
        // No provider, so no dispute to ask about — and a null that read as "the provider could not answer" would retry for ever.
        $this->capabilities()->require('disputes');

        return null;
    }

    public function assertUsable(): void
    {
        // No provider, no account to be written down, nothing to refuse.
    }

    public function balanceTransactions(
        Carbon $from,
        Carbon $until,
        ?string $currency = null,
        ?string $cursor = null,
    ): BalanceTransactionPage {
        // An empty page would be the worse of the two lies. A fabricated one
        // reports a clean month, which is the answer a fake must never give —
        // but an empty one says "the provider reports that nothing happened",
        // and the reconciliation then calls every real payment of ours an
        // `unknown_transaction`. The truth is the third thing: this adapter
        // cannot answer the question, which is exactly what its own capability
        // list has always said.
        $this->capabilities()->require('payout_reporting');

        return new BalanceTransactionPage([]);
    }

    public function detachPaymentMethod(string $token): void
    {
        // Nothing is stored, so nothing is detached.
    }

    public function verifyWebhook(string $payload, array $headers): WebhookVerification
    {
        return WebhookVerification::rejected(
            'The null gateway has no signature scheme, so no webhook can be verified against it.'
        );
    }

    public function parseEvent(string $payload): GatewayEvent
    {
        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, self::maxPayloadDepth(), JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The payload is not JSON.');
        }

        foreach (['id', 'type', 'object_reference', 'occurred_at'] as $field) {
            if (! isset($decoded[$field]) || ! is_string($decoded[$field])) {
                throw new InvalidArgumentException("The payload has no '{$field}'.");
            }
        }

        return new GatewayEvent(
            id: (string) $decoded['id'],
            type: (string) $decoded['type'],
            objectReference: (string) $decoded['object_reference'],
            occurredAt: (string) $decoded['occurred_at'],
        );
    }

    /**
     * A fresh account with everything still to hand in: what a real provider
     * answers before the merchant has opened onboarding.
     */
    public function createConnectedAccount(ConnectedAccountRequest $request): ConnectedAccountState
    {
        return $this->freshAccount($this->reference('acct', $request->idempotencyKey));
    }

    public function updateConnectedAccount(ConnectedAccountUpdate $update): ConnectedAccountState
    {
        return $this->freshAccount($update->accountReference);
    }

    public function retrieveConnectedAccount(string $reference): ConnectedAccountState
    {
        return $this->freshAccount($reference);
    }

    /** No browser-side component: the hosted page loads nothing but its own script. */
    public function embeddedComponentSources(): EmbeddedComponentSources
    {
        return EmbeddedComponentSources::none();
    }

    public function createAccountSession(AccountSessionRequest $request): AccountSessionResult
    {
        return new AccountSessionResult(
            component: 'null',
            secret: $this->reference('session', $request->idempotencyKey),
            publicKey: null,
            expiresAt: Carbon::now()->addMinutes(30),
        );
    }

    /**
     * A merchant checkout that nobody can pay: the hosted page is a reserved
     * `.invalid` name. What it returns is enough for the whole `/v1` path to
     * run with zero credentials (ADR 0012 10.). Held per instance — the
     * driver is bound once per request or job, so a test never sees another's.
     *
     * @var array<string, MerchantCheckoutReadback>
     */
    private array $merchantCheckouts = [];

    public function createMerchantCheckout(MerchantCheckoutRequest $request): MerchantCheckoutSession
    {
        $reference = $this->reference('mcs', $request->idempotencyKey);

        $this->merchantCheckouts[$reference] = new MerchantCheckoutReadback(
            reference: $reference,
            accountReference: $request->accountReference,
            livemode: false,
            state: MerchantCheckoutState::Open,
            amount: $request->amount,
            intentReference: null,
            chargeReference: null,
            customerReference: null,
            savedCard: null,
            shownMandateText: $request->mandateText,
            failure: null,
        );

        return new MerchantCheckoutSession(
            reference: $reference,
            url: 'https://checkout.null.invalid/'.$reference,
            expiresAt: $request->expiresAt === null ? Carbon::now()->addDay() : Carbon::instance($request->expiresAt),
        );
    }

    public function retrieveMerchantCheckout(string $accountReference, string $reference): MerchantCheckoutReadback
    {
        $found = $this->merchantCheckouts[$reference] ?? null;

        if ($found === null || $found->accountReference !== $accountReference) {
            throw GatewayCallFailed::unanswered('read a merchant checkout');
        }

        return $found;
    }

    /**
     * Off-session charges and refunds on a merchant's account (Connect V4b),
     * held per instance like the checkouts: every charge succeeds and every
     * refund succeeds at once — enough for the whole path to run with zero
     * credentials. Nothing is decided on read-back that was not answered.
     *
     * @var array<string, MerchantIntentReadback>
     */
    private array $merchantIntents = [];

    /** @var array<string, MerchantRefundReadback> */
    private array $merchantRefunds = [];

    public function expireMerchantCheckout(string $accountReference, string $reference, string $idempotencyKey): MerchantCheckoutState
    {
        $found = $this->retrieveMerchantCheckout($accountReference, $reference);

        if ($found->state !== MerchantCheckoutState::Open) {
            return $found->state;
        }

        $this->merchantCheckouts[$reference] = new MerchantCheckoutReadback(
            reference: $found->reference,
            accountReference: $found->accountReference,
            livemode: $found->livemode,
            state: MerchantCheckoutState::Expired,
            amount: $found->amount,
            intentReference: $found->intentReference,
            chargeReference: $found->chargeReference,
            customerReference: $found->customerReference,
            savedCard: null,
            shownMandateText: $found->shownMandateText,
            failure: null,
        );

        return MerchantCheckoutState::Expired;
    }

    public function chargeMerchantOffSession(MerchantChargeRequest $request): MerchantIntentReadback
    {
        $reference = $this->reference('mpi', $request->idempotencyKey);

        return $this->merchantIntents[$reference] = new MerchantIntentReadback(
            reference: $reference,
            accountReference: $request->accountReference,
            livemode: false,
            state: MerchantIntentState::Succeeded,
            amount: $request->amount,
            chargeReference: $this->reference('mch', $request->idempotencyKey),
            failure: null,
            paymentMethodReference: $request->paymentMethodReference,
        );
    }

    public function retrieveMerchantIntent(string $accountReference, string $reference): MerchantIntentReadback
    {
        $found = $this->merchantIntents[$reference] ?? null;

        if ($found === null || $found->accountReference !== $accountReference) {
            throw GatewayCallFailed::unanswered('read a merchant charge');
        }

        return $found;
    }

    public function refundMerchantPayment(MerchantRefundRequest $request): MerchantRefundReadback
    {
        $reference = $this->reference('mre', $request->idempotencyKey);
        $intent = $this->merchantIntents[$request->intentReference] ?? null;

        return $this->merchantRefunds[$reference] = new MerchantRefundReadback(
            reference: $reference,
            accountReference: $request->accountReference,
            livemode: false,
            chargeReference: $intent?->chargeReference,
            amount: $request->amount,
            status: MerchantRefundStatus::Succeeded,
        );
    }

    public function retrieveMerchantRefund(string $accountReference, string $reference): MerchantRefundReadback
    {
        $found = $this->merchantRefunds[$reference] ?? null;

        if ($found === null || $found->accountReference !== $accountReference) {
            throw GatewayCallFailed::unanswered('read a merchant refund');
        }

        return $found;
    }

    public function listMerchantChargeRefunds(string $accountReference, string $chargeReference): array
    {
        return array_values(array_filter(
            $this->merchantRefunds,
            fn (MerchantRefundReadback $r): bool => $r->accountReference === $accountReference && $r->chargeReference === $chargeReference,
        ));
    }

    public function detachMerchantPaymentMethod(string $accountReference, string $reference, string $idempotencyKey): void
    {
        // Nothing is held at a provider, so there is nothing to detach.
    }

    public function cancelMerchantIntent(string $accountReference, string $reference, string $idempotencyKey): void
    {
        $found = $this->merchantIntents[$reference] ?? null;

        if ($found !== null && $found->accountReference === $accountReference) {
            $this->merchantIntents[$reference] = new MerchantIntentReadback(
                reference: $found->reference,
                accountReference: $found->accountReference,
                livemode: $found->livemode,
                state: MerchantIntentState::Canceled,
                amount: $found->amount,
                chargeReference: $found->chargeReference,
                failure: $found->failure,
            );
        }
    }

    /**
     * The guest's customer, the clone of their platform card and its
     * attachment on a merchant's account (Connect V6b): answered at once, the
     * same call with the same key getting the same reference — enough for the
     * whole page flow to run with zero credentials.
     */
    public function createMerchantCustomer(string $accountReference, string $customerId, string $idempotencyKey): string
    {
        return $this->reference('mcu', $idempotencyKey);
    }

    public function cloneMerchantPaymentMethod(ClonePaymentMethodRequest $request): ClonedPaymentMethod
    {
        return new ClonedPaymentMethod(
            reference: $this->reference('mpm', $request->idempotencyKey),
            brand: 'visa',
            // The well-known test card's last four (spelled so it is no ledger account code).
            lastFour: (string) 4242,
            expMonth: 12,
            expYear: ((int) Carbon::now()->year) + 3,
            livemode: false,
        );
    }

    public function attachMerchantPaymentMethod(string $accountReference, string $reference, string $customerReference, string $idempotencyKey): void
    {
        // Nothing is held at a provider, so there is nothing to attach to.
    }

    /**
     * Nobody can dispute a charge the Null driver made: there is no card
     * network behind it, so there is no dispute to read.
     */
    public function retrieveMerchantDispute(string $accountReference, string $reference): MerchantDisputeReadback
    {
        throw GatewayCallFailed::unanswered('read a merchant dispute');
    }

    private function freshAccount(string $reference): ConnectedAccountState
    {
        return new ConnectedAccountState(
            reference: $reference,
            chargesEnabled: false,
            payoutsEnabled: false,
            started: false,
            submitted: false,
            rejected: false,
            disconnected: false,
            currentlyDue: [RequirementCode::BusinessDetails, RequirementCode::RepresentativeIdentity, RequirementCode::BankAccount, RequirementCode::TermsAcceptance],
            pastDue: [],
            eventuallyDue: [RequirementCode::BusinessDetails, RequirementCode::RepresentativeIdentity, RequirementCode::BankAccount, RequirementCode::TermsAcceptance],
            pendingVerification: [],
            disabledReason: null,
            currentDeadline: null,
        );
    }

    /**
     * The same operation gets the same reference, because that is what an
     * idempotency key is for — and a random one would let a broken retry path
     * look correct in every test.
     *
     * Scoped by tenant, because an idempotency key is only unique within one:
     * the store's unique index is (tenant_id, idempotency_key, endpoint), so
     * two tenants may legitimately send the same key. Without the tenant in
     * the digest they would get the same gateway reference, and a lookup by
     * reference — which is exactly what webhook processing does — could cross
     * the boundary.
     *
     * A gateway call outside a tenant context is a bug rather than an edge
     * case, so the missing binding raises here instead of being papered over.
     */
    private function reference(string $kind, string $idempotencyKey): string
    {
        $digest = hash('sha256', $this->tenants->id().':'.$kind.':'.$idempotencyKey);

        return 'null_'.$kind.'_'.substr($digest, 0, 24);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Doubles;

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
use App\Modules\Payments\Domain\Gateway\RefundRequest;
use App\Modules\Payments\Domain\Gateway\RefundResult;
use App\Modules\Payments\Domain\Gateway\SetupIntentRequest;
use App\Modules\Payments\Domain\Gateway\SetupIntentResult;
use App\Modules\Payments\Domain\Gateway\WebhookVerification;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\ConnectionOutcome;
use App\Modules\Platform\Domain\Money\Money;
use Closure;
use Illuminate\Support\Carbon;

/**
 * The null gateway with a few answers scripted: the cancel, the off-session
 * confirm and the customer-present intent. Everything else goes to the null
 * gateway as it is, and every scripted call is recorded.
 *
 * Bound in place of NullGateway (the factory resolves the adapter from the
 * container), so the Payments module under test is the real one.
 */
final class ScriptedGateway implements ConnectGateway, PaymentGateway
{
    /** @var list<string> Every Connect call's idempotency key, in order. */
    public array $connectKeys = [];

    /** Whether the next merchant checkout the provider is asked for fails. */
    public bool $failMerchantCheckout = false;

    /**
     * Answers a merchant checkout in the provider's place when set.
     *
     * @var (Closure(MerchantCheckoutRequest): MerchantCheckoutSession)|null
     */
    public ?Closure $onMerchantCheckout = null;

    /**
     * Answers an off-session merchant charge in the provider's place (V4b).
     *
     * @var (Closure(MerchantChargeRequest): MerchantIntentReadback)|null
     */
    public ?Closure $onMerchantCharge = null;

    /** @var (Closure(string, string): MerchantIntentReadback)|null */
    public ?Closure $onMerchantIntentRead = null;

    /** @var (Closure(MerchantRefundRequest): MerchantRefundReadback)|null */
    public ?Closure $onMerchantRefund = null;

    /** @var list<MerchantRefundRequest> */
    public array $merchantRefunds = [];

    /**
     * Reads a merchant checkout back in the provider's place when set (V4c).
     *
     * @var (Closure(string, string): MerchantCheckoutReadback)|null
     */
    public ?Closure $onMerchantCheckoutRead = null;

    /**
     * Answers a checkout expiry in the provider's place when set (V4c).
     *
     * @var (Closure(string, string): MerchantCheckoutState)|null
     */
    public ?Closure $onMerchantCheckoutExpire = null;

    /** @var list<string> The checkouts an expiry ended, in order. */
    public array $expiredCheckouts = [];

    /** @var list<array{string, string, string}> account, card, key */
    public array $detached = [];

    /** @var (Closure(string, string, string): void)|null */
    public ?Closure $onDetach = null;

    /** @var list<array{string, string}> account, charge */
    public array $refundLists = [];

    /** @var (Closure(string, string): list<MerchantRefundReadback>)|null */
    public ?Closure $onRefundList = null;

    /** @var list<array{string, string, string}> account, intent, key */
    public array $intentCancels = [];

    /** @var list<string> the order of the Connect money calls that matter for sequencing */
    public array $sequence = [];

    /**
     * V6b: the platform-card calls in order — `customer`, `clone`, `attach`,
     * and `charge` for a guest-present charge — kept apart from `$sequence`,
     * which the V4 tests read as it was.
     *
     * @var list<string>
     */
    public array $cardSequence = [];

    /** @var list<ClonePaymentMethodRequest> */
    public array $clones = [];

    /** @var list<MerchantChargeRequest> every Connect charge asked, in order */
    public array $charges = [];

    /** @var (Closure(ClonePaymentMethodRequest): ClonedPaymentMethod)|null */
    public ?Closure $onClone = null;

    /** @var list<object{accountReference: string, reference: string, customerReference: string, idempotencyKey: string}> */
    public array $attaches = [];

    /** @var (Closure(string, string, string, string): void)|null */
    public ?Closure $onAttach = null;

    /** @var (Closure(string, string, string): string)|null */
    public ?Closure $onCreateCustomer = null;

    /** @var list<array{string, string}> */
    public array $cancels = [];

    /** @var list<OffSessionRequest> */
    public array $offSession = [];

    /** @var list<PaymentIntentRequest> */
    public array $created = [];

    public function __construct(
        private readonly NullGateway $inner,
        public ?Closure $onCancel = null,
        public ?Closure $onOffSession = null,
        public ?Closure $onCreate = null,
        public ?Closure $onFind = null,
        public ?Closure $onFindDispute = null,
        /**
         * `disputes`, ASKED FOR (PR #102 review NIT), not advertised to
         * every test whether it scripts a dispute answer or not: the null
         * gateway itself refuses the capability on purpose (specifikáció —
         * no live provider, no real dispute object), and a double that
         * silently granted it regardless would let a test exercise a path no
         * real adapter configuration could reach without the owner's own
         * `disputes`-capable provider switched on.
         */
        private bool $disputes = false,
    ) {}

    public function capabilities(): GatewayCapabilities
    {
        $names = self::capabilityNames($this->inner->capabilities());

        if ($this->disputes) {
            $names[] = 'disputes';
        }

        return new GatewayCapabilities($names);
    }

    /**
     * @return list<string>
     */
    private static function capabilityNames(GatewayCapabilities $capabilities): array
    {
        return array_values(array_filter(
            GatewayCapabilities::NAMES,
            static fn (string $name): bool => $capabilities->supports($name)
        ));
    }

    public function createSetupIntent(SetupIntentRequest $request): SetupIntentResult
    {
        return $this->inner->createSetupIntent($request);
    }

    public function createPaymentIntent(PaymentIntentRequest $request): PaymentIntentResult
    {
        $this->created[] = $request;

        return $this->onCreate !== null ? ($this->onCreate)($request) : $this->inner->createPaymentIntent($request);
    }

    public function confirmOffSession(OffSessionRequest $request): PaymentIntentResult
    {
        $this->offSession[] = $request;

        return $this->onOffSession !== null ? ($this->onOffSession)($request) : $this->inner->confirmOffSession($request);
    }

    public function refund(RefundRequest $request): RefundResult
    {
        return $this->inner->refund($request);
    }

    public function cancelPaymentIntent(string $reference, string $idempotencyKey): CancelResult
    {
        $this->cancels[] = [$reference, $idempotencyKey];

        return $this->onCancel !== null
            ? ($this->onCancel)($reference, $idempotencyKey)
            : $this->inner->cancelPaymentIntent($reference, $idempotencyKey);
    }

    public function findRefund(string $paymentReference, string $ourReference, Money $expected): ?RefundResult
    {
        return $this->inner->findRefund($paymentReference, $ourReference, $expected);
    }

    public function findPaymentIntent(string $reference, Money $expected): ?PaymentIntentResult
    {
        return $this->onFind !== null ? ($this->onFind)($reference, $expected) : $this->inner->findPaymentIntent($reference, $expected);
    }

    public function findDispute(string $reference): ?DisputeResult
    {
        return $this->onFindDispute !== null ? ($this->onFindDispute)($reference) : $this->inner->findDispute($reference);
    }

    public function checkConnection(): ConnectionOutcome
    {
        return $this->inner->checkConnection();
    }

    public function assertUsable(): void
    {
        $this->inner->assertUsable();
    }

    public function balanceTransactions(Carbon $from, Carbon $until, ?string $currency = null, ?string $cursor = null): BalanceTransactionPage
    {
        return $this->inner->balanceTransactions($from, $until, $currency, $cursor);
    }

    public function detachPaymentMethod(string $token): void
    {
        $this->inner->detachPaymentMethod($token);
    }

    public function verifyWebhook(string $payload, array $headers): WebhookVerification
    {
        return $this->inner->verifyWebhook($payload, $headers);
    }

    public function parseEvent(string $payload): GatewayEvent
    {
        return $this->inner->parseEvent($payload);
    }

    public function createConnectedAccount(ConnectedAccountRequest $request): ConnectedAccountState
    {
        $this->connectKeys[] = $request->idempotencyKey;

        return $this->inner->createConnectedAccount($request);
    }

    public function updateConnectedAccount(ConnectedAccountUpdate $update): ConnectedAccountState
    {
        $this->connectKeys[] = $update->idempotencyKey;

        return $this->inner->updateConnectedAccount($update);
    }

    /** Runs in the inner gateway's place on an account read-back when set (V7a: a disconnection). */
    public ?Closure $onRetrieveAccount = null;

    public function retrieveConnectedAccount(string $reference): ConnectedAccountState
    {
        if ($this->onRetrieveAccount !== null) {
            return ($this->onRetrieveAccount)($reference);
        }

        return $this->inner->retrieveConnectedAccount($reference);
    }

    /** Answers the page's CSP sources in the adapter's place when set (V5a). */
    public ?EmbeddedComponentSources $sources = null;

    /**
     * Runs when the page asks for its sources — in `start()`, after the
     * session was found openable and before the token is spent: a test's
     * window for a concurrent request (V5a review).
     *
     * @var (Closure(): void)|null
     */
    public ?Closure $onSources = null;

    public function embeddedComponentSources(): EmbeddedComponentSources
    {
        if ($this->onSources !== null) {
            ($this->onSources)();
        }

        return $this->sources ?? $this->inner->embeddedComponentSources();
    }

    public function createAccountSession(AccountSessionRequest $request): AccountSessionResult
    {
        $this->connectKeys[] = $request->idempotencyKey;

        return $this->inner->createAccountSession($request);
    }

    public function createMerchantCheckout(MerchantCheckoutRequest $request): MerchantCheckoutSession
    {
        $this->sequence[] = 'checkout';
        $this->connectKeys[] = $request->idempotencyKey;

        if ($this->failMerchantCheckout) {
            throw GatewayCallFailed::because('open a merchant checkout', GatewayFailure::TemporarilyUnavailable);
        }

        return $this->onMerchantCheckout !== null ? ($this->onMerchantCheckout)($request) : $this->inner->createMerchantCheckout($request);
    }

    public function retrieveMerchantCheckout(string $accountReference, string $reference): MerchantCheckoutReadback
    {
        return $this->onMerchantCheckoutRead !== null
            ? ($this->onMerchantCheckoutRead)($accountReference, $reference)
            : $this->inner->retrieveMerchantCheckout($accountReference, $reference);
    }

    public function expireMerchantCheckout(string $accountReference, string $reference, string $idempotencyKey): MerchantCheckoutState
    {
        $this->sequence[] = 'expire';
        $this->connectKeys[] = $idempotencyKey;

        $state = $this->onMerchantCheckoutExpire !== null
            ? ($this->onMerchantCheckoutExpire)($accountReference, $reference)
            : $this->inner->expireMerchantCheckout($accountReference, $reference, $idempotencyKey);

        if ($state === MerchantCheckoutState::Expired) {
            $this->expiredCheckouts[] = $reference;
        }

        return $state;
    }

    public function createMerchantCustomer(string $accountReference, string $customerId, string $idempotencyKey): string
    {
        $this->cardSequence[] = 'customer';
        $this->connectKeys[] = $idempotencyKey;

        return $this->onCreateCustomer !== null
            ? ($this->onCreateCustomer)($accountReference, $customerId, $idempotencyKey)
            : $this->inner->createMerchantCustomer($accountReference, $customerId, $idempotencyKey);
    }

    public function cloneMerchantPaymentMethod(ClonePaymentMethodRequest $request): ClonedPaymentMethod
    {
        $this->cardSequence[] = 'clone';
        $this->connectKeys[] = $request->idempotencyKey;
        $this->clones[] = $request;

        return $this->onClone !== null ? ($this->onClone)($request) : $this->inner->cloneMerchantPaymentMethod($request);
    }

    public function attachMerchantPaymentMethod(string $accountReference, string $reference, string $customerReference, string $idempotencyKey): void
    {
        $this->cardSequence[] = 'attach';
        $this->connectKeys[] = $idempotencyKey;
        $this->attaches[] = (object) ['accountReference' => $accountReference, 'reference' => $reference, 'customerReference' => $customerReference, 'idempotencyKey' => $idempotencyKey];

        if ($this->onAttach !== null) {
            ($this->onAttach)($accountReference, $reference, $customerReference, $idempotencyKey);

            return;
        }

        $this->inner->attachMerchantPaymentMethod($accountReference, $reference, $customerReference, $idempotencyKey);
    }

    public function chargeMerchantOffSession(MerchantChargeRequest $request): MerchantIntentReadback
    {
        $this->connectKeys[] = $request->idempotencyKey;
        $this->charges[] = $request;

        if ($request->guestPresent) {
            $this->cardSequence[] = 'charge';
        }

        return $this->onMerchantCharge !== null ? ($this->onMerchantCharge)($request) : $this->inner->chargeMerchantOffSession($request);
    }

    public function retrieveMerchantIntent(string $accountReference, string $reference): MerchantIntentReadback
    {
        return $this->onMerchantIntentRead !== null
            ? ($this->onMerchantIntentRead)($accountReference, $reference)
            : $this->inner->retrieveMerchantIntent($accountReference, $reference);
    }

    public function refundMerchantPayment(MerchantRefundRequest $request): MerchantRefundReadback
    {
        $this->connectKeys[] = $request->idempotencyKey;
        $this->merchantRefunds[] = $request;

        return $this->onMerchantRefund !== null ? ($this->onMerchantRefund)($request) : $this->inner->refundMerchantPayment($request);
    }

    public function retrieveMerchantRefund(string $accountReference, string $reference): MerchantRefundReadback
    {
        return $this->inner->retrieveMerchantRefund($accountReference, $reference);
    }

    public function listMerchantChargeRefunds(string $accountReference, string $chargeReference): array
    {
        $this->refundLists[] = [$accountReference, $chargeReference];

        if ($this->onRefundList !== null) {
            return ($this->onRefundList)($accountReference, $chargeReference);
        }

        return $this->inner->listMerchantChargeRefunds($accountReference, $chargeReference);
    }

    public function cancelMerchantIntent(string $accountReference, string $reference, string $idempotencyKey): void
    {
        $this->sequence[] = 'cancel-intent';
        $this->intentCancels[] = [$accountReference, $reference, $idempotencyKey];
        $this->inner->cancelMerchantIntent($accountReference, $reference, $idempotencyKey);
    }

    public function retrieveMerchantDispute(string $accountReference, string $reference): MerchantDisputeReadback
    {
        return $this->inner->retrieveMerchantDispute($accountReference, $reference);
    }

    public function detachMerchantPaymentMethod(string $accountReference, string $reference, string $idempotencyKey): void
    {
        $this->detached[] = [$accountReference, $reference, $idempotencyKey];

        if ($this->onDetach !== null) {
            ($this->onDetach)($accountReference, $reference, $idempotencyKey);

            return;
        }

        $this->inner->detachMerchantPaymentMethod($accountReference, $reference, $idempotencyKey);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Gateway\AccountSessionRequest;
use App\Modules\Payments\Domain\Gateway\AccountSessionResult;
use App\Modules\Payments\Domain\Gateway\ClonedPaymentMethod;
use App\Modules\Payments\Domain\Gateway\ClonePaymentMethodRequest;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountRequest;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountState;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountUpdate;
use App\Modules\Payments\Domain\Gateway\EmbeddedComponentSources;
use App\Modules\Payments\Domain\Gateway\MerchantChargeRequest;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutReadback;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutRequest;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutSession;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutState;
use App\Modules\Payments\Domain\Gateway\MerchantDisputeReadback;
use App\Modules\Payments\Domain\Gateway\MerchantIntentReadback;
use App\Modules\Payments\Domain\Gateway\MerchantRefundReadback;
use App\Modules\Payments\Domain\Gateway\MerchantRefundRequest;

/**
 * The `connect` capability (ADR 0012 10.): merchants' own provider accounts,
 * charged by direct charge. Separate from `PaymentGateway` for the same reason
 * `HostedCheckoutGateway` is — an adapter that cannot do it does not pretend
 * to: it lacks the capability and `UnsupportedCapability` is thrown before
 * any of these is reached.
 *
 * V2a: the account and its onboarding session; V4a: the hosted checkout;
 * V4b: the off-session charge, the refund and their read-backs.
 */
interface ConnectGateway
{
    public function createConnectedAccount(ConnectedAccountRequest $request): ConnectedAccountState;

    public function updateConnectedAccount(ConnectedAccountUpdate $update): ConnectedAccountState;

    public function retrieveConnectedAccount(string $reference): ConnectedAccountState;

    public function createAccountSession(AccountSessionRequest $request): AccountSessionResult;

    /**
     * What a page hosting this provider's embedded components must allow
     * (V5a, ADR 0012 7.). No call: a fact about the adapter.
     */
    public function embeddedComponentSources(): EmbeddedComponentSources;

    /**
     * A hosted checkout on the merchant's own account (direct charge, ADR 0012
     * 2., 7.; Connect V4a).
     */
    public function createMerchantCheckout(MerchantCheckoutRequest $request): MerchantCheckoutSession;

    /**
     * The checkout as the provider reports it now, read on the merchant's
     * account. Throws `GatewayCallFailed` when the provider cannot answer.
     */
    public function retrieveMerchantCheckout(string $accountReference, string $reference): MerchantCheckoutReadback;

    /**
     * Ends a hosted checkout that is still open, on the merchant's account
     * (V4c, ADR 0012 7.: one live checkout per payment link). Answers the
     * state the checkout is in afterwards — `Expired` if it ended, now or
     * before; `Paid`, `Processing` or `Failed` if the guest got there first
     * and nothing ended; `Open` only if it could not be ended, and then the
     * caller must open nothing new.
     */
    public function expireMerchantCheckout(string $accountReference, string $reference, string $idempotencyKey): MerchantCheckoutState;

    /**
     * An off-session charge to a card saved on the merchant's account, in one
     * call (Connect V4b). A card refusal with the provider's intent in it is
     * an answer (`Failed`, or `RequiresAction` when the issuer wants the
     * guest), not an exception. No readable answer is
     * `GatewayCallFailed::unanswered()` — the charge may have happened; a
     * refusal before any intent existed is `GatewayCallFailed::because()`.
     */
    public function chargeMerchantOffSession(MerchantChargeRequest $request): MerchantIntentReadback;

    /** The charge as the provider reports it now, read on the merchant's account. */
    public function retrieveMerchantIntent(string $accountReference, string $reference): MerchantIntentReadback;

    /**
     * A refund on the merchant's account. Throws like the charge: unanswered
     * (it may have happened) or refused (it did not).
     */
    public function refundMerchantPayment(MerchantRefundRequest $request): MerchantRefundReadback;

    public function retrieveMerchantRefund(string $accountReference, string $reference): MerchantRefundReadback;

    /**
     * Every refund of a charge on the merchant's account — the provider's
     * complete list, or `GatewayCallFailed`.
     *
     * @return list<MerchantRefundReadback>
     */
    public function listMerchantChargeRefunds(string $accountReference, string $chargeReference): array;

    /** Detaches a saved card from its customer on the merchant's account. */
    public function detachMerchantPaymentMethod(string $accountReference, string $reference, string $idempotencyKey): void;

    /**
     * Cancels an off-session charge the issuer wanted the guest for, before
     * the guest is sent to a new hosted page: one capturing object at a time
     * (V4b review, S4).
     */
    public function cancelMerchantIntent(string $accountReference, string $reference, string $idempotencyKey): void;

    /**
     * A dispute as the provider reports it now, read on the merchant's
     * account (V4c). Throws `GatewayCallFailed` — unanswered when the answer
     * cannot be read, so the event is retried.
     */
    public function retrieveMerchantDispute(string $accountReference, string $reference): MerchantDisputeReadback;

    /**
     * The guest as the merchant's account knows them (V6b): created before
     * their platform card is cloned there. Only ventPay's own customer id goes
     * along, as a label — no name, no e-mail. Throws like the other writes:
     * unanswered (it may exist) or refused (it does not).
     */
    public function createMerchantCustomer(string $accountReference, string $customerId, string $idempotencyKey): string;

    /**
     * Clones a PLATFORM saved card onto the merchant's account (V6b, ADR 0012
     * 14. (a), HUMAN-QUEUE #169 (b)). Until attached the clone is good for one
     * use at most. Throws `GatewayCallFailed`: `because()` when the provider
     * refused, `unanswered()` when it may or may not have cloned.
     */
    public function cloneMerchantPaymentMethod(ClonePaymentMethodRequest $request): ClonedPaymentMethod;

    /**
     * Attaches a clone to the guest's customer on the merchant's account — the
     * step that makes it chargeable again, and the one that lets the merchant
     * charge it from their own Dashboard: ventPay calls it only after the guest
     * accepted the merchant-addressed mandate (#169 (b)).
     */
    public function attachMerchantPaymentMethod(string $accountReference, string $reference, string $customerReference, string $idempotencyKey): void;
}

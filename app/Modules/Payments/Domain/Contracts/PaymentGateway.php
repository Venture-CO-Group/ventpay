<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Gateway\BalanceTransactionPage;
use App\Modules\Payments\Domain\Gateway\CancelResult;
use App\Modules\Payments\Domain\Gateway\DisputeResult;
use App\Modules\Payments\Domain\Gateway\GatewayCapabilities;
use App\Modules\Payments\Domain\Gateway\GatewayEvent;
use App\Modules\Payments\Domain\Gateway\OffSessionRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentResult;
use App\Modules\Payments\Domain\Gateway\RefundRequest;
use App\Modules\Payments\Domain\Gateway\RefundResult;
use App\Modules\Payments\Domain\Gateway\SetupIntentRequest;
use App\Modules\Payments\Domain\Gateway\SetupIntentResult;
use App\Modules\Payments\Domain\Gateway\WebhookVerification;
use App\Modules\Platform\Domain\ConnectionOutcome;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * Specifikáció 12.1. Everything a provider can do, in the core's own words.
 *
 * Nothing provider-specific crosses this line — no Stripe field, no Stripe
 * status, no Stripe error string. That is the whole reason the interface
 * exists, and the reason a second gateway is an adapter rather than a project.
 *
 * A gateway reference is a name, not a permission: refund() and
 * detachPaymentMethod() take one and check nothing about which tenant it
 * belongs to. Proving that is the caller's job, from its own records.
 */
interface PaymentGateway
{
    public function capabilities(): GatewayCapabilities;

    public function createSetupIntent(SetupIntentRequest $request): SetupIntentResult;

    public function createPaymentIntent(PaymentIntentRequest $request): PaymentIntentResult;

    public function confirmOffSession(OffSessionRequest $request): PaymentIntentResult;

    public function refund(RefundRequest $request): RefundResult;

    /**
     * Cancels a payment the customer will not complete.
     *
     * Without it there is no honest way to abandon a payment waiting on a 3DS
     * challenge: releasing the document locally leaves the challenge live at
     * the provider, and a customer who finishes it afterwards pays for an
     * invoice somebody else has already collected.
     */
    public function cancelPaymentIntent(string $reference, string $idempotencyKey): CancelResult;

    /**
     * Asks the provider what became of a refund we started.
     *
     * Specifikáció 12.5 asks for exactly this and the reason is here: after a
     * timeout we have no provider reference, only our own — and re-posting the
     * create endpoint is not a question. It looks like one while the
     * provider's idempotency key is alive, and becomes a second refund the
     * moment it expires.
     *
     * `$ourReference` is the id we sent as metadata when the refund was made,
     * and `$expected` is what we asked for — the adapter is the only layer
     * that sees the question and the answer together, and a read that skips
     * that check is a weaker proof than the write beside it.
     *
     * Null means no evidence: the provider has no refund carrying our id, or
     * the one it has cannot be read. Never a guess.
     */
    public function findRefund(string $paymentReference, string $ourReference, Money $expected): ?RefundResult;

    /**
     * Asks the provider what the intent's state is right now.
     *
     * The fourth prohibition in one method: a webhook says a payment
     * succeeded, and this is how we find out whether it did. The answer here
     * is the truth, the notification was only the reason to ask.
     *
     * `$expected` is what our own row says the payment is for, and it is held
     * to it here for the same reason findRefund() holds a refund: the adapter
     * is the only layer that sees the question and the answer together, and a
     * read that skips the check is the weaker proof of the two.
     *
     * Null means the question could not be answered — the provider refused,
     * or has no such intent. Never a guessed state: a payment reported as
     * failed because a read timed out is a double charge waiting for dunning.
     */
    public function findPaymentIntent(string $reference, Money $expected): ?PaymentIntentResult;

    /**
     * Asks the provider what a dispute is right now (HUMAN-QUEUE #28).
     *
     * The dispute webhook's query-back. Null means the question could not be
     * answered; an adapter without the `disputes` capability refuses instead.
     */
    public function findDispute(string $reference): ?DisputeResult;

    /**
     * The provider's own ledger for a window, a page at a time
     * (specifikáció 14.5).
     *
     * Paged rather than "give me the month": a busy month is tens of thousands
     * of movements, and a call that asks for all of them times out half way
     * and leaves the reconciliation holding a partial answer it cannot tell
     * from a complete one.
     *
     * `$currency` narrows it to one settlement balance. A provider account
     * holds one per currency, and a reconciliation is always about one of
     * them — without the filter the caller sums minor units across currencies,
     * which is not a number.
     */
    /**
     * Refuses if this tenant has no usable provider account.
     *
     * The same gate every call already passes, exposed so a caller that
     * *skips* the call can still pass it. The reconciliation fetches the
     * provider's ledger once for the whole platform and reuses it for every
     * tenant — without this, the second tenant onwards never reaches the
     * network, and therefore never reaches the check that says we do not act
     * on a provider account nobody wrote down.
     */
    public function assertUsable(): void;

    public function balanceTransactions(
        Carbon $from,
        Carbon $until,
        ?string $currency = null,
        ?string $cursor = null,
    ): BalanceTransactionPage;

    /**
     * A harmless authenticated read: does the provider answer our credential?
     *
     * The connectors screen's "connection test" (UI v2 U8). It moves nothing
     * and creates nothing — it asks the provider who we are, and reports only
     * the outcome in the core's words, never the provider's message and never
     * the credential. A failure to answer is an outcome, not an exception.
     */
    public function checkConnection(): ConnectionOutcome;

    public function detachPaymentMethod(string $token): void;

    /**
     * @param  array<string, string>  $headers
     */
    public function verifyWebhook(string $payload, array $headers): WebhookVerification;

    public function parseEvent(string $payload): GatewayEvent;
}

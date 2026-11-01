<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Gateway\DisputeReason;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Payments\Domain\Payment\DisputeRef;
use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Payments\Domain\Payment\MandateRef;
use App\Modules\Payments\Domain\Payment\PaymentMethodRef;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\RefundRef;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * What the rest of the system asks of Payments.
 *
 * Every method here is idempotent on its own terms: paying a document twice
 * returns the same payment, and a refund is refused rather than repeated. The
 * third prohibition asks that of every state-changing operation, and a payment
 * is the one where a second run costs a customer money.
 */
interface Payments
{
    /**
     * Records a payment method the provider has already tokenised.
     *
     * The token arrives from the provider's hosted element; the card never
     * touches this system (SAQ-A).
     */
    public function storePaymentMethod(
        string $customerId,
        string $gatewayToken,
        ?string $brand = null,
        ?string $lastFour = null,
        // Where the card was issued (#107 (a)), as the provider reported it.
        ?string $cardCountry = null,
        // The expiry (UI v2 D1): from the provider's queried-back object only.
        ?int $expMonth = null,
        ?int $expYear = null,
        // The gateway that tokenised it (owner decision, 2026-11-01); omitted,
        // the bound tenant's active gateway.
        ?string $provider = null,
    ): PaymentMethodRef;

    /**
     * Records the customer's consent to future charges (specifikáció 12.3).
     *
     * `$countryCode` and not an address: where consent was given is the
     * question, and the twelfth prohibition answers how much of it we keep.
     *
     * It MUST be derived server-side from the request's IP address at the
     * moment of consent — never taken from a field the client sends, and never
     * copied from the billing address. Since #73 it is the tax decision's
     * second, independent piece of location evidence (specifikáció 11.2;
     * `mandateCountryFor()`): filled from the customer's own statement, one
     * declaration would count as two and the customer could choose their VAT
     * country. No public endpoint may accept it as input (second reviewer,
     * PR #63).
     */
    public function acceptMandate(
        string $paymentMethodId,
        string $textVersion,
        string $text,
        ?string $countryCode = null,
    ): MandateRef;

    /**
     * Pays a billing document with the customer present.
     *
     * Called twice, it returns the payment that already exists rather than
     * opening a second one.
     */
    public function payDocument(string $billingDocumentId, string $paymentMethodId): PaymentRef;

    /**
     * Charges a stored method while the customer is away.
     *
     * Refused without a live mandate. If the issuer asks for the customer, the
     * payment stops at `requires_action` and an event is raised — never a
     * silent retry (specifikáció 12.3).
     */
    public function chargeOffSession(string $billingDocumentId, string $paymentMethodId): PaymentRef;

    /**
     * Tries a live payment again with a different stored method.
     *
     * The state machine says a refused card leaves the payment at
     * `requires_payment_method` — alive, and worth another card. Without this
     * there is no way to offer one: the payment holds the document, the
     * refused method is pinned to it, and the invoice can never be collected.
     *
     * Refused for a payment that has settled or ended. Those are answered with
     * a refund or a new payment, not by trying again.
     */
    public function retryWith(string $paymentId, string $paymentMethodId): PaymentRef;

    /**
     * Abandons a live payment, freeing the document.
     *
     * The honest way out of a payment nobody will complete — the customer gave
     * up at the 3DS screen, or support decided to bill differently. Refused
     * once money has settled, and refused while the outcome is unknown: a
     * payment that may have gone through must not release the document.
     */
    public function cancel(string $paymentId, string $reason): PaymentRef;

    /**
     * Gives money back, up to what was taken and no further.
     *
     * `$reference` names the refund the caller means — a support ticket, a
     * credit note, a dunning write-off — and is what makes calling twice
     * safe. Derived from the row count instead, a retry after a failed write
     * gets a *new* key, and the provider gives the money back a second time:
     * a random number wearing a key's name, which is what the third
     * prohibition is about.
     */
    public function refund(string $paymentId, Money $amount, string $reasonCode, string $reference): RefundRef;

    /**
     * Removes a stored method from the provider and from us.
     *
     * Used by dunning when a refusal says the card must not be tried again.
     */
    public function detachPaymentMethod(string $paymentMethodId, string $reason): void;

    /**
     * A stored method this customer can still be charged with, if there is one.
     *
     * Here rather than a query in the caller because "usable" is this module's
     * word: a detached method is a row that still exists and must never be
     * charged, and a method with no live mandate cannot be charged off-session
     * at all. A caller reading the table would have to know both, and would
     * eventually forget one.
     *
     * @return string|null null when there is nothing to charge — which is not
     *                     a failure, and must not be treated as a decline
     */
    public function usablePaymentMethodFor(string $customerId): ?string;

    /**
     * The country the customer gave their mandate from, for the method that
     * would be charged (specifikáció 21.4: a country, never an address).
     *
     * The tax decision's second piece of location evidence (specifikáció
     * 11.2): a cross-border consumer needs two that agree, and the billing
     * address is only one. Null when there is no usable method or its mandate
     * did not record a country.
     */
    public function mandateCountryFor(string $customerId): ?string;

    /**
     * Where the card that would be charged was issued (#107 (a)): location
     * evidence a VPN does not move, as the provider reported it. Null when
     * there is no usable method or the provider named no country.
     */
    public function paymentMethodCountryFor(string $customerId): ?string;

    /**
     * Whether money that settled against a billing document is still ours —
     * settled, less what has DEFINITELY gone back (succeeded refunds, lost
     * disputes), whatever became of the document afterwards.
     *
     * The question a VAT reversal has to ask (PR #81 review): a written-off
     * claim that money later arrived on (`payment.money_after_close`) and was
     * kept has been recovered, and reducing output tax on it under Áfa tv.
     * 77. § (7) would be a false return. Money that arrived and was given
     * back recovered nothing. An in-flight refund does not count as gone: if
     * it fails, the money stayed, and the error must fall on the side of not
     * reversing.
     */
    public function retainsMoneyFor(string $billingDocumentId): bool;

    /**
     * Which of these documents have money already on its way — a payment the
     * provider reports as `processing` (HUMAN-QUEUE #67, owner decision
     * 2026-10-15). The entitlement ladder holds for those (bounded by
     * `in_flight_grace_days`): the customer paid, and their access must not be
     * taken by a decision nobody made yet. `requires_action` is not in flight —
     * the customer still has to act. One query for many documents: the ladder
     * asks once per pass, not once per process.
     *
     * @param  list<string>  $billingDocumentIds
     * @return list<string> those with money in flight
     */
    public function documentsWithMoneyInFlight(array $billingDocumentIds): array;

    /**
     * Whether the tenant's gateway account takes NEW money (HUMAN-QUEUE #71
     * b). Asked BEFORE a sale is raised — an invoice issued, its VAT owed, and
     * then a charge refused, is the outcome worse than no sale.
     */
    /**
     * `$provider`: the gateway that would take the money (owner decision,
     * 2026-11-01 — a card saved at another gateway is charged there).
     * Omitted: whether EVERY gateway the tenant charges through takes new
     * money — its active one and every one holding a usable card of it (the
     * dunning ladder's hold).
     */
    public function takesNewCharges(?string $provider = null): bool;

    /**
     * Whether the gateway holding this stored card takes new money — the
     * question a sale about to be charged on that card asks (owner decision,
     * 2026-11-01: a stop on another gateway of the tenant does not refuse it).
     */
    public function takesNewChargesOn(string $paymentMethodId): bool;

    /**
     * Detaches every stored method of a customer who is being forgotten, and
     * clears what identifies the card — the brand and the last four digits
     * (M6.6). The rows stay, because payments point at them.
     *
     * @return int how many methods the provider could NOT be told about; the
     *             local detach stands regardless, and the count is for a person
     */
    public function forgetPaymentMethods(string $customerId): int;

    /**
     * Records a chargeback the provider has told us about.
     *
     * Keyed by the provider's own reference, so the same dispute reported
     * twice — which webhooks do — is one row.
     */
    public function openDispute(
        string $paymentId,
        string $gatewayReference,
        DisputeState $state,
        Money $amount,
        ?DisputeReason $reason = null,
        ?Carbon $respondBy = null,
        /**
         * When the provider opened it, on its clock.
         *
         * The reconciliation windows on the provider's ledger, and a dispute
         * reaches us only through a webhook — queued, retried, sometimes
         * replayed out of a dead letter days later. Dated by our own clock it
         * lands in a different window from the movement it describes: a
         * missing event in one month, an unknown transaction in the next, for
         * one correct dispute.
         *
         * Absent, the dispute is recorded but is not a movement yet. That is
         * deliberate: a movement on the wrong day is two confident false items
         * in two months, and a missing one is an obviously incomplete row.
         */
        ?Carbon $openedAt = null,
        /**
         * When the provider resolved it, if it arrived already decided.
         *
         * Separate from `$openedAt` because they are separate facts on the
         * provider's side too — the dispute's `created` for one, a second
         * balance transaction for the other. Absent, the row simply has no
         * resolution date, which is an obviously incomplete row; taken from
         * the opening it would be a confident wrong one.
         */
        ?Carbon $resolvedAt = null,
    ): DisputeRef;

    /**
     * Moves a dispute along its lifecycle.
     *
     * A lost dispute raises the decision the rest of the system needs
     * (specifikáció 12.6): the money is gone, the fee is an expense, and the
     * customer's entitlement is revoked unless somebody overrides it.
     */
    public function advanceDispute(string $disputeId, DisputeState $to, ?Carbon $resolvedAt = null): DisputeRef;

    /**
     * Asks the provider about one of its objects and writes down the answer.
     *
     * The other half of the fourth prohibition (specifikáció 12.5): a webhook
     * is a reason to ask, and this is the asking. Nothing here reads a field
     * out of a notification — the caller passes a reference and a kind, and
     * what the provider says about that object is what gets recorded.
     *
     * Idempotent: called twice for the same reference it asks twice and
     * arrives at the same state, because the provider's answer is the same
     * both times. A tenant must be bound — the caller resolves it through
     * GatewayObjectOwners first.
     */
    /**
     * `$provider`: the gateway whose event asked (owner decision, 2026-11-01)
     * — it answers for its own objects. Omitted, the owner register decides.
     */
    public function syncFromProvider(string $gatewayReference, GatewayObjectKind $kind, ?string $provider = null): void;

    public function find(string $paymentId): PaymentRef;

    /**
     * The payment whose newest OFF-SESSION attempt was made at or after a
     * moment, if any. The state returned is the PAYMENT's — an attempt the
     * payment has not settled yet leaves it in `requires_confirmation`, i.e.
     * in doubt — one the merchant initiated, never one the customer
     * made themselves. For a caller that may have asked before and lost the
     * answer: a dunning pass that died between the provider call and
     * recording it.
     */
    public function latestOffSessionFor(string $billingDocumentId, Carbon $since): ?PaymentRef;
}

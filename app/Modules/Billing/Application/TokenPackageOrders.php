<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\TokenPackageDocuments;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Billing\Domain\Orders\NoPaymentMethod;
use App\Modules\Billing\Domain\Orders\TokenCredit;
use App\Modules\Billing\Domain\Orders\TokenOrder;
use App\Modules\Billing\Domain\Orders\TokenOrderNothingUnspent;
use App\Modules\Billing\Domain\Orders\TokenOrderStatus;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Payments\Domain\Contracts\ChargingPolicy;
use App\Modules\Payments\Domain\Contracts\DisputeLosses;
use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\GatewayTakesNoNewCharges;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Tenancy\TenantOffboarded;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;

/**
 * Token package orders (M6.4b PR 4).
 *
 * An order IS its billing document — there is no second record to disagree
 * with it. Its id comes from the caller's idempotency key, so a retried POST
 * lands on the same document even when the first attempt died half way.
 *
 * Placing one opens the document with the Tax module's decision and, when
 * the tax is decided, finalises it and charges it in the same call: the day
 * of supply the invoice states and the moment the ledger books are then the
 * same day. A sale parked for a tax review is finalised by the billing cycle
 * once decided — but only within its day of supply; past it, the draft is
 * abandoned and the customer orders again (`RunBillingCycle`).
 *
 * The charge is off-session, on the card with a mandate, and only with
 * PAYMENTS_LIVE on: the null gateway answers every charge with success.
 */
final readonly class TokenPackageOrders
{
    /** Fixed forever: changing it would give a retried order a new document. */
    private const NAMESPACE = '0193fa21-5d7c-7e18-9a3b-4c8d2e6f1b90';

    public function __construct(
        private TokenPackageDocuments $documents,
        private BillingDocuments $billing,
        private Payments $payments,
        private PaymentBrowse $paymentBrowse,
        private TenantContext $tenants,
        private TokenWallets $wallets,
        private DatabaseManager $database,
        // Named apart from `$tenants` above (`TenantContext`, the bound
        // tenant's id) — this answers a different question, whether that
        // tenant has left.
        private Tenants $tenantStanding,
        private ChargingPolicy $charging,
        private DisputeLosses $disputeLosses,
    ) {}

    /**
     * The order's id, from who asked and with which key.
     *
     * The client is part of it, so that after the idempotency record's day two
     * consumer apps of one tenant reusing a key get two orders. WITHIN that
     * day the middleware's own key space is the tenant — the same key from
     * two clients is one request there — which the OpenAPI states. The key
     * binds its order FOR GOOD: reusing it for another sale is refused
     * (`OrderKeyReused`).
     */
    public function idFor(string $clientId, string $orderKey): string
    {
        return Uuid::uuid5(self::NAMESPACE, $this->tenants->id().':'.$clientId.':'.$orderKey)->toString();
    }

    public function place(string $customerId, string $packageId, string $clientId, string $orderKey): TokenOrder
    {
        $id = $this->idFor($clientId, $orderKey);

        if ($this->documents->sale($id) === null && $this->live() && $this->payments->usablePaymentMethodFor($customerId) === null) {
            // Refused before anything is raised: an invoice with no card to
            // charge is one nobody collects.
            throw NoPaymentMethod::forCustomer();
        }

        // The gateway of the card this order would be charged on (owner
        // decision, 2026-11-01): a stop on another gateway does not refuse it.
        $card = $this->live() ? $this->payments->usablePaymentMethodFor($customerId) : null;

        if ($this->documents->sale($id) === null && $card !== null && ! $this->payments->takesNewChargesOn($card)) {
            // The same, for an account the owner switched off (HUMAN-QUEUE #71
            // b): nothing is raised that could not be charged.
            throw GatewayTakesNoNewCharges::for('payments');
        }

        // HUMAN-QUEUE #80 review (PR #100), SHOULD #1: refused HERE, before
        // ANYTHING is raised — not only after `chargeOffSession` refuses.
        // The earlier shape left an ISSUED, UNCHARGED invoice nobody would
        // ever collect: `complete()` finalises a draft whose tax is already
        // decided in the very same call, well before the charge step, so
        // the Payments choke point alone was always one step too late for a
        // BRAND NEW order. Same condition as the two checks above — only a
        // fresh order (no existing draft this call would retry) is refused
        // here; an existing one is `complete()`'s own gate to refuse, next.
        if ($this->documents->sale($id) === null && $this->tenantStanding->isOffboarded()) {
            throw new TenantOffboarded('This tenant has been offboarded; no new token order may be placed.');
        }

        $this->documents->open($id, $customerId, $packageId);
        $this->complete($id);

        return $this->find($id) ?? throw new \LogicException("Token order {$id} vanished after it was placed.");
    }

    /**
     * Finalise a decided draft and charge it once — what the order says it
     * did: `completed`, `no_method`, `abandoned`, or `unchanged`.
     *
     * Safe to repeat: a finalised document is not finalised again, and one
     * that has seen any payment is not charged again — after a failure it is
     * dunning's. A draft whose day of supply has passed, or that has no card
     * to charge while payments are live, is abandoned rather than issued: an
     * invoice nobody collects, with its VAT already owed, is the one outcome
     * worse than no sale.
     */
    public function complete(string $id): string
    {
        $sale = $this->documents->sale($id);

        if ($sale === null) {
            return 'unchanged';
        }

        $document = $sale->document;
        $finalized = false;

        if ($document->status === DocumentStatus::Draft) {
            if ($document->periodEnd->lessThanOrEqualTo(Date::now())) {
                $this->billing->abandonDraft($id, 'supply_day_passed');

                return 'abandoned';
            }

            if ($sale->taxReviewReason !== null) {
                return 'unchanged';
            }

            if ($this->live() && $this->payments->usablePaymentMethodFor($document->customerId) === null) {
                $this->billing->abandonDraft($id, 'no_payment_method');

                return 'abandoned';
            }

            $card = $this->live() ? $this->payments->usablePaymentMethodFor($document->customerId) : null;

            if ($card !== null && ! $this->payments->takesNewChargesOn($card)) {
                // Not issued while the account takes no new money, and NOT
                // abandoned either: the switch is the owner's and temporary,
                // and the next pass completes the sale once it is back on —
                // or abandons it when its day of supply has passed.
                return 'unchanged';
            }

            // HUMAN-QUEUE #80 review (PR #100), SHOULD #1: refused BEFORE
            // finalising — an offboarded tenant gets no ISSUED invoice out
            // of this, let alone a charged one. This is the gate `place()`'s
            // own (above) cannot be: a draft already open before offboarding
            // — or a retried `place()` on an existing draft, which skips
            // `place()`'s check entirely — still reaches `complete()`
            // directly, and this is where it is caught, every time, not
            // only off a fresh order.
            if ($this->tenantStanding->isOffboarded()) {
                throw new TenantOffboarded('This tenant has been offboarded; the draft cannot be finalized.');
            }

            $this->billing->finalize($id);
            $finalized = true;
        }

        // What this call did, so a pass over already-charged documents counts
        // nothing rather than "completed" every hour.
        $done = $finalized ? 'completed' : 'unchanged';

        if (! $this->live() || $this->billing->find($id)->status !== DocumentStatus::Open) {
            return $done;
        }

        // One charge at a time per document: the synchronous order and the
        // hourly pass can both reach here between a finalise and the payment
        // row, and two first charges after one decline would be a retry
        // outside dunning's schedule. The loser counts nothing and the next
        // pass sees the payment.
        $lock = Cache::lock('token-order-charge:'.$id, 60);

        if (! $lock->get()) {
            return $done;
        }

        try {
            if ($this->paymentBrowse->forDocument($id) !== []) {
                return $done;
            }

            return $this->charge($id, $document->customerId, $done);
        } finally {
            $lock->release();
        }
    }

    private function charge(string $id, string $customerId, string $done): string
    {
        $method = $this->payments->usablePaymentMethodFor($customerId);

        if ($method === null) {
            // Issued, and the card went between the check and here — or it
            // was issued by an earlier pass that could not charge. Counted by
            // the cycle and logged, every pass, until somebody acts: it is a
            // real invoice nobody is collecting.
            return 'no_method';
        }

        $this->payments->chargeOffSession($id, $method);

        return 'completed';
    }

    /**
     * A credit note on a paid token order for what is still unspent (M6.4b
     * PR 6): the lot's standing tokens are taken back, and the credit note's
     * net is exactly what they were worth. What was spent was supplied — its
     * revenue and VAT stay.
     *
     * ONE transaction for both: taken back without the credit note, the
     * customer loses tokens for nothing; credited without taking them back,
     * they keep tokens they were refunded for.
     */
    public function creditUnspent(string $id, string $reason, string $idempotencyKey): TokenCredit
    {
        return $this->database->connection()->transaction(function () use ($id, $reason, $idempotencyKey): TokenCredit {
            $sale = $this->documents->sale($id);

            if ($sale === null) {
                throw new \InvalidArgumentException("Billing document {$id} is not a token package sale.");
            }

            if ($sale->document->status !== DocumentStatus::Paid) {
                throw new \InvalidArgumentException("Token order {$id} is {$sale->document->status->value}; an unpaid token sale is voided, not credited.");
            }

            $revoked = $this->wallets->revokeUnspent($id, 'credit:'.$idempotencyKey);

            if ($revoked->tokens === 0 || ! $revoked->value->isPositive()) {
                throw new TokenOrderNothingUnspent("Token order {$id} has nothing unspent to credit.");
            }

            $note = $this->billing->creditTokenSale($id, $revoked->value, $reason, $idempotencyKey);

            return new TokenCredit(
                tokens: $revoked->tokens,
                net: $note->amount->minus($note->tax),
                tax: $note->tax,
                gross: $note->amount,
            );
        });
    }

    /**
     * A lost chargeback on a token order (HUMAN-QUEUE #87, owner decision D8):
     * the unspent tokens go back with the money — but only when the dispute
     * took the WHOLE paid amount. A partial chargeback is a person's call
     * (how many tokens does a 10% loss cost?), not a rule invented here.
     *
     * @return 'not_a_token_sale'|'not_paid'|'partial'|'nothing_unspent'|'credited'
     */
    public function takeBackAfterLostDispute(string $id, string $disputeId): string
    {
        $sale = $this->documents->sale($id);

        if ($sale === null) {
            return 'not_a_token_sale';
        }

        if ($sale->document->status !== DocumentStatus::Paid) {
            return 'not_paid';
        }

        if ($this->disputeLosses->lostOn($id) < $sale->document->total->minus($sale->document->credited)->amountMinor) {
            return 'partial';
        }

        try {
            $this->creditUnspent($id, 'Elvesztett kártyás vita (chargeback): a fel nem használt tokenek visszavonva.', 'dispute-lost:'.$disputeId);
        } catch (TokenOrderNothingUnspent) {
            return 'nothing_unspent';
        }

        return 'credited';
    }

    /** Whether the paid order's tokens are in the wallet. */
    public function credited(string $id): bool
    {
        return $this->wallets->creditedFor($id);
    }

    /**
     * Credit the paid order's tokens to the customer's wallet: the snapshot's
     * count, its lifetime from the payment, and the net — total less tax — as
     * the lot's value, which the ledger releases from the liability as the
     * tokens leave. Idempotent on the document.
     */
    public function creditTokens(string $id, ?Carbon $paidAt = null): bool
    {
        $sale = $this->documents->sale($id);

        if ($sale === null || $sale->document->status !== DocumentStatus::Paid) {
            // Asked to credit something that is not a paid token sale. The
            // listener only asks on `billing_document.paid`, so this is a
            // document that moved since — money may be in and tokens not.
            Log::warning('ventPay was asked to credit tokens for a document that is not a paid token sale.', [
                'billing_document_id' => $id,
                'status' => $sale?->document->status->value,
            ]);

            return false;
        }

        $document = $sale->document;
        $wallet = $this->wallets->open($document->customerId, $sale->productKey);

        // The lifetime runs from the PAYMENT, not from whenever the relay got
        // round to it: a relay catching up after an outage must not give a
        // lot an extra day.
        $from = $paidAt ?? Date::now();

        $this->wallets->creditPaidLot(
            $wallet->id,
            $sale->tokenCount,
            'token-order:'.$id,
            $sale->expiresAfterDays === null ? null : $from->copy()->addDays($sale->expiresAfterDays),
            $document->total->minus($document->tax),
            $id,
        );

        return true;
    }

    public function find(string $id): ?TokenOrder
    {
        $sale = $this->documents->sale($id);

        if ($sale === null) {
            return null;
        }

        $document = $sale->document;

        $status = match ($document->status) {
            // A decided draft is a sale about to be issued; until it is, what
            // the customer is waiting for is the same as a review.
            DocumentStatus::Draft => TokenOrderStatus::TaxReview,
            DocumentStatus::Paid => TokenOrderStatus::Paid,
            DocumentStatus::Void => $document->finalizedAt === null ? TokenOrderStatus::Abandoned : TokenOrderStatus::Canceled,
            // A token document is never written off (decision 5.4); if one
            // were, it is not being paid.
            DocumentStatus::Uncollectible => TokenOrderStatus::Canceled,
            // An unpaid token document is voided, not credited; if one were
            // credited, nothing is being paid for.
            DocumentStatus::Credited => TokenOrderStatus::Canceled,
            DocumentStatus::Open => $this->paymentPending($id) ? TokenOrderStatus::PaymentPending : TokenOrderStatus::AwaitingPayment,
        };

        return new TokenOrder($sale, $status);
    }

    private function paymentPending(string $id): bool
    {
        foreach ($this->paymentBrowse->forDocument($id) as $payment) {
            if (! $payment->state->isFinal()) {
                return true;
            }
        }

        return false;
    }

    /** Live, or test mode with a test-mode gateway (HUMAN-QUEUE #109 b). */
    private function live(): bool
    {
        return $this->charging->mayCharge();
    }
}

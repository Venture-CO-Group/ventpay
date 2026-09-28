<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\TokenPackageDocuments;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Billing\Domain\Orders\NoPaymentMethod;
use App\Modules\Billing\Domain\Orders\TokenOrder;
use App\Modules\Billing\Domain\Orders\TokenOrderStatus;
use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Support\Facades\Config;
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
    ) {}

    public function idFor(string $orderKey): string
    {
        return Uuid::uuid5(self::NAMESPACE, $this->tenants->id().':'.$orderKey)->toString();
    }

    public function place(string $customerId, string $packageId, string $orderKey): TokenOrder
    {
        $id = $this->idFor($orderKey);

        if ($this->documents->sale($id) === null && $this->live() && $this->payments->usablePaymentMethodFor($customerId) === null) {
            // Refused before anything is raised: an invoice with no card to
            // charge is one nobody collects.
            throw NoPaymentMethod::forCustomer();
        }

        $this->documents->open($id, $customerId, $packageId);
        $this->complete($id);

        return $this->find($id) ?? throw new \LogicException("Token order {$id} vanished after it was placed.");
    }

    /**
     * Finalise a decided draft and charge it once. Safe to repeat: a
     * finalised document is not finalised again, and one that has seen any
     * payment is not charged again — after a failure it is dunning's.
     */
    public function complete(string $id): void
    {
        $sale = $this->documents->sale($id);

        if ($sale === null) {
            return;
        }

        if ($sale->document->status === DocumentStatus::Draft && $sale->taxReviewReason === null) {
            $this->billing->finalize($id);
        }

        if (! $this->live() || $this->billing->find($id)->status !== DocumentStatus::Open) {
            return;
        }

        if ($this->paymentBrowse->forDocument($id) !== []) {
            return;
        }

        $method = $this->payments->usablePaymentMethodFor($sale->document->customerId);

        if ($method !== null) {
            $this->payments->chargeOffSession($id, $method);
        }
    }

    public function find(string $id): ?TokenOrder
    {
        $sale = $this->documents->sale($id);

        if ($sale === null) {
            return null;
        }

        $document = $sale->document;

        $status = match ($document->status) {
            DocumentStatus::Draft => $sale->taxReviewReason !== null ? TokenOrderStatus::TaxReview : TokenOrderStatus::AwaitingPayment,
            DocumentStatus::Paid => TokenOrderStatus::Paid,
            DocumentStatus::Void => $document->finalizedAt === null ? TokenOrderStatus::Abandoned : TokenOrderStatus::Canceled,
            // A token document is never written off (decision 5.4); if one
            // were, it is not being paid.
            DocumentStatus::Uncollectible => TokenOrderStatus::Canceled,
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

    private function live(): bool
    {
        return Config::get('ventpay.live.payments') === true;
    }
}

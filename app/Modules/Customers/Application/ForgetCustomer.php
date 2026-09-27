<?php

declare(strict_types=1);

namespace App\Modules\Customers\Application;

use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Domain\CustomerNotForgettable;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;

/**
 * Forgets a customer on request (M6.6 — HUMAN-QUEUE #10, #15, #53).
 *
 * The model is the owner's decision of 2026-09-19: anonymise the person,
 * keep the documents. Billing documents, payments and fiscal documents stay
 * exactly as they are — eight years of accounting retention want them, and
 * the legally required copy of an issued invoice is the provider's record and
 * the archived PDF, not the customer row.
 *
 * Only a customer with nothing live: a subscription that would be invoiced
 * next month, or a document still to be collected, would need the very data
 * being erased. Those are ended first, by a person, on purpose.
 *
 * What lives in append-only tables (change notes, audit references,
 * entitlement snapshots, VIES checks, usage references) is not reachable
 * from the application role; `ventpay:forget-customer` does that part on the
 * owner connection after this has run.
 */
final readonly class ForgetCustomer
{
    public function __construct(
        private Customers $customers,
        private Subscriptions $subscriptions,
        private BillingDocumentBrowse $documents,
        private Payments $payments,
    ) {}

    /**
     * @return int cards the provider could not be told about (0 when all were)
     */
    public function handle(string $customerId): int
    {
        // Exists, or throws — before anything is checked or changed.
        $this->customers->find($customerId);

        if ($this->customers->isForgotten($customerId)) {
            return 0;
        }

        foreach ($this->subscriptions->forCustomer($customerId) as $subscription) {
            if (! $subscription->state->isTerminal()) {
                throw CustomerNotForgettable::liveSubscription($customerId);
            }
        }

        $unsettled = $this->documents->unsettledCountFor($customerId);

        if ($unsettled > 0) {
            throw CustomerNotForgettable::unsettledDocuments($customerId, $unsettled);
        }

        // The cards before the person: a provider failure leaves a detached
        // card and a named customer, which the next run finishes — the other
        // order would leave an anonymous customer with a chargeable card.
        $unreached = $this->payments->forgetPaymentMethods($customerId);

        $this->customers->forget($customerId);

        return $unreached;
    }
}

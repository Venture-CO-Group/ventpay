<?php

declare(strict_types=1);

namespace App\Modules\Customers\Application;

use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Billing\Domain\Contracts\DocumentLinks;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Domain\CustomerNotForgettable;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\FiscalRecords;
use App\Modules\Invoicing\Domain\Contracts\MerchantBillingDetails;
use App\Modules\Payments\Domain\Contracts\CardUpdateLinks;
use App\Modules\Payments\Domain\Contracts\MerchantPaymentLinks;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use Illuminate\Database\DatabaseManager;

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
        private MerchantPaymentLinks $paymentLinks,
        private CardUpdateLinks $cardUpdateLinks,
        private DocumentLinks $documentLinks,
        private FiscalRecords $fiscalRecords,
        private FiscalIssuance $fiscal,
        private MerchantBillingDetails $merchantBilling,
        private DatabaseManager $database,
    ) {}

    /**
     * @return int cards the provider could not be told about (0 when all were)
     */
    public function handle(string $customerId): int
    {
        return (int) $this->database->connection()->transaction(function () use ($customerId): int {
            // Held EXCLUSIVELY for the whole of it. A new subscription or a
            // new card takes the row SHARED inside its own transaction
            // (`Customers::assertWritable`), so neither can land between these
            // checks and the forget — nor after it (second reviewer, PR #65).
            $this->customers->lock($customerId);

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

            // A guest's invoice in a merchant's name that is not issued yet needs the very
            // name and address being erased (Connect V7b).
            $merchantUnissued = $this->merchantBilling->unfinishedDocumentsFor($customerId);

            if ($merchantUnissued > 0) {
                throw CustomerNotForgettable::unissuedInvoices($customerId, $merchantUnissued);
            }

            $documents = $this->documents->documentIdsFor($customerId);
            $unissued = $this->fiscalRecords->unfinishedAmong($documents);

            if ($unissued > 0) {
                // A supply whose invoice is not issued yet: the invoice needs
                // the very name and address being erased.
                throw CustomerNotForgettable::unissuedInvoices($customerId, $unissued);
            }

            if ($documents !== []) {
                // What the invoices were made out to, kept for the corrections
                // the accounting retention still allows (GDPR art. 17(3)(b)).
                $this->fiscal->retainBuyer($customerId);
            }

            // The cards before the person: a card still chargeable here stops
            // the forget (only a provider that missed the detach is counted).
            // The provider call runs inside this transaction: should a later
            // step fail, the local detach rolls back while the provider's
            // stands — an inconsistency, never a charge (the token is dead),
            // and the rerun finishes it.
            $unreached = $this->payments->forgetPaymentMethods($customerId);

            // A link's text is the caller's, and may name the guest anyway.
            $this->paymentLinks->forgetCustomer($customerId);

            // ADR 0007 (GDPR): the customer's live card update links answer
            // as unknown from now on.
            $this->cardUpdateLinks->revokeForCustomer($customerId, 'customer_forgotten');

            // M7.7 (ADR 0007, GDPR): the same for the public document link.
            $this->documentLinks->revokeForCustomer($customerId, 'customer_forgotten');

            // The details kept for the merchants' future invoices; the issued documents'
            // own snapshots stay (retention).
            $this->merchantBilling->forget($customerId);

            $this->customers->forget($customerId);

            return $unreached;
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

use App\Modules\Platform\Domain\Money\Money;

final readonly class IssueInvoiceRequest
{
    public function __construct(
        /** The internal billing document this fiscal document is issued for. */
        public string $documentReference,
        public string $buyerName,
        public Money $total,
        /** Y-m-d; the provider's own dictionary is the adapter's problem. */
        public string $fulfilmentDate,
        /**
         * Derived from the internal operation, never a random number. Issuing
         * is a state-changing call to somebody else's system, and specifikáció
         * 13.2 puts a retry loop in front of it: without a key, a repeated job
         * asks for a second real invoice.
         */
        public string $idempotencyKey,
    ) {}
}

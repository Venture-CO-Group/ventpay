<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * A credit note as the rest of the system sees it.
 *
 * It exists because Invoicing needed one. The first version of the fiscal
 * correction read `billing_document_credits` straight out of the database —
 * the tenth prohibition, and the very crossing this module's own issuance
 * class describes as already fixed once: *the day Billing changes a column,
 * Invoicing breaks with no import anybody could have grepped for*. The
 * boundary test could not catch it either, because it looks at namespaces and
 * a raw table name has none.
 *
 * So the credit note gets a shape, like the document it corrects.
 */
final readonly class CreditNoteRef
{
    public function __construct(
        public string $id,
        public string $billingDocumentId,
        /** Gross, and positive: what this credit note takes off the document. */
        public Money $amount,
        /** Its share of the document's frozen tax, apportioned when it was issued. */
        public Money $tax,
        /** What stops being owed to us. */
        public Money $receivableRelief,
        /** What starts being owed to them. */
        public Money $refundDue,
        /** The operator's own words. */
        public string $reason,
        public string $idempotencyKey,
        public Carbon $issuedAt,
    ) {}
}

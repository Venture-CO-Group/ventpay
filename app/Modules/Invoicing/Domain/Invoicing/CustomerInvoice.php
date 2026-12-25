<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * An issued fiscal document, as a consumer app may show it.
 *
 * NOT HERE, as in `FiscalRecord`: the provider's own id, the idempotency key
 * and the archive path — internal handles — and the NAV status, which
 * ventPay never establishes (the sixth prohibition).
 */
final readonly class CustomerInvoice
{
    public function __construct(
        public string $id,
        public string $billingDocumentId,
        public string $customerId,
        public FiscalDocumentKind $kind,
        /** The invoicer's serial number. Never generated here. */
        public string $number,
        /** False for a placeholder driver's number no tax authority will see. */
        public bool $isFiscal,
        /** Null where the document carries no amount (a storno). */
        public ?Money $total,
        public Carbon $issuedAt,
        public bool $pdfAvailable,
        /** The issuer as the invoice named it when it went out; null for a row from before it was kept. */
        public ?string $issuerName = null,
        /** The payment due date the invoice itself carried; null where none was kept. */
        public ?Carbon $dueOn = null,
    ) {}
}

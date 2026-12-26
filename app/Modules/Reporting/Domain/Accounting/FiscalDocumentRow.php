<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Accounting;

use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

final readonly class FiscalDocumentRow
{
    public function __construct(
        /** The invoicer's own serial number, as stored. Never generated here. */
        public string $number,
        public string $kind,
        public Carbon $issuedAt,
        public string $billingDocumentId,
        public bool $isFiscal,
        /** Of the billing document, and only for an invoice: a storno's sign is not guessed. */
        public ?Money $total,
        public ?Money $tax,
    ) {}
}

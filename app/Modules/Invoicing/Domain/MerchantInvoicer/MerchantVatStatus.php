<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantInvoicer;

/** ADR 0012 8. (b): the merchant's own VAT position. */
enum MerchantVatStatus: string
{
    /** Alanyi adómentes: no rate on the invoice, the approved note instead (V7b). */
    case SubjectExempt = 'subject_exempt';
    case VatRegistered = 'vat_registered';
}

<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantFiscal;

use RuntimeException;

/** A final invoice "after the appointment" that cannot be opened — before anything is written. */
final class FinalInvoiceRefused extends RuntimeException
{
    public function __construct(public readonly FinalInvoiceRefusal $refusal)
    {
        parent::__construct($refusal->value);
    }
}

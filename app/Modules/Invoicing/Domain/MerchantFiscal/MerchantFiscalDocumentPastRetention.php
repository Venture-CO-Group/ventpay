<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantFiscal;

use InvalidArgumentException;

/**
 * A never-issued merchant fiscal document older than the retention bound
 * (v1.36.0): its buyer snapshot has been — or is about to be — forgotten by
 * `ventpay:prune-merchant-fiscal`, so issuing it now would put the guest's
 * CURRENT details on a supply from more than ten years ago. It does not go
 * back in the queue.
 */
final class MerchantFiscalDocumentPastRetention extends InvalidArgumentException
{
    public static function for(string $documentId): self
    {
        return new self("The merchant fiscal document {$documentId} never issued and is past its retention bound: its buyer snapshot is forgotten, so it cannot be reopened.");
    }
}

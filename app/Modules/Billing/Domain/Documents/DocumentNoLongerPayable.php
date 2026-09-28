<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use InvalidArgumentException;

/**
 * A document closed without being paid — voided, credited in full, or
 * written off — was asked to be marked paid.
 *
 * Its own type because the caller has to tell it apart from a mistake. A
 * settlement that read the document open and lost the race to a void or a
 * full credit note is money that really arrived, and the payer has to raise
 * it rather than roll its whole settlement back (HUMAN-QUEUE #65 review).
 */
final class DocumentNoLongerPayable extends InvalidArgumentException
{
    public function __construct(
        public readonly string $documentId,
        public readonly DocumentStatus $status,
    ) {
        parent::__construct("Billing document {$documentId} is {$status->value}, which cannot be paid.");
    }
}

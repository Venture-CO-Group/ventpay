<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Query;

/**
 * What one billing document moved on an account class, in forint minor units
 * and signed as the account books it: credits less debits.
 *
 * A null document is the entries that name none — a manual entry, a fee. They
 * are a row of their own and never dropped: the rows of a window must add up
 * to the ledger's own total for it, bit for bit.
 */
final readonly class DocumentPosting
{
    public function __construct(
        public ?string $documentId,
        public int $hufMinor,
    ) {}
}

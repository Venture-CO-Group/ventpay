<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

use App\Modules\Invoicing\Domain\Invoicing\FiscalRegisterRow;
use Illuminate\Support\Carbon;

/**
 * The fiscal documents an accounting period contains (M7.10).
 *
 * Read-only, and the invoicer's numbers only: a document without a stored
 * number is not in the list, whatever state it is in. Window `[from, to)` on
 * the invoicer's issue instant, oldest first, by number within a moment.
 */
interface FiscalDocumentRegister
{
    /**
     * @return list<FiscalRegisterRow>
     */
    public function issuedBetween(Carbon $from, Carbon $to): array;
}

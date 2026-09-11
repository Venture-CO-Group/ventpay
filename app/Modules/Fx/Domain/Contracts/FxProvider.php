<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain\Contracts;

use App\Modules\Fx\Domain\FxQuote;

/**
 * Where exchange rates come from (specifikáció 7).
 *
 * One quote, for one currency, on one day — because the specification is
 * explicit that the tax moment and the ledger moment are different days, and
 * an interface that hid the date would make that distinction impossible.
 */
interface FxProvider
{
    /**
     * @param  string  $quoteDate  ISO-8601 date (Y-m-d)
     */
    public function quote(string $currency, string $quoteDate): FxQuote;
}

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
 *
 * The contract an implementation has to keep: answer for **the day that was
 * asked for**, or throw `UnknownFxCurrency`. Never the nearest day instead.
 * A source that publishes only on business days has nothing for a Saturday, and
 * quietly answering with Friday's figure would be the estimation the
 * specification forbids, done one layer too deep for anybody to see it — the
 * decision about how old a quotation may be belongs to the converter, which has
 * a threshold and says so out loud. The loader refuses a quotation whose
 * currency or day is not the one it asked for.
 */
interface FxProvider
{
    /**
     * @param  string  $quoteDate  ISO-8601 date (Y-m-d)
     */
    public function quote(string $currency, string $quoteDate): FxQuote;
}

<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain\Contracts;

use App\Modules\Fx\Domain\FxQuote;
use App\Modules\Fx\Domain\FxSourceUnavailable;
use App\Modules\Fx\Domain\FxSourceUnreadable;
use App\Modules\Fx\Domain\UnknownFxCurrency;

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
     * The three failures below are not interchangeable, and the difference is
     * operational rather than cosmetic: the loader steps over the first,
     * tolerates the second one currency at a time, and abandons the whole day
     * on the third. An adapter that raises something of its own for a single
     * bad field therefore takes every other currency down with it, and three
     * days later every foreign currency conversion refuses. Raise one of these.
     *
     * @param  string  $quoteDate  ISO-8601 date (Y-m-d)
     *
     * @throws UnknownFxCurrency the source does not
     *                           quote this currency on
     *                           this day — an answer,
     *                           not a failure
     * @throws FxSourceUnreadable this quotation's own
     *                            fields make no sense;
     *                            the day's others are
     *                            unaffected
     * @throws FxSourceUnavailable the source gave no
     *                             usable answer at all —
     *                             true for every
     *                             currency, so asking
     *                             again per currency is
     *                             work for nothing
     */
    public function quote(string $currency, string $quoteDate): FxQuote;
}

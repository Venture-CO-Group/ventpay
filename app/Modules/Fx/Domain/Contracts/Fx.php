<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain\Contracts;

use App\Modules\Fx\Domain\FxConversion;
use App\Modules\Fx\Domain\FxRateTooOld;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;

/**
 * The one way money changes currency (specifikáció 7).
 *
 * Every conversion goes through here so that three things have exactly one
 * place to hold: the rate is never invented, the result carries the id of the
 * quotation it used, and an amount is rounded once in its life — a conversion
 * through a pivot currency computes in one expression rather than converting
 * twice.
 */
interface Fx
{
    /**
     * @param  string  $onDate  the day whose quotation applies, Y-m-d
     *
     * @throws FxRateTooOld when the newest quotation is
     *                      past the staleness threshold
     */
    public function convert(Money $amount, Currency $into, string $onDate): FxConversion;
}

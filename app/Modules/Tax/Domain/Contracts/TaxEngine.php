<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain\Contracts;

use App\Modules\Tax\Domain\TaxContext;
use App\Modules\Tax\Domain\TaxDecision;
use App\Modules\Tax\Domain\UndeterminableTax;

/**
 * The one place a tax treatment is decided (specifikáció 11).
 *
 * One method, deliberately. Every caller asks the same question and gets the
 * same kind of answer, which is what makes the rule auditable: a second entry
 * point taking a shortcut for "simple" cases is how two documents on the same
 * facts end up charged differently.
 */
interface TaxEngine
{
    /**
     * @throws UndeterminableTax when no rate is on file for a country the tree
     *                           says to charge, or no rule matched at all —
     *                           never a fallback rate
     */
    public function determine(TaxContext $context): TaxDecision;
}

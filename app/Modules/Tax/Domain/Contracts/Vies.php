<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain\Contracts;

use App\Modules\Tax\Domain\ViesOutcome;
use App\Modules\Tax\Domain\ViesUnavailable;

/**
 * Verification of a community VAT number (specifikáció 11.3).
 *
 * @throws ViesUnavailable the service did not answer and no check on file is
 *                         recent enough to stand in — never conflated with an
 *                         invalid number
 */
interface Vies
{
    public function check(string $vatNumber): ViesOutcome;
}

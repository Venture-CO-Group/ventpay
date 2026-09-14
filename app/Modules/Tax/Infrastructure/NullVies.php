<?php

declare(strict_types=1);

namespace App\Modules\Tax\Infrastructure;

use App\Modules\Tax\Domain\Contracts\Vies;
use App\Modules\Tax\Domain\ViesOutcome;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

/**
 * No verification, and therefore no confirmations.
 *
 * Every number comes back unverified, and that is the whole design. The obvious
 * fake — "valid, so the tests pass" — would make the system issue zero-rated
 * reverse-charge invoices to anybody with credentials absent, which is the one
 * outcome a null driver must never produce: a document stating to a tax
 * authority that no VAT was due, on the strength of a check nobody performed.
 *
 * Invalid rather than an exception, because the engine has a defined path for
 * an invalid number — the customer is treated as a consumer and VAT is charged.
 * Charging is the safe direction to be wrong in.
 */
final readonly class NullVies implements Vies
{
    public function check(string $vatNumber): ViesOutcome
    {
        if (preg_match('/^[A-Z]{2}[0-9A-Z]{2,18}$/', strtoupper(trim($vatNumber))) !== 1) {
            throw new InvalidArgumentException("'{$vatNumber}' is not a community VAT number.");
        }

        return new ViesOutcome(
            valid: false,
            checkedAt: Date::now(),
            // No consultation number, because there was no consultation. A
            // fabricated one would look like evidence in an audit.
            consultationNumber: null,
            checkId: null,
        );
    }
}

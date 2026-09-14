<?php

declare(strict_types=1);

namespace App\Modules\Tax\Infrastructure;

use App\Modules\Tax\Domain\Contracts\Vies;
use App\Modules\Tax\Domain\VatNumber;
use App\Modules\Tax\Domain\ViesOutcome;
use Illuminate\Support\Facades\Date;

/**
 * No verification, and therefore no confirmations.
 *
 * Every number comes back unverified, and that is the whole design. The obvious
 * fake — "valid, so the tests pass" — would make the system issue zero-rated
 * reverse-charge invoices to anybody with credentials absent, which is the one
 * outcome a null driver must never produce: a document stating to a tax
 * authority that no VAT was due, on the strength of a check nobody performed.
 *
 * Unverified rather than an exception, because the engine has a defined path
 * for a number that did not check out — the customer is treated as a consumer
 * and VAT is charged. Charging is the safe direction to be wrong in. A
 * malformed number is a different matter and still throws, through the same
 * shared type the live adapter uses.
 */
final readonly class NullVies implements Vies
{
    public function check(string $vatNumber): ViesOutcome
    {
        // Through the shared type, like the live adapter. Written separately it
        // drifted: this one trimmed only the edges, so 'HU 12345678' — which
        // the context accepts and the live adapter handles — threw out of the
        // default driver, which is what runs everywhere INVOICING_LIVE is off.
        VatNumber::parse($vatNumber);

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

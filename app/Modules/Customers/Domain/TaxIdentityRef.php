<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

use Illuminate\Support\Carbon;

/**
 * A VAT number or equivalent, and whether anybody has confirmed it.
 *
 * `validatedAt` null means NEVER CHECKED, which is not the same as invalid —
 * the tax decision tells those apart (specifikáció 11.3), and so must the
 * screen, or a support person reads "no date" as "no problem".
 */
final readonly class TaxIdentityRef
{
    public function __construct(
        public string $kind,
        public string $value,
        public string $country,
        public ?Carbon $validatedAt,
    ) {}
}

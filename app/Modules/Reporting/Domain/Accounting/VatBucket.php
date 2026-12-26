<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Accounting;

use App\Modules\Platform\Domain\Money\Money;

final readonly class VatBucket
{
    public const UNCLASSIFIED = 'unclassified';

    public function __construct(
        /** A `TaxTreatment` value (domestic, oss, reverse_charge, outside_scope, manual_review) or `unclassified`. */
        public string $treatment,
        /** The place of supply; null when none was decided. */
        public ?string $country,
        /** Basis points; null when no determination was recorded. */
        public ?int $rateBps,
        public Money $net,
        public Money $vat,
        public int $documents,
    ) {}
}

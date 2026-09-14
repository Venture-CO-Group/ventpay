<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

use Illuminate\Support\Carbon;

/**
 * The answer about a VAT number, and when it was really obtained.
 *
 * `fromCache` and `checkedAt` are not decoration. Specifikáció 11.3 allows a
 * recent successful check to stand in when the service is down, and a document
 * issued on that basis is issued on a check from another day — the invoice's
 * defence in an audit is the consultation number and its date, so the decision
 * has to be able to say which it used rather than implying it asked just now.
 */
final readonly class ViesOutcome
{
    public function __construct(
        public bool $valid,
        public Carbon $checkedAt,
        public ?string $consultationNumber,
        public ?string $checkId,
        public bool $fromCache = false,
    ) {}
}

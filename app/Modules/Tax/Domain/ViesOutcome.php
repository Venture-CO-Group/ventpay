<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

use Illuminate\Support\Carbon;

/**
 * The answer about a VAT number, and when it was really obtained.
 *
 * `fromCache` and `checkedAt` are not decoration. Specifikáció 11.3 allows a
 * recent successful check to stand in when the service is down, and a document
 * issued on that basis rests on a check from another day.
 *
 * The decision does not copy them: it cites the check's id, and the row it
 * points at carries its own `requested_at`. That is deliberate — two copies of
 * a date drift — but it means a reader has to follow the citation to see how
 * old the verification was. The fields here are for the caller deciding what to
 * do next, not for the record.
 */
final readonly class ViesOutcome
{
    public function __construct(
        public bool $valid,
        public Carbon $checkedAt,
        public ?string $consultationNumber,
        public ?string $checkId,
        public bool $fromCache = false,
        /**
         * The trader's name as the service holds it (#75); null where the
         * member state does not disclose one.
         */
        public ?string $traderName = null,
    ) {}
}

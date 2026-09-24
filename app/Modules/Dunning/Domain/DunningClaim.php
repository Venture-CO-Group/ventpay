<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

use Illuminate\Support\Carbon;

/**
 * A pass's hold on one due moment of a process, taken before the card is
 * asked.
 */
final readonly class DunningClaim
{
    public function __construct(
        /**
         * When an EARLIER pass claimed and never recorded — it died somewhere
         * after claiming, for this moment or an earlier one. An attempt may have happened
         * since then; ask Payments before asking the card. Null: a fresh claim.
         */
        public ?Carbon $abandonedAt = null,
        /** The moment that abandoned claim was for — not necessarily today's. */
        public ?Carbon $abandonedFor = null,
        /** When THIS claim was taken — what a release matches on. */
        public ?Carbon $claimedAt = null,
    ) {}
}

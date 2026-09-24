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
         * When an EARLIER pass claimed this same moment and never recorded
         * it — it died somewhere after claiming. An attempt may have happened
         * since then; ask Payments before asking the card. Null: a fresh claim.
         */
        public ?Carbon $abandonedAt = null,
    ) {}
}

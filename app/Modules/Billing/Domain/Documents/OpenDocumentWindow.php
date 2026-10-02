<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use Illuminate\Support\Carbon;

/**
 * An open, run-raised document's two clocks — when it was finalised, and
 * when its period ended (HUMAN-QUEUE #95 b; PR #101 review, BLOCKING B1).
 *
 * The first-charge window is decided PER DOCUMENT, against both clocks: the
 * cycle used to collect candidates with a single cutoff and decide nothing
 * else per document, which is exactly how one tenant's whole stop history
 * ended up extending the window for a document that stop never overlapped.
 */
final readonly class OpenDocumentWindow
{
    public function __construct(
        public string $id,
        public Carbon $finalizedAt,
        public Carbon $periodEnd,
    ) {}
}

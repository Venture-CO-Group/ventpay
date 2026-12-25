<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\DocumentLinks;

use App\Modules\Billing\Domain\Documents\LineKind;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/** One printed line of the public page: the frozen net and tax, and their sum. */
final readonly class DocumentPageLine
{
    public function __construct(
        public LineKind $kind,
        public int $quantity,
        public Money $net,
        public Money $tax,
        public Money $gross,
        public Carbon $periodStart,
        public Carbon $periodEnd,
    ) {}
}

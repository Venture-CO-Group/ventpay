<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * A billing document as the rest of the system sees it.
 */
final readonly class DocumentRef
{
    public function __construct(
        public string $id,
        public string $subscriptionId,
        public string $customerId,
        public DocumentStatus $status,
        public Carbon $periodStart,
        public Carbon $periodEnd,
        public Money $subtotal,
        public Money $discount,
        public Money $tax,
        public Money $total,
        public ?Carbon $finalizedAt = null,
        public ?Carbon $voidedAt = null,
    ) {}
}

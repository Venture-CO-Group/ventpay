<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * A plan change stays inside the product the subscription is for.
 *
 * A customer holds one running subscription per product, and the checkout
 * enforces it. Moving a ventTask subscription onto a ventMail plan would go
 * round that rule: next to a ventMail subscription already running, both
 * would bill every period, and the ventTask access would end unasked. Another
 * product is another checkout.
 */
final class PlanOfAnotherProduct extends RuntimeException implements Conflict
{
    public static function make(string $subscriptionId, string $planVersionId): self
    {
        return new self("Plan version {$planVersionId} belongs to another product than subscription {$subscriptionId}.");
    }

    public function problemType(): string
    {
        return 'plan-of-another-product';
    }
}

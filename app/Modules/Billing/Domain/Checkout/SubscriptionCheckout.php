<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Checkout;

use App\Modules\Payments\Domain\Checkout\CheckoutRef;
use App\Modules\Subscriptions\Domain\SubscriptionRef;

final readonly class SubscriptionCheckout
{
    /**
     * @param  list<string>  $billingMissing  what an invoice still needs, asked for by the caller
     */
    public function __construct(
        public CheckoutRef $checkout,
        public SubscriptionRef $subscription,
        public array $billingMissing,
        public int $quantity = 1,
    ) {}
}

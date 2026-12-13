<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Checkout;

/**
 * A billing-portal session: the provider's address, and ventPay's own
 * short-lived link that leads to it (`/r/{token}`, v1.33.0).
 */
final readonly class PortalSession
{
    public function __construct(
        public string $url,
        public string $hostedUrl,
    ) {}
}

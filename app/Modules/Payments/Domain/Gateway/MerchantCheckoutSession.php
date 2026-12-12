<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use Illuminate\Support\Carbon;

/**
 * The provider's answer to a merchant checkout: its own reference — the only
 * key an incoming event may later resolve by — and the hosted page, which
 * ventPay hands out only behind its own `/r/{token}` link.
 */
final readonly class MerchantCheckoutSession
{
    public function __construct(
        public string $reference,
        public string $url,
        public Carbon $expiresAt,
    ) {}
}

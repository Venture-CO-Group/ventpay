<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Checkout;

use App\Modules\Payments\Domain\Gateway\CheckoutStatus;
use Illuminate\Support\Carbon;

final readonly class CheckoutRef
{
    public function __construct(
        public string $id,
        public string $customerId,
        /** The caller's own label for what the checkout is for, quoted back on completion. */
        public string $clientReference,
        public CheckoutStatus $status,
        /** Only on the answer to start(); never stored, so never read back. */
        public ?string $url,
        public ?Carbon $expiresAt,
        public ?Carbon $completedAt,
        public ?string $paymentMethodId,
        /** ventPay's own `/r/{token}` link to `url` (v1.33.0); only on the answer to start(). */
        public ?string $hostedUrl = null,
    ) {}
}

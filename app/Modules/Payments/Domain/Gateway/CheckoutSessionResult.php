<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use Illuminate\Support\Carbon;

final readonly class CheckoutSessionResult
{
    public function __construct(
        public string $reference,
        public CheckoutStatus $status,
        /** Where the customer is sent. Handed to the caller, never stored, never logged. */
        public ?string $url,
        /** The provider-side customer the session belongs to. */
        public ?string $customerReference,
        /** The card-saving operation inside the session, once there is one. */
        public ?string $setupReference,
        public ?Carbon $expiresAt,
    ) {}
}

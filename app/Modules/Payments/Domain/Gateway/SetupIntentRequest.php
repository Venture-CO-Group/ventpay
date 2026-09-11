<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/** Storing a payment method for later, on-session. */
final readonly class SetupIntentRequest
{
    public function __construct(
        public string $customerReference,
        /** Derived from the internal operation, never a random number (spec 12.4). */
        public string $idempotencyKey,
        public ?string $returnUrl = null,
    ) {}
}

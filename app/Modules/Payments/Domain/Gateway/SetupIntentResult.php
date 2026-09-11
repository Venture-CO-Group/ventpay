<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

final readonly class SetupIntentResult
{
    public function __construct(
        public string $reference,
        public PaymentIntentStatus $status,
        /** Handed to the hosted payment page; never stored, never logged. */
        public ?string $clientSecret = null,
    ) {}
}

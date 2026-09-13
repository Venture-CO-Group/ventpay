<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use Illuminate\Support\Carbon;

/**
 * The customer's consent to being charged while they are away.
 *
 * Carries the wording and its version as well as the moment: a dispute is
 * answered with what the customer actually agreed to, and "the current text"
 * six months later is not that.
 *
 * A country, never an address. Specifikáció 21.4 and the twelfth prohibition:
 * the question is where consent was given, and an IP answers a different,
 * larger one.
 */
final readonly class MandateRef
{
    public function __construct(
        public string $id,
        public string $paymentMethodId,
        public Carbon $acceptedAt,
        public string $textVersion,
        public ?string $acceptedCountry = null,
        public ?string $gatewayReference = null,
        public ?Carbon $revokedAt = null,
    ) {}

    public function isLive(): bool
    {
        return $this->revokedAt === null;
    }
}

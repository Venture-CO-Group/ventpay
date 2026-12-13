<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * A guest's PLATFORM-level saved card, to be cloned onto a merchant's own
 * provider account (Connect V6b, ADR 0012 14. (a), HUMAN-QUEUE #169 (b)).
 *
 * The platform's references go out as the provider's own; the guest's name,
 * e-mail and address do not exist in this request. `idempotencyKey` is
 * derived from the guest's acceptance on ventPay's page, never random: a
 * retry after a lost answer clones the SAME card.
 */
final readonly class ClonePaymentMethodRequest
{
    public function __construct(
        public string $accountReference,
        public string $platformCustomerReference,
        public string $platformPaymentMethodReference,
        public string $idempotencyKey,
    ) {}
}

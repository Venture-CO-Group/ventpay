<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * The provider-side customer a stored card and every charge on it hang from.
 *
 * Our customer id goes along as a label so the provider's dashboard can be
 * read back to us; the email only so the hosted page can greet the customer.
 * Nothing else: the provider needs no name or address to keep a card.
 */
final readonly class GatewayCustomerRequest
{
    public function __construct(
        public string $customerId,
        public ?string $email,
        /** Derived from the customer and the account mode, never random (spec 12.4). */
        public string $idempotencyKey,
    ) {}
}

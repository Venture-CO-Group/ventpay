<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

use Illuminate\Support\Carbon;

/**
 * Everything the admin profile shows about one customer.
 *
 * The billing profile's pieces are nullable one by one because they are
 * recorded one by one: a customer can exist for days before anybody enters
 * an address, and "no address yet" has to read differently from an empty one.
 */
final readonly class CustomerProfile
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $email,
        public ?string $externalRef,
        public Carbon $createdAt,
        public ?string $currency,
        public ?string $invoiceEmail,
        public ?BillingAddressRef $address,
        public ?TaxIdentityRef $taxIdentity,
    ) {}
}

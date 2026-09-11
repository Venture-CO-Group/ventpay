<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain\Contracts;

use App\Modules\Customers\Domain\CustomerRef;

/**
 * Who is being billed.
 *
 * ventPay stores the billing relationship, not the person's account: identity
 * belongs to ventSSO, and a customer here is the party an invoice is made out
 * to.
 */
interface Customers
{
    public function create(string $name, ?string $email = null, ?string $externalRef = null): CustomerRef;

    public function find(string $customerId): CustomerRef;

    /**
     * The billing country, which the tax decision needs (spec 11.1). Null when
     * no address has been recorded yet.
     */
    public function billingCountry(string $customerId): ?string;
}

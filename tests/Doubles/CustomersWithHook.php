<?php

declare(strict_types=1);

namespace Tests\Doubles;

use App\Modules\Customers\Domain\BillingAddressRef;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Domain\CustomerRef;
use App\Modules\Customers\Domain\TaxIdentityRef;
use Closure;

/**
 * The real Customers, with something happening in the middle of a read.
 *
 * The issuance builds its request between reading the document row and
 * claiming it, and that gap is where a concurrent caller lives. Hooking a
 * contract call inside the gap is how a single-threaded test reproduces an
 * interleaving that otherwise needs two connections — and the guards in
 * claim() exist exactly for that interleaving, so without this they can only
 * be reasoned about, never proved.
 */
final class CustomersWithHook implements Customers
{
    public function __construct(
        private readonly Customers $inner,
        private readonly Closure $onFind,
    ) {}

    public function find(string $customerId): CustomerRef
    {
        ($this->onFind)();

        return $this->inner->find($customerId);
    }

    public function create(string $name, ?string $email = null, ?string $externalRef = null): CustomerRef
    {
        return $this->inner->create($name, $email, $externalRef);
    }

    public function setBillingAddress(
        string $customerId,
        string $country,
        ?string $postalCode = null,
        ?string $city = null,
        ?string $line1 = null,
        ?string $line2 = null,
    ): string {
        return $this->inner->setBillingAddress($customerId, $country, $postalCode, $city, $line1, $line2);
    }

    public function setTaxIdentity(string $customerId, string $kind, string $value, string $country): string
    {
        return $this->inner->setTaxIdentity($customerId, $kind, $value, $country);
    }

    public function attachTaxIdentity(string $customerId, string $taxIdentityId): void
    {
        $this->inner->attachTaxIdentity($customerId, $taxIdentityId);
    }

    public function setBillingProfile(
        string $customerId,
        string $currency,
        ?string $billingAddressId = null,
        ?string $taxIdentityId = null,
        ?string $invoiceEmail = null,
    ): string {
        return $this->inner->setBillingProfile($customerId, $currency, $billingAddressId, $taxIdentityId, $invoiceEmail);
    }

    public function findByExternalRef(string $externalRef): ?CustomerRef
    {
        return $this->inner->findByExternalRef($externalRef);
    }

    public function qualifyExternalRef(string $reference): string
    {
        return $this->inner->qualifyExternalRef($reference);
    }

    public function assertExternalRefAllowed(string $externalRef): void
    {
        $this->inner->assertExternalRefAllowed($externalRef);
    }

    public function visibleToCaller(string $customerId): bool
    {
        return $this->inner->visibleToCaller($customerId);
    }

    public function externalRefOf(string $customerId): ?string
    {
        return $this->inner->externalRefOf($customerId);
    }

    public function billingCountry(string $customerId): ?string
    {
        return $this->inner->billingCountry($customerId);
    }

    public function billingAddress(string $customerId): ?BillingAddressRef
    {
        return $this->inner->billingAddress($customerId);
    }

    public function billingTaxIdentity(string $customerId): ?TaxIdentityRef
    {
        return $this->inner->billingTaxIdentity($customerId);
    }

    public function billingEmail(string $customerId): ?string
    {
        return $this->inner->billingEmail($customerId);
    }

    public function forget(string $customerId): void
    {
        $this->inner->forget($customerId);
    }

    public function isForgotten(string $customerId): bool
    {
        return $this->inner->isForgotten($customerId);
    }

    public function assertWritable(string $customerId): void
    {
        $this->inner->assertWritable($customerId);
    }

    public function lock(string $customerId): void
    {
        $this->inner->lock($customerId);
    }
}

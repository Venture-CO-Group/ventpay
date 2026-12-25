<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

use App\Modules\Tax\Domain\Contracts\CustomerEvidence;

/**
 * The Tax module's answer to "which country may a price be resolved for?"
 * (ADR 0008 5.) — a Query other modules may call.
 */
final readonly class ConfirmedCustomerCountry
{
    public function __construct(private CustomerEvidence $evidence) {}

    /**
     * The confirmed country, or null: no override then, the currency's price.
     */
    public function for(string $customerId): ?string
    {
        return ConfirmedCountry::of($this->evidence->gather($customerId));
    }
}

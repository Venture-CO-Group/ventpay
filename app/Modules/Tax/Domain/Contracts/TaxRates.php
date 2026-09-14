<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain\Contracts;

use App\Modules\Tax\Domain\StoredTaxRate;

interface TaxRates
{
    /**
     * The rate in force in a country on a day, or null.
     *
     * Null rather than a default: the caller has to decide what an absent rate
     * means, and for a document it means a refusal.
     */
    public function inForce(string $country, string $kind, string $onDate): ?StoredTaxRate;
}

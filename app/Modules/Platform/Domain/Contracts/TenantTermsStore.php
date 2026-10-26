<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Tenancy\TenantTerms;

/**
 * The bound tenant's own Terms of Service, if it has set them (D5). Every
 * method acts on the BOUND tenant only — row level security keeps another
 * tenant's row out of reach.
 */
interface TenantTermsStore
{
    public function current(): ?TenantTerms;

    public function set(TenantTerms $terms): void;

    public function clear(): void;
}

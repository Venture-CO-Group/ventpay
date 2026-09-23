<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

final readonly class CustomerPage
{
    /**
     * @param  list<CustomerSummary>  $customers
     * @param  string|null  $nextCursor  null when this is the last page
     */
    public function __construct(
        public array $customers,
        public ?string $nextCursor = null,
    ) {}
}

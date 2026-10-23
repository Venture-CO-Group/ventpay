<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

final readonly class CustomerInvoicePage
{
    /**
     * @param  list<CustomerInvoice>  $invoices
     */
    public function __construct(
        public array $invoices,
        public ?string $nextCursor,
        public int $limit,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain;

final readonly class InvoicerAccountView
{
    public function __construct(
        public string $id,
        public string $provider,
        public string $displayName,
        /** At most one per tenant — the `invoicer_accounts_one_active` index says so. */
        public bool $active,
    ) {}
}

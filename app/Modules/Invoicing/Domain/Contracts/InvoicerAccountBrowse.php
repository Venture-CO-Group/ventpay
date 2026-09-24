<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

use App\Modules\Invoicing\Domain\InvoicerAccountView;

/**
 * The bound tenant's invoicer accounts, the active one first. Read only:
 * switching the active invoicer switches the serial number range the fiscal
 * documents come from, and is not a screen's click.
 */
interface InvoicerAccountBrowse
{
    /**
     * @return list<InvoicerAccountView>
     */
    public function all(): array;

    /**
     * The configured invoicing driver, if it names an adapter that exists —
     * otherwise 'unknown', never the raw environment value.
     */
    public function configuredDriver(): string;
}

<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

use App\Modules\Platform\Domain\ConnectionOutcome;

/**
 * The "connection test" on one invoicer account (UI v2 U8): a harmless query
 * (a lookup of a document that does not exist), the outcome recorded with a
 * timestamp on the account, and audited. `finance` or higher.
 */
interface InvoicerConnectionTest
{
    /**
     * @throws \InvalidArgumentException when the account is not one of the bound world's
     */
    public function run(string $accountId): ConnectionOutcome;
}

<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

use App\Modules\Platform\Domain\ConnectionOutcome;
use SensitiveParameter;

/**
 * Whether an invoicer answers an authenticated query under one merchant's
 * key — and creates nothing. Never says more than the outcome.
 */
interface MerchantInvoicerProbe
{
    public function check(#[SensitiveParameter] string $agentKey): ConnectionOutcome;
}

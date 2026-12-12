<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicerProbe;
use App\Modules\Platform\Domain\ConnectionOutcome;
use SensitiveParameter;

/** Zero credentials, zero calls: every key is answered (the Null driver). */
final readonly class NullMerchantInvoicerProbe implements MerchantInvoicerProbe
{
    public function check(#[SensitiveParameter] string $agentKey): ConnectionOutcome
    {
        return ConnectionOutcome::Ok;
    }
}

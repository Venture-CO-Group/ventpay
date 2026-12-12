<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantInvoicer;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

final class InvoicingMerchantNotLive extends RuntimeException implements Conflict
{
    public static function make(): self
    {
        return new self('A merchant\'s invoicer in the live world needs INVOICING_MERCHANT_LIVE, which is off. Turning it on is a human decision (HUMAN-QUEUE #155 (b)).');
    }

    public function problemType(): string
    {
        return 'invoicing-merchant-not-live';
    }
}

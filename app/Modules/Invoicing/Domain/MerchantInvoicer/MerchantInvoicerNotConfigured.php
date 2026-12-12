<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantInvoicer;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

final class MerchantInvoicerNotConfigured extends RuntimeException implements Conflict
{
    public static function make(): self
    {
        return new self('The merchant has no invoicer configured.');
    }

    public function problemType(): string
    {
        return 'invoicer-not-configured';
    }
}

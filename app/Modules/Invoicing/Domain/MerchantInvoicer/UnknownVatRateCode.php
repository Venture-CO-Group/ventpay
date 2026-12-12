<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantInvoicer;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use RuntimeException;

final class UnknownVatRateCode extends RuntimeException implements Unprocessable
{
    public static function make(): self
    {
        return new self('No tax rate of that kind is in force in the merchant\'s country.');
    }

    public function problemType(): string
    {
        return 'unknown-vat-rate-code';
    }

    public function problemParameters(): array
    {
        return [];
    }
}

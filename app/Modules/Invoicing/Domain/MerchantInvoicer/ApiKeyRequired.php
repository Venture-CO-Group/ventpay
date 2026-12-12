<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantInvoicer;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use RuntimeException;

final class ApiKeyRequired extends RuntimeException implements Unprocessable
{
    public static function make(): self
    {
        return new self('The first configuration of a merchant\'s invoicer needs the API key.');
    }

    public function problemType(): string
    {
        return 'api-key-required';
    }

    public function problemParameters(): array
    {
        return [];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantInvoicer;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use RuntimeException;

final class AgentKeyRequired extends RuntimeException implements Unprocessable
{
    public static function make(): self
    {
        return new self('The first configuration of a merchant\'s invoicer needs the agent key.');
    }

    public function problemType(): string
    {
        return 'agent-key-required';
    }

    public function problemParameters(): array
    {
        return [];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use DomainException;

/**
 * The charge is outside what the guest agreed to: another purpose, more than
 * the ceiling, another currency, or more charges in a day than it allows
 * (ADR 0012 14. (a); HUMAN-QUEUE #161).
 */
final class MandateExceeded extends DomainException implements Unprocessable
{
    public static function make(): self
    {
        return new self('The charge is outside the guest\'s mandate.');
    }

    public function problemType(): string
    {
        return 'mandate-exceeded';
    }

    public function problemParameters(): array
    {
        return [];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use DomainException;

/**
 * No mandate in force for this card at this merchant (it was revoked): no
 * off-session charge (ADR 0012 14. (a)).
 */
final class MandateRequired extends DomainException implements Unprocessable
{
    public static function make(): self
    {
        return new self('The card has no mandate in force at this merchant.');
    }

    public function problemType(): string
    {
        return 'mandate-required';
    }

    public function problemParameters(): array
    {
        return [];
    }
}

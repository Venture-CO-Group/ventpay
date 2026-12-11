<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use DomainException;

/**
 * The tenant's fee setting would take the whole charge or more. The provider
 * wants the fee positive and less than the amount, and truncating it here
 * would charge a fee nobody configured.
 */
final class PlatformFeeExceedsCharge extends DomainException implements Unprocessable
{
    public static function forCharge(): self
    {
        return new self('The platform fee would not be less than the charge.');
    }

    public function problemType(): string
    {
        return 'platform-fee-exceeds-charge';
    }

    public function problemParameters(): array
    {
        return [];
    }
}

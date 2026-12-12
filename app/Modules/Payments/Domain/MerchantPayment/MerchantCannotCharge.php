<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * The merchant's provider account cannot take payments yet (onboarding not
 * finished, or the provider paused it): no checkout is opened.
 */
final class MerchantCannotCharge extends RuntimeException implements Conflict
{
    public static function make(): self
    {
        return new self('The merchant cannot take payments yet.');
    }

    public function problemType(): string
    {
        return 'merchant-cannot-charge';
    }
}

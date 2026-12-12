<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * The provider decided against the refund (the charge was already given back
 * on its dashboard, or cannot be refunded any more): nothing moved, and the
 * refund row is canceled.
 */
final class MerchantRefundRefused extends RuntimeException implements Conflict
{
    public static function make(): self
    {
        return new self('The provider refused the merchant refund.');
    }

    public function problemType(): string
    {
        return 'merchant-refund-refused';
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * Another attempt with this card at this merchant is still in flight (its
 * first charge has no outcome yet): a second one would race it for the same
 * clone. The guest waits for the first, or tries again after it ends.
 */
final class PlatformCardPending extends RuntimeException implements Conflict
{
    public static function make(): self
    {
        return new self('A payment with this card at this merchant is still in progress.');
    }

    public function problemType(): string
    {
        return 'platform-card-pending';
    }
}

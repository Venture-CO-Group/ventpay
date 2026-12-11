<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use RuntimeException;

/**
 * A provider reference already mirrored for ANOTHER payment, or with another
 * amount. One provider object is one mirror row; a reference that resolves to
 * two is a resolution bug or a forged event (ADR 0012 11.), never a merge.
 */
final class MerchantReferenceReused extends RuntimeException
{
    public static function for(string $subject): self
    {
        return new self("This provider {$subject} reference is already mirrored with different facts.");
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * A merchant payment, refund or dispute asked to move where its state
 * machine has no arrow. From read-back that is a provider surprise worth an
 * alert, not a write.
 */
final class ForbiddenMerchantTransition extends RuntimeException implements Conflict
{
    public static function between(string $subject, string $from, string $to): self
    {
        return new self("A merchant {$subject} cannot move from {$from} to {$to}.");
    }

    public function problemType(): string
    {
        return 'merchant-transition-forbidden';
    }
}

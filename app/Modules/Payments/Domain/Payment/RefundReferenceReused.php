<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * The same name given to two different refunds.
 *
 * The reference is what makes calling twice safe, and it only works while it
 * means one operation. Reused for a different amount it quietly returns the
 * earlier refund: the caller receives a `RefundRef` and believes twenty
 * thousand went back when a thousand did — no exception, no event, no money.
 */
final class RefundReferenceReused extends RuntimeException implements Conflict
{
    public function __construct(string $reference, Money $existing, Money $requested)
    {
        parent::__construct(sprintf(
            'Refund reference "%s" already names a refund of %d %s; it cannot also name one of %d %s. '
            .'Use a new reference for a new refund.',
            $reference,
            $existing->amountMinor,
            $existing->currency->code,
            $requested->amountMinor,
            $requested->currency->code,
        ));
    }

    public function problemType(): string
    {
        return 'refund-reference-reused';
    }
}

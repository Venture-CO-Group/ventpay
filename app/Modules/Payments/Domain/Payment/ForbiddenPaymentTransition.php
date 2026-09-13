<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * A payment cannot go there from here.
 *
 * Loud rather than ignored: the transitions that are refused are the ones
 * that would make money appear or disappear — a failed payment becoming
 * settled, a settled one becoming pending.
 */
final class ForbiddenPaymentTransition extends RuntimeException implements Conflict
{
    public static function between(PaymentState $from, PaymentState $to, string $reason): self
    {
        // The sentence has to be true of the transition it refuses. "Settled
        // money does not move" explains a refusal from `succeeded` and says
        // nothing about one from `requires_confirmation` — and a message that
        // explains the wrong thing sends the reader looking in the wrong
        // place, which is the whole cost of a bad error.
        $why = $from->isFinal()
            ? "{$from->value} is final: a payment that has settled, failed or been cancelled is "
                .'answered with a new payment or a refund, not with a state change.'
            : 'That is not a step the payment state machine has.';

        return new self("A payment cannot move from {$from->value} to {$to->value} ({$reason}). {$why}");
    }

    public function problemType(): string
    {
        return 'forbidden-payment-transition';
    }
}

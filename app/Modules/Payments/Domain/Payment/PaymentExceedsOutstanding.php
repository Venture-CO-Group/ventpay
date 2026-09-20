<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * A payment instruction is already at the provider for more than is now owed.
 *
 * A credit note landed while a payment was in flight. The amount cannot be
 * lowered from here — the instruction has left — and it must not be allowed
 * to settle unnoticed either, because the customer would pay the whole
 * invoice while holding a credit note for part of it.
 *
 * A TYPE OF ITS OWN, and that is the entire point of this class. The first
 * version raised a plain `InvalidArgumentException`, which the dunning
 * ladder's `catch (Throwable)` reads as "our own side broke": twelve
 * deferrals, twelve copies of the alarm, and then a process stopped with
 * `deferred_exhausted` and an operations log line telling somebody to go and
 * fix a deployment that is working perfectly. That is exactly the false alarm
 * whose removal was half of HUMAN-QUEUE #65's fix, arriving through another
 * door — the second reviewer reproduced the whole sequence.
 *
 * So the ladder can tell this apart: nothing is broken, and nobody's card was
 * asked. A person has to decide whether to cancel the payment and collect the
 * remainder, or let it settle and refund the difference.
 */
final class PaymentExceedsOutstanding extends RuntimeException implements Conflict
{
    /**
     * The marker, not a branch in the renderer.
     *
     * The first version taught `ProblemRenderer` this class by name, which
     * made the kernel import a module — exactly what `Conflict`'s own
     * doc-block says the marker exists to prevent: *modules know the kernel,
     * the kernel does not know the modules*. The answer is the same 409 with
     * the same slug, on a branch other modules already measure.
     */
    public function problemType(): string
    {
        return 'payment-exceeds-outstanding';
    }

    private function __construct(
        string $message,
        public readonly string $paymentId,
        public readonly string $billingDocumentId,
    ) {
        parent::__construct($message);
    }

    public static function of(
        string $paymentId,
        string $billingDocumentId,
        Money $amount,
        Money $outstanding,
    ): self {
        return new self(
            sprintf(
                'Payment %s is in flight for %s, but only %s is still owed on billing document %s '
                .'after a credit note. Cancel the payment before collecting again.',
                $paymentId,
                $amount->formatted(),
                $outstanding->formatted(),
                $billingDocumentId,
            ),
            $paymentId,
            $billingDocumentId,
        );
    }
}

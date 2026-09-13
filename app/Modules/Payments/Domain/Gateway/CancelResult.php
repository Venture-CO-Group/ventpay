<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * What the provider said when asked to cancel.
 *
 * Its own type rather than a `PaymentIntentResult`, because that carries an
 * amount and a cancellation has none. Filling it with a made-up figure to
 * satisfy the shape puts an invented number inside a money value object,
 * which is a loaded gun the next reader has no reason to distrust.
 *
 * The status matters and is not always `canceled`: a customer who finishes
 * the challenge in the same moment turns the refusal into news that the
 * payment settled, and that news must be kept rather than thrown away.
 */
final readonly class CancelResult
{
    public function __construct(
        public string $reference,
        public PaymentIntentStatus $status,
        public ?string $failureCode = null,
    ) {}
}

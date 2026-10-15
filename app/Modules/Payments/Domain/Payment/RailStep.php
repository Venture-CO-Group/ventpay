<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use Illuminate\Support\Carbon;

/**
 * One step of a payment's money rail: created, requires_action, succeeded /
 * failed / canceled, refunded, disputed — in that order.
 *
 * `at` is null when the moment is not known (an event pruned from the outbox
 * and no row of ours carrying it) — said as "unknown" on screen, never
 * replaced by a guess.
 */
final readonly class RailStep
{
    public const CREATED = 'created';

    public const REQUIRES_ACTION = 'requires_action';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const CANCELED = 'canceled';

    public const REFUNDED = 'refunded';

    public const DISPUTED = 'disputed';

    public function __construct(
        public string $key,
        public RailStepState $state,
        public ?Carbon $at,
    ) {}
}

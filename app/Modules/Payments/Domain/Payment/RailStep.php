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

    /**
     * Money leaving for the merchant's bank (M7.12). Only ever present with a
     * date the gateway's own schedule gave; never a stored fact — the payout
     * engine (v2) does not exist, so `at` stays null.
     */
    public const PAID_OUT = 'paid_out';

    public function __construct(
        public string $key,
        public RailStepState $state,
        public ?Carbon $at,
        /** The day the gateway expects this step, when `at` is not known yet. */
        public ?Carbon $expectedOn = null,
    ) {}
}

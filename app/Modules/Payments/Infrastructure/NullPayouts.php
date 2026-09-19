<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\Payouts;
use App\Modules\Payments\Domain\Payout\FacilitatorNotLive;
use App\Modules\Payments\Domain\Payout\ScheduledPayout;

/**
 * The v2 skeleton's Null driver — and it refuses, on purpose.
 *
 * Every other Null driver in this system answers: the null gateway settles, the
 * null invoicer issues a fake number, the null mailer logs. They can, because
 * the thing they stand for EXISTS and is merely switched off for this
 * deployment.
 *
 * This one stands for a capability that does not exist yet, and the honest
 * answer to "what do you owe me" from a system that holds no money is not zero.
 * Zero is what a working facilitator says on a quiet day, and the two must not
 * look alike — the M6.0 lesson one layer over: "I cannot tell you" and "nothing
 * happened" are different answers, and conflating them makes the quiet one lie.
 */
final class NullPayouts implements Payouts
{
    /**
     * @return list<ScheduledPayout>
     */
    public function due(): array
    {
        throw FacilitatorNotLive::of('say what it owes');
    }

    public function schedule(string $tenantId, string $currency): ScheduledPayout
    {
        throw FacilitatorNotLive::of('schedule a payout');
    }
}

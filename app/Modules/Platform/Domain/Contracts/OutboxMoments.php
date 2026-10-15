<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use Illuminate\Support\Carbon;

/**
 * When recorded events happened, found by a payload field (UI v2 U6).
 *
 * A read for screens that draw a timeline (the payment's money rail): the
 * earliest moment each named event was recorded for one object. Rows are
 * pruned after `ventpay.retention.outbox_days`, so an event may be absent for
 * an old object; the caller falls back to what its own rows say.
 */
interface OutboxMoments
{
    /**
     * @param  list<string>  $eventNames
     * @return array<string, Carbon> the first moment per event name; names never recorded are absent
     */
    public function firstOf(array $eventNames, string $payloadKey, string $value): array;
}

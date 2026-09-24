<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

/**
 * What one step of a dunning schedule IS, for a person reading it.
 *
 * The first version had only "done or not", and "not" read as "planned" in
 * every state — a process stopped for a stolen card showed three more
 * charges to come. These are the five things a step can actually be.
 */
enum ScheduleStepStatus: string
{
    /** The provider has answered this many times. */
    case Done = 'done';

    /** The next attempt of an open process, at its real `next_attempt_at`. */
    case Next = 'next';

    /** Further along an open, active schedule. */
    case Planned = 'planned';

    /** The process waits for the customer; nothing is scheduled. */
    case AwaitingCustomer = 'awaiting_customer';

    /** The process ended without recovering; this step will not happen. */
    case Cancelled = 'cancelled';

    /**
     * The process RECOVERED before this step — the customer paid. Not
     * "cancelled", which drawn struck through made a success look like a
     * failure.
     */
    case NotNeeded = 'not_needed';
}

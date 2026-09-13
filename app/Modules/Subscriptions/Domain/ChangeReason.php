<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain;

/**
 * Why a subscription changed (owner decision, 2026-09-13).
 *
 * A closed list, because the reason a plan changed goes into the audit log
 * and the subscription's own event history — both append-only, both kept for
 * years, neither with a deletion path. Free text there is an open channel for
 * personal data into a table nobody can edit: a support agent types "customer
 * Anna Kovács asked by phone" once, and it is there for eight years.
 *
 * The coded reason is what the audit trail actually needs — "what kind of
 * change was this" answers every question anybody asks of it later. Anything
 * a person wants to add in their own words goes in a separate note field with
 * its own retention rule, so the trail survives the note being deleted.
 */
enum ChangeReason: string
{
    /** Onto a larger plan. */
    case Upgrade = 'upgrade';

    /** Onto a smaller one. */
    case Downgrade = 'downgrade';

    /** Same plan, different number of seats. */
    case QuantityChange = 'quantity_change';

    /** The customer asked, and it is neither larger nor smaller. */
    case CustomerRequest = 'customer_request';

    /** Putting right something that was recorded wrongly. */
    case Correction = 'correction';

    /** Moving an arrangement that already existed somewhere else. */
    case Migration = 'migration';

    /** The system did it: a schedule falling due, a trial ending. */
    case System = 'system';
}

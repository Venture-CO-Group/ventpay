<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Reconciliation;

/**
 * The four ways two sets of books disagree (specifikáció 14.5).
 */
enum ReconciliationItemType: string
{
    /** The provider has it, we do not. Money moved and we did not notice. */
    case MissingEvent = 'missing_event';

    /** We have it, the provider does not. We recorded money that never moved. */
    case UnknownTransaction = 'unknown_transaction';

    /** Both have it, for different amounts. */
    case AmountMismatch = 'amount_mismatch';

    /**
     * Both have it, in different currencies — the customer was charged in one
     * and the provider settled in another. Kept apart from an amount mismatch
     * on purpose: the numbers are supposed to differ, and the question is
     * whether the difference is the rate or a mistake.
     */
    case FxDifference = 'fx_difference';
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

/**
 * A chargeback's life (specifikáció 12.6).
 *
 * warning_needs_response → needs_response → under_review → won | lost
 *
 * The warning stage exists because some card networks tell the merchant
 * before the dispute is formally opened. Treating it as a dispute is wrong —
 * no money has moved — and ignoring it wastes the only window in which a
 * refund can still avoid the fee.
 */
enum DisputeState: string
{
    case WarningNeedsResponse = 'warning_needs_response';
    case NeedsResponse = 'needs_response';
    case UnderReview = 'under_review';
    case Won = 'won';
    case Lost = 'lost';

    public function isResolved(): bool
    {
        return $this === self::Won || $this === self::Lost;
    }

    /**
     * Whether the money is currently out of our hands.
     *
     * From `needs_response` the acquirer has already taken it back pending the
     * outcome. A warning has not.
     */
    public function isWithheld(): bool
    {
        return match ($this) {
            self::NeedsResponse, self::UnderReview, self::Lost => true,
            self::WarningNeedsResponse, self::Won => false,
        };
    }

    /**
     * @return list<self>
     */
    public function next(): array
    {
        return match ($this) {
            self::WarningNeedsResponse => [self::NeedsResponse, self::Won, self::Lost],
            self::NeedsResponse => [self::UnderReview, self::Won, self::Lost],
            self::UnderReview => [self::Won, self::Lost],
            // Resolved is resolved. A dispute that reopens is a new dispute
            // with its own reference, and merging the two would lose which
            // evidence answered which.
            self::Won, self::Lost => [],
        };
    }
}

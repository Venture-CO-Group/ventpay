<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

/**
 * A dispute on a merchant payment, mirrored (ADR 0012 3.4 (c)): no ledger
 * entry and no entitlement decision follows from any of these.
 */
enum MerchantDisputeStatus: string
{
    case NeedsResponse = 'needs_response';
    case UnderReview = 'under_review';
    case Won = 'won';
    case Lost = 'lost';

    /**
     * @var array<string, list<string>>
     */
    private const ALLOWED = [
        'needs_response' => ['under_review', 'won', 'lost'],
        'under_review' => ['won', 'lost'],
        'won' => [],
        'lost' => [],
    ];

    public function canMoveTo(self $to): bool
    {
        return in_array($to->value, self::ALLOWED[$this->value], true);
    }

    public function isClosed(): bool
    {
        return $this === self::Won || $this === self::Lost;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Cancellation;

/**
 * How a cancellation request ended. `abandoned` is a hosted session that
 * expired unanswered — read so, never written.
 */
enum CancellationOutcome: string
{
    case Cancelled = 'cancelled';
    case OfferAccepted = 'offer_accepted';
    case Abandoned = 'abandoned';
}

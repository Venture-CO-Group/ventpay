<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Cancellation;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * The offer cannot be taken: there is none for this subscription now, it is
 * not the one named, its coupon cannot be redeemed, or this subscription has
 * already accepted one (ADR 0009: at most once). Nothing was granted.
 */
final class SaveOfferUnavailable extends RuntimeException implements Conflict
{
    public static function make(): self
    {
        return new self('No save offer can be accepted for this subscription.');
    }

    public function problemType(): string
    {
        return 'save-offer-unavailable';
    }
}

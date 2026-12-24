<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Cancellation;

use App\Modules\Catalog\Domain\Coupons\CouponDuration;
use App\Modules\Platform\Domain\Money\MoneyDisplay;

/**
 * The offer in words — "20% kedvezmény a következő 3 számlázási időszakban" —
 * one sentence for the hosted page and for /v1, formatted on the server: no
 * client computes or formats the discount (CLAUDE.md 11.).
 */
final class SaveOfferDescription
{
    public static function of(SaveOfferTerms $offer, string $locale): string
    {
        $benefit = $offer->percentage !== null
            ? __('cancel.offer.percent', ['percent' => $offer->percentage->formatted()], $locale)
            : __('cancel.offer.amount', ['amount' => $offer->amount === null ? '' : MoneyDisplay::format($offer->amount, $locale)], $locale);

        $duration = $offer->duration === CouponDuration::Repeating
            ? trans_choice('cancel.offer.duration.repeating', (int) $offer->durationInPeriods, ['count' => (int) $offer->durationInPeriods], $locale)
            : __('cancel.offer.duration.'.$offer->duration->value, [], $locale);

        return __('cancel.offer.discount', ['benefit' => $benefit, 'duration' => $duration], $locale);
    }
}

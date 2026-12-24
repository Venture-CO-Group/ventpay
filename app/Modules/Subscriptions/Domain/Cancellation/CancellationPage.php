<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Cancellation;

use App\Modules\Subscriptions\Domain\SubscriptionState;
use DateTimeImmutable;

/**
 * What the hosted page (`/p/cancel/{token}`) shows. `state`:
 *  - `open`: the one screen — optional reason, at most one offer, the button;
 *  - `done`: the customer's submit went through (`outcome` says which);
 *  - `used`: the link was answered before (410);
 *  - `expired`: its time ran out unanswered (410).
 */
final readonly class CancellationPage
{
    public function __construct(
        public string $state,
        public string $serviceName,
        public string $planName,
        public SubscriptionState $subscriptionState,
        public DateTimeImmutable $accessUntil,
        public ClosingCharge $closingCharge,
        public string $timezone,
        public ?SaveOfferTerms $offer,
        public ?CancellationOutcome $outcome,
        public ?string $returnUrl,
        public ?string $locale,
        public bool $livemode,
    ) {}
}

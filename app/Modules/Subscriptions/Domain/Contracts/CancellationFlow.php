<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Contracts;

use App\Modules\Subscriptions\Domain\Cancellation\CancellationDraft;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationPage;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationRequestView;
use App\Modules\Subscriptions\Domain\Cancellation\IssuedCancellationSession;
use App\Modules\Subscriptions\Domain\Cancellation\SaveOfferTerms;
use App\Modules\Subscriptions\Domain\SubscriptionRef;

/**
 * The cancellation flow with a save offer (ADR 0009, spec 9.4, 20.13).
 *
 * The rules are the ADR's and not negotiable: cancelling is never more steps
 * than subscribing (one call through /v1; one screen and one submit on the
 * hosted page), the offer is skipped by the same one submit, the reason is
 * optional, at most one offer per flow, accepted at most once per
 * subscription. No new state: a cancellation is the lifecycle's own
 * `cancel()` (spec 9.4) and an accepted offer is the coupon engine's own
 * `redeem()`.
 *
 * Every write is audited — codes, ids and times; the customer's own words go
 * to `reasons` (730 days) and to nothing else: not the audit trail, not a
 * webhook, not the statistics.
 */
interface CancellationFlow
{
    /** The `public_link_routes` kind of the hosted page's token. */
    public const KIND = 'cancellation';

    /**
     * /v1's cancel, with what the customer said. Records a request only when
     * something changed: a second cancel of a subscription already ending at
     * its boundary writes nothing, as the lifecycle's own cancel does not.
     */
    public function cancel(string $subscriptionId, bool $immediately, CancellationDraft $draft): SubscriptionRef;

    /** The offer this subscription may be shown now, or null. */
    public function offerFor(string $subscriptionId): ?SaveOfferTerms;

    /**
     * Takes the offer: the coupon is redeemed for the subscription, which
     * goes on unchanged. `SaveOfferUnavailable` when it cannot be.
     */
    public function acceptOffer(string $subscriptionId, string $saveOfferId, CancellationDraft $draft): CancellationRequestView;

    /**
     * Issues the hosted page's address (ADR 0007): a fresh token, kept only as
     * its hash; any earlier open session of the subscription is revoked.
     * `SubscriptionNotCancellable` for one that has ended or is already ending.
     */
    public function openSession(
        string $subscriptionId,
        ?string $returnUrl,
        ?string $locale,
        ?string $requestKey,
        ?string $requestHash,
    ): IssuedCancellationSession;

    /** Null: no such token (or a revoked one — the two look alike). */
    public function page(string $token): ?CancellationPage;

    /**
     * The page's one submit: `cancel` or `accept_offer`. Null as `page()`.
     * A link already answered or expired returns its page unchanged
     * (`used` / `expired`) and writes nothing.
     */
    public function submit(string $token, string $action, CancellationDraft $draft): ?CancellationPage;
}

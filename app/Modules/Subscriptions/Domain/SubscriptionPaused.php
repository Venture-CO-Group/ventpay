<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * The subscription is paused, so its clock — and its plan — stand still.
 *
 * Pausing stops the period's clock (owner decision, 2026-09-13): the period
 * extends by the time away and is then invoiced in full. Recording a plan
 * change inside that window does not fit either half of that. Priced, it would
 * charge for days the customer was not served; unpriced — which is what
 * happened, because a paused phase does not prorate — the difference was never
 * charged at all: 22 000 HUF of an upgrade lost to the tenant, or 15 613 HUF
 * of a downgrade taken from the customer on a document already finalised.
 *
 * A pause shorter than a day moves no boundary, so wrapping a change in one
 * cost the customer nothing and could be repeated every period.
 *
 * Whether a customer may change plan while paused, and how it would be priced,
 * is a product decision — HUMAN-QUEUE #19. Until it is made the answer is no,
 * because refusing can be taken back and a wrong invoice cannot.
 */
final class SubscriptionPaused extends RuntimeException implements Conflict
{
    public static function cannotChangePlan(string $subscriptionId): self
    {
        return new self(
            "Subscription {$subscriptionId} is paused: its clock is stopped, so a plan change has no "
            .'period to belong to. Resume it first.'
        );
    }

    public function problemType(): string
    {
        return 'subscription-paused';
    }
}

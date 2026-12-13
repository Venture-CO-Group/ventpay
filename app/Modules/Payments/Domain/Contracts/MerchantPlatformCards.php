<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\MerchantPayment\MandateOffer;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardChoice;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardClone;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardNotOffered;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardPending;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardRequest;
use DateTimeImmutable;

/**
 * A guest's platform-level saved card at a merchant (Connect V6b, ADR 0012 14.
 * (a), HUMAN-QUEUE #169 — owner decision (b)): cloned onto the merchant's
 * provider account and ATTACHED to the guest's customer there, only after the
 * guest accepted the merchant-addressed mandate on ventPay's own page.
 *
 * Three steps, so that nothing is half-done: `clone()` touches only the
 * provider (a refused or unanswered clone leaves no row of ours — no mandate,
 * no card); `keep()` writes the mandate (PENDING) and the card, inside the
 * caller's transaction; `activate()` — after the first guest-present charge
 * succeeded, which is also what attaches the card at the provider — puts the
 * mandate in force. A card whose first charge fails, is canceled or is
 * abandoned is detached and its mandate revoked (`MerchantPaymentMethods`).
 * ventPay never attaches a card on its own: consent is not worth a card that
 * may be attached with no payment behind it (V6b review, BLOCKING).
 */
interface MerchantPlatformCards
{
    /**
     * The guest's OWN platform cards that may be offered at this merchant:
     * attached to them, saved with a platform mandate in force, not detached,
     * at the merchant's provider. Brand, last four and expiry only.
     *
     * @return list<PlatformCardChoice>
     */
    public function choicesFor(string $merchantId, string $customerId): array;

    /**
     * Makes the card exist on the merchant's account: the guest's customer
     * there, and the clone — or, when a clone of this card is already attached
     * at this merchant, nothing at all (`existingMethodId`).
     *
     * @throws PlatformCardNotOffered the card is not the guest's to use here
     * @throws PlatformCardPending another attempt with the card is in flight
     * @throws GatewayCallFailed refused, or no answer
     */
    public function clone(PlatformCardRequest $request): PlatformCardClone;

    /**
     * Records the mandate the guest accepted and the clone, `platform` scope,
     * not yet attached; returns the card's id. Joins the caller's transaction.
     * With `existingMethodId` the newer consent replaces the older on the same
     * card.
     */
    public function keep(PlatformCardClone $clone, MandateOffer $offer, DateTimeImmutable $acceptedAt): string;

    /**
     * The first guest-present charge on the card SUCCEEDED: the mandate is in
     * force (`pending_since` cleared) and the provider's `setup_future_usage`
     * has attached the card — recorded now, never before. Nothing before this
     * moment may charge the card off-session or list it. Idempotent.
     */
    public function activate(string $methodId): void;
}

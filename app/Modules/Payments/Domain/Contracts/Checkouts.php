<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Checkout\CheckoutRef;
use App\Modules\Payments\Domain\Checkout\PortalSession;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;

/**
 * Card collection on the provider's hosted page (HUMAN-QUEUE #119).
 *
 * A checkout saves a card and the customer's consent to future charges; it
 * charges nothing. When the provider confirms it — asked, not told — the card
 * and its mandate are stored, and `checkout.completed` goes to the outbox with
 * the caller's own `client_reference`, so whoever started it can act on it
 * without this module knowing what it was for.
 */
interface Checkouts
{
    /**
     * Called twice with the same key, it answers with the first checkout —
     * and if that one never reached the provider (a timeout, a crash), it
     * asks the provider again under the same provider-side key, so a retry
     * finishes the first page instead of leaving it behind unclaimed.
     */
    public function start(
        string $customerId,
        string $successUrl,
        string $cancelUrl,
        string $clientReference,
        string $idempotencyKey,
    ): CheckoutRef;

    public function find(string $checkoutId): ?CheckoutRef;

    /** The checkout a caller's idempotency key started, if any. */
    public function findByIdempotencyKey(string $idempotencyKey): ?CheckoutRef;

    /**
     * Where the customer replaces their card. A new card saved there arrives
     * like any other: as a notification we answer by asking the provider.
     */
    public function portal(string $customerId, string $returnUrl, string $idempotencyKey): PortalSession;

    /**
     * The webhook's query-back for the checkout's own objects.
     */
    /**
     * `$provider`: the gateway whose event asked (owner decision, 2026-11-01)
     * — it answers for its own objects. Omitted, the owner register decides.
     */
    public function syncFromProvider(string $gatewayReference, GatewayObjectKind $kind, ?string $provider = null): void;
}

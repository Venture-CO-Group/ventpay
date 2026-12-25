<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\CardUpdate\CardUpdateLinkExhausted;
use App\Modules\Payments\Domain\CardUpdate\CardUpdateLinkKeyReused;
use App\Modules\Payments\Domain\CardUpdate\CardUpdateOpening;
use App\Modules\Payments\Domain\CardUpdate\CardUpdateOrigin;
use App\Modules\Payments\Domain\CardUpdate\CardUpdatePage;
use App\Modules\Payments\Domain\CardUpdate\CardUpdateUnavailable;
use App\Modules\Payments\Domain\CardUpdate\IssuedCardUpdateLink;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\GatewayTakesNoNewCharges;
use App\Modules\Payments\Domain\UnsupportedCapability;

/**
 * The hosted card update link (M7.6, ADR 0007): `/p/card/{token}`.
 *
 * A link is bound to a customer and a subscription, lives 72 hours, and is
 * used once — by the first card the provider confirms on the checkout THIS
 * link opened. One live link per subscription: a new one revokes the old.
 * The token is 256 random bits, only its hash is kept, and it is handed out
 * once.
 *
 * The card never reaches ventPay (SAQ-A): the page's button opens the
 * provider's own setup-mode checkout through the existing hosted-checkout
 * capability ({@see Checkouts}), and ventPay's page carries no provider
 * script. Unknown and revoked links answer the same (null).
 *
 * When a link is used, the internal outbox event `card_update_link.used`
 * says so — whoever chases the subscription's debt (Dunning) asks again.
 */
interface CardUpdateLinks
{
    public const KIND = 'card_update';

    /** The client reference a link's checkout carries, followed by the link id. */
    public const CLIENT_REFERENCE_PREFIX = 'card_update_link:';

    /**
     * Inside the bound tenant and world. `$requestKey`: the caller's key,
     * bound to the caller — a repeat finds the same link (`url` null).
     *
     * @throws CardUpdateUnavailable
     * @throws CardUpdateLinkKeyReused
     */
    public function issue(
        string $subscriptionId,
        CardUpdateOrigin $origin,
        ?string $billingDocumentId = null,
        ?string $locale = null,
        ?string $requestKey = null,
        ?string $requestHash = null,
    ): IssuedCardUpdateLink;

    /** The page for a token; null for one that names nothing (or nothing any more). */
    public function page(string $token): ?CardUpdatePage;

    /**
     * The page's button: opens the provider's hosted card page for the link's
     * customer, bound to this link. Null for an unknown or revoked token.
     *
     * @throws CardUpdateLinkExhausted
     * @throws GatewayCallFailed the provider did not answer; nothing opened
     * @throws GatewayTakesNoNewCharges the tenant's gateway account takes no new cards
     * @throws UnsupportedCapability the gateway has no hosted card page
     */
    public function open(string $token): ?CardUpdateOpening;

    /**
     * A checkout completed (`checkout.completed`, the read-back already
     * done). Uses the link if — and only if — the checkout is the one this
     * link opened, in this world, for the link's customer, and the provider
     * customer the read-back named is the link's. Atomic: of two concurrent
     * calls, one wins. Inside the bound tenant and world.
     *
     * @return bool whether THIS call used the link
     */
    public function complete(string $checkoutId, string $clientReference): bool;

    /**
     * Withdraws every live link of the customer (forget-customer, offboarding).
     * Inside the bound tenant and world.
     *
     * @return int how many were withdrawn
     */
    public function revokeForCustomer(string $customerId, string $reason): int;
}

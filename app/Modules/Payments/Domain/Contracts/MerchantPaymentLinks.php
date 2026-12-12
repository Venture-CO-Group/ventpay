<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\PaymentLink\IssuedMerchantPaymentLink;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkDraft;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkNotFound;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkNotOpen;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkOpening;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkPage;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkView;

/**
 * Payment links (Connect V4c, ADR 0012 7., 14. (d)(e)): ventPay's own page,
 * `/m/pay/{token}`, that may be opened again and again until its first
 * successful payment, at most 14 days. Each opening is a merchant payment
 * of its own, on the provider's hosted page; there is ONE live hosted page
 * per link — an opening expires the previous one, under the link's row lock,
 * before it opens the next.
 */
interface MerchantPaymentLinks
{
    /**
     * The link and, this once, its address. A repeat of the caller's key
     * answers the same link without the address (only its hash is kept).
     */
    public function create(MerchantPaymentLinkDraft $draft): IssuedMerchantPaymentLink;

    /**
     * Revokes an open link, and expires its live hosted page first.
     *
     * @throws MerchantPaymentLinkNotFound
     * @throws MerchantPaymentLinkNotOpen
     */
    public function revoke(string $linkId): MerchantPaymentLinkView;

    /** What `/m/pay/{token}` shows; `null` for a token that names nothing. */
    public function page(string $token): ?MerchantPaymentLinkPage;

    /**
     * The guest opens the link: `null` for a token that names nothing. With
     * `acceptMandate`, the guest accepted the link's mandate text on the page;
     * `locale` is the page's language, for what the hosted page says of it.
     */
    public function open(string $token, bool $acceptMandate, string $locale = 'en'): ?MerchantPaymentLinkOpening;

    /**
     * GDPR (V4c review SHOULD 11): the free text of this customer's links
     * (`description`, `external_ref`) is erased; amounts and states stay.
     */
    public function forgetCustomer(string $customerId): void;
}

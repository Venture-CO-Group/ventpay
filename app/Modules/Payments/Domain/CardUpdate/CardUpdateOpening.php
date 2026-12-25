<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\CardUpdate;

/**
 * The page's button pressed: where the customer goes next — ventPay's own
 * `/r/{token}` address of the provider's hosted page — or, when the link can
 * no longer open one (used, expired), the page to show instead.
 */
final readonly class CardUpdateOpening
{
    public function __construct(
        public CardUpdatePage $page,
        public ?string $redirectUrl,
    ) {}
}

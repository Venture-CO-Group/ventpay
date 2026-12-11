<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

/**
 * PATCH /v1/merchants/{id}: the fields the platform may still change. Legal
 * data is the merchant's to change on the provider's own surface — with the
 * provider collecting requirements, the platform may not write it.
 */
final readonly class MerchantContactChange
{
    public function __construct(
        public ?string $displayName = null,
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $url = null,
        public bool $clearUrl = false,
    ) {}

    public function isEmpty(): bool
    {
        return $this->displayName === null && $this->email === null && $this->phone === null
            && $this->url === null && ! $this->clearUrl;
    }
}

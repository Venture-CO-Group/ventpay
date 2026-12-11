<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

final readonly class MerchantPage
{
    /**
     * @param  list<Merchant>  $merchants
     */
    public function __construct(
        public array $merchants,
        public ?string $nextCursor,
    ) {}
}

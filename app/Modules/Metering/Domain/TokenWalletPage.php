<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain;

final readonly class TokenWalletPage
{
    /**
     * @param  list<TokenWallet>  $wallets
     */
    public function __construct(
        public array $wallets,
        public ?string $nextCursor = null,
    ) {}
}

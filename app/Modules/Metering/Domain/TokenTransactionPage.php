<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain;

final readonly class TokenTransactionPage
{
    /**
     * @param  list<TokenTransaction>  $transactions  newest first
     */
    public function __construct(
        public array $transactions,
        public ?string $nextCursor = null,
    ) {}
}

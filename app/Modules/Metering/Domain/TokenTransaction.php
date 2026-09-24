<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain;

use Illuminate\Support\Carbon;

/**
 * One movement of a wallet, as the admin screen shows it: kind, signed amount
 * and moments. NOT the caller's reference or consumption key — a third
 * party's string, which reporters fill with usernames and addresses.
 */
final readonly class TokenTransaction
{
    public function __construct(
        public TokenTransactionKind $kind,
        public int $amount,
        public ?Carbon $expiresAt,
        public Carbon $createdAt,
    ) {}
}

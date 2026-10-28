<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * A wallet that holds a PAID lot takes no overdraft (HUMAN-QUEUE #82 a,
 * `docs/m6-4b-token-afa-terv.md` 5.3; owner decision D8, 2026-10-28).
 *
 * Tokens spent on overdraft are a service supplied with no revenue and no VAT
 * behind them until a later purchase covers them — and if none ever comes,
 * never. On a wallet that is sold to, that is a gap in the books, not a
 * courtesy; so it is not on offer there at all.
 */
final class PaidWalletOverdraftRefused extends RuntimeException implements Conflict
{
    public function __construct(string $walletId)
    {
        parent::__construct("Wallet {$walletId} holds a paid lot; it takes no overdraft.");
    }

    public function problemType(): string
    {
        return 'paid-wallet-overdraft-refused';
    }
}

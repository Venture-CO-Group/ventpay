<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain;

use App\Modules\Platform\Domain\Money\Money;
use RuntimeException;

/**
 * The debits and the credits did not meet.
 *
 * The message carries both totals, because "unbalanced" alone sends whoever
 * reads it back to the query log.
 */
final class UnbalancedEntry extends RuntimeException
{
    public static function between(Money $debits, Money $credits): self
    {
        return new self(
            'A journal entry must balance: debits '.$debits->formatted()
            .', credits '.$credits->formatted().'.'
        );
    }
}

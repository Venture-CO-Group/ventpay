<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Statement;

use App\Modules\Platform\Domain\Money\Money;
use InvalidArgumentException;

/**
 * One account's line of a per-currency statement: the balance carried in, the
 * period's debits and credits, and — derived, never stored — the balance
 * carried out. Debit minus credit, in the statement's own currency; a credit
 * balance is negative.
 */
final readonly class StatementLine
{
    public function __construct(
        public string $account,
        public string $name,
        public string $type,
        public Money $opening,
        public Money $debits,
        public Money $credits,
    ) {
        if (! $opening->currency->is($debits->currency) || ! $opening->currency->is($credits->currency)) {
            throw new InvalidArgumentException('A statement line holds one currency.');
        }
    }

    /**
     * Opening + movements, by exact integer arithmetic: the only place a
     * closing balance is made, so there is nothing to round and nothing to
     * drift — an overflow throws.
     */
    public function closing(): Money
    {
        return $this->opening->plus($this->debits)->minus($this->credits);
    }
}

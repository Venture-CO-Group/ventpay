<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Statement;

use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use InvalidArgumentException;

/**
 * A bank-statement-like page for ONE currency and ONE period (M7.11): per
 * account the opening balance, the debits and credits, and the closing
 * balance, all in that currency's own minor units — never the forint
 * equivalent, which is a different column with its own rounding already done.
 */
final readonly class CurrencyStatement
{
    /**
     * @param  list<StatementLine>  $lines  by account code
     */
    public function __construct(
        public Currency $currency,
        public array $lines,
    ) {
        foreach ($lines as $line) {
            if (! $line->opening->currency->is($currency)) {
                throw new InvalidArgumentException("A {$currency->code} statement cannot hold a {$line->opening->currency->code} line.");
            }
        }
    }

    public function opening(): Money
    {
        return $this->total(fn (StatementLine $l): Money => $l->opening);
    }

    public function debits(): Money
    {
        return $this->total(fn (StatementLine $l): Money => $l->debits);
    }

    public function credits(): Money
    {
        return $this->total(fn (StatementLine $l): Money => $l->credits);
    }

    public function closing(): Money
    {
        return $this->total(fn (StatementLine $l): Money => $l->closing());
    }

    /**
     * Every journal entry balances in its own currency, so a currency's
     * opening and closing both sum to zero and its debits equal its credits.
     * False means an entry that does not exist in a sound ledger: reported,
     * never thrown, never smoothed.
     */
    public function balances(): bool
    {
        return $this->opening()->isZero() && $this->closing()->isZero() && $this->debits()->equals($this->credits());
    }

    /** @param callable(StatementLine): Money $pick */
    private function total(callable $pick): Money
    {
        $sum = Money::zero($this->currency);

        foreach ($this->lines as $line) {
            $sum = $sum->plus($pick($line));
        }

        return $sum;
    }
}

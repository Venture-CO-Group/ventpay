<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain;

use App\Modules\Platform\Domain\Money\Money;
use InvalidArgumentException;

/**
 * One side of one line, before it is written.
 *
 * A line is a debit or a credit, never both and never a negative amount: the
 * direction is which named constructor made it. A signed amount would let two
 * lines cancel out on paper while the entry says nothing about what happened.
 */
final readonly class JournalLineDraft
{
    private function __construct(
        public string $accountCode,
        public Money $amount,
        public Money $hufAmount,
        public bool $isDebit,
    ) {
        if (! $amount->isPositive()) {
            throw new InvalidArgumentException('A journal line amount must be positive; direction is the side.');
        }

        if ($hufAmount->currency->code !== 'HUF') {
            throw new InvalidArgumentException('The forint equivalent must be in HUF.');
        }

        if (preg_match('/^[1-9][0-9]{3}$/', $accountCode) !== 1) {
            throw new InvalidArgumentException("'{$accountCode}' is not an account code.");
        }
    }

    public static function debit(string $accountCode, Money $amount, Money $hufAmount): self
    {
        return new self($accountCode, $amount, $hufAmount, true);
    }

    public static function credit(string $accountCode, Money $amount, Money $hufAmount): self
    {
        return new self($accountCode, $amount, $hufAmount, false);
    }

    /**
     * The mirror of this line, for a reversing entry: the same amount on the
     * other side, never a negative number.
     */
    public function mirrored(): self
    {
        return new self($this->accountCode, $this->amount, $this->hufAmount, ! $this->isDebit);
    }

    public function debitMinor(): int
    {
        return $this->isDebit ? $this->amount->amountMinor : 0;
    }

    public function creditMinor(): int
    {
        return $this->isDebit ? 0 : $this->amount->amountMinor;
    }
}

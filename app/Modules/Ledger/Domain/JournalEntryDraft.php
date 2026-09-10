<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain;

use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * An entry as the caller means it, before the ledger writes it.
 *
 * The draft refuses what the database would refuse anyway, because the caller
 * gets a better answer here: "debits 12 700, credits 10 000" instead of a
 * constraint violation at commit.
 */
final readonly class JournalEntryDraft
{
    /**
     * @param  list<JournalLineDraft>  $lines
     */
    public function __construct(
        public string $description,
        public Currency $currency,
        public array $lines,
        public ?DateTimeImmutable $occurredAt = null,
    ) {
        if (count($lines) < 2) {
            throw new InvalidArgumentException('A journal entry needs at least two lines.');
        }

        foreach ($lines as $line) {
            if (! $line->amount->currency->is($currency)) {
                throw new InvalidArgumentException(
                    "A journal line in {$line->amount->currency->code} cannot belong to a {$currency->code} entry."
                );
            }
        }
    }

    public function debitTotal(): Money
    {
        return $this->total(true);
    }

    public function creditTotal(): Money
    {
        return $this->total(false);
    }

    public function isBalanced(): bool
    {
        return $this->debitTotal()->equals($this->creditTotal());
    }

    private function total(bool $debit): Money
    {
        $total = Money::zero($this->currency);

        foreach ($this->lines as $line) {
            if ($line->isDebit === $debit) {
                $total = $total->plus($line->amount);
            }
        }

        return $total;
    }
}

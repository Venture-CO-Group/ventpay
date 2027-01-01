<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain;

use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Platform\Domain\Money\Allocator;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * The forint column of a foreign-currency entry (specifikáció 14.2).
 *
 * One conversion per entry, not one per line, and that is the whole point of
 * this class. Converting each line separately rounds each one, and three
 * credit lines rounded up against one debit line rounded down leave the forint
 * side out by a forint or two while the original currency balances exactly.
 * The result is a ledger that is balanced in EUR and unbalanced in HUF —
 * which the trigger does not catch, because the trigger checks the currency
 * the entry was written in.
 *
 * So the entry's total is converted once and shared out with the largest
 * remainder method, over each side separately. Both sides start from the same
 * total, because a balanced entry has equal debits and credits — so the forint
 * sides are equal by construction rather than by luck, and the parts sum to
 * exactly the converted whole.
 *
 * "Egy összeg életében egy kerekítés van": this is that one.
 */
final class HufNormalisation
{
    public static function apply(JournalEntryDraft $draft, Fx $fx, string $onDate): NormalisedEntry
    {
        $huf = self::bookCurrency();

        if ($draft->currency->code === 'HUF') {
            // Nothing to convert, and nothing to cite. The forint column is
            // the amount itself.
            return new NormalisedEntry(
                new JournalEntryDraft(
                    $draft->description,
                    $draft->currency,
                    array_map(
                        fn (JournalLineDraft $line): JournalLineDraft => self::withHuf($line, $line->amount),
                        $draft->lines
                    ),
                    $draft->occurredAt,
                ),
            );
        }

        $conversion = $fx->convert($draft->debitTotal(), $huf, $onDate);

        return new NormalisedEntry(
            self::shared($draft, $conversion->amount),
            $conversion->rateIds(),
            $conversion->quoteDate(),
        );
    }

    /**
     * The entry at forints that are already known — what a position carries —
     * rather than converted: the same sharing, no second rounding of the whole.
     */
    public static function shared(JournalEntryDraft $draft, Money $forints): JournalEntryDraft
    {
        $huf = self::bookCurrency();
        $total = $forints->amountMinor;
        $lines = [];

        foreach ([true, false] as $isDebit) {
            $side = array_values(array_filter(
                $draft->lines,
                fn (JournalLineDraft $line): bool => $line->isDebit === $isDebit
            ));

            $shares = Allocator::largestRemainder(
                $total,
                array_map(fn (JournalLineDraft $line): int => $line->amount->amountMinor, $side)
            );

            foreach ($side as $index => $line) {
                $lines[] = self::withHuf($line, Money::of($shares[$index], $huf));
            }
        }

        return new JournalEntryDraft($draft->description, $draft->currency, $lines, $draft->occurredAt);
    }

    /**
     * The book currency, from configuration rather than from this file.
     *
     * Two sources of truth for the same fact is how they drift. The refusal is
     * loud on purpose: the journal's forint column and the line draft both
     * require HUF, so a configuration that says otherwise is a half-finished
     * change, and a silent fallback would leave every foreign entry converted
     * into a currency the schema does not believe in.
     */
    private static function bookCurrency(): Currency
    {
        $code = (string) Config::get('ventpay.money.ledger_currency', 'HUF');

        if ($code !== 'HUF') {
            throw new RuntimeException(
                "The ledger is configured in {$code}, and the journal's forint column is not ready for it. "
                .'HUMAN-QUEUE #41 is where that change belongs.'
            );
        }

        return new Currency($code, 0);
    }

    private static function withHuf(JournalLineDraft $line, Money $hufAmount): JournalLineDraft
    {
        return $line->isDebit
            ? JournalLineDraft::debit($line->accountCode, $line->amount, $hufAmount)
            : JournalLineDraft::credit($line->accountCode, $line->amount, $hufAmount);
    }
}

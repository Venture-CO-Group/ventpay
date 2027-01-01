<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Infrastructure;

use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Allocator;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Ramsey\Uuid\Uuid;

/**
 * Period-end revaluation of the open foreign-currency positions (ADR 0011,
 * owner decision 2026-10-15: "kell átértékelés").
 *
 * Each open position — a document's receivable (1200) or refund liability
 * (2400) lots in one currency — is valued at the period-end quotation; the
 * difference to the forints it carries is booked in forints against 4800/5400,
 * and the lots take the new value (largest remainder by amount), so a later
 * settlement realises only what moved after the revaluation. The provider
 * balance (1100) in each foreign currency is revalued the same way, by its
 * account balance. Idempotent per day, position and currency.
 */
final readonly class LedgerRevaluation
{
    private const NAMESPACE = 'a3e7c1d9-5b2f-4e80-9c6a-1f4d8b7e2a63';

    public function __construct(
        private DatabaseManager $database,
        private LedgerPoster $poster,
        private Fx $fx,
        private Currencies $currencies,
    ) {}

    /** @return int the adjustments booked */
    public function revalue(string $onDate, DateTimeImmutable $at): int
    {
        $huf = new Currency((string) Config::get('ventpay.money.ledger_currency'), 0);
        $booked = 0;

        $positions = $this->database->connection()->table('fx_lots')
            ->where('amount_remaining_minor', '>', 0)
            // Not the token liability (2300): a service already paid for, not
            // money owed — it keeps the forints it was sold at (M6.14).
            ->whereIn('account_code', ['1200', '2400'])
            // As of the balance-sheet moment: a lot opened after it is next
            // year's (A15 re-review).
            ->where('created_at', '<=', $at)
            ->distinct()
            ->orderBy('billing_document_id')->orderBy('account_code')->orderBy('currency')
            ->get(['billing_document_id', 'account_code', 'currency']);

        foreach ($positions as $position) {
            $documentId = (string) $position->billing_document_id;
            $account = (string) $position->account_code;
            $code = (string) $position->currency;

            // Locked FIRST, then summed (A15 security review): a settlement
            // consuming a lot between a snapshot and this write would leave
            // the remaining lots carrying a value computed for more than they
            // hold.
            $this->database->connection()->transaction(function () use ($documentId, $account, $code, $huf, $onDate, $at, &$booked): void {
                $lots = $this->database->connection()->table('fx_lots')
                    ->where('billing_document_id', $documentId)
                    ->where('account_code', $account)
                    ->where('currency', $code)
                    ->where('amount_remaining_minor', '>', 0)
                    ->where('created_at', '<=', $at)
                    ->orderBy('seq')
                    ->lockForUpdate()
                    ->get(['id', 'amount_remaining_minor', 'huf_remaining_minor']);

                if ($lots->isEmpty()) {
                    return;
                }

                $conversion = $this->fx->convert(Money::of((int) $lots->sum('amount_remaining_minor'), $this->currency($code)), $huf, $onDate);
                $valued = $conversion->amount->amountMinor;
                $difference = $valued - (int) $lots->sum('huf_remaining_minor');

                if ($difference === 0) {
                    return;
                }

                $posted = $this->poster->postAdjustment(
                    $this->draft($account, $difference, $huf, $at),
                    Uuid::uuid5(self::NAMESPACE, "{$onDate}:{$documentId}:{$account}:{$code}")->toString(),
                    $documentId,
                    $code,
                    $conversion->rateIds()[0] ?? null,
                    $conversion->quoteDate(),
                );

                if ($posted === null) {
                    return;
                }

                $shares = Allocator::largestRemainder($valued, $lots->map(fn (object $lot): int => (int) $lot->amount_remaining_minor)->all());

                foreach ($lots->values() as $index => $lot) {
                    $this->database->connection()->table('fx_lots')->where('id', $lot->id)->update([
                        'huf_remaining_minor' => $shares[$index],
                        'updated_at' => Date::now(),
                    ]);
                }

                $booked++;
            });
        }

        foreach ($this->providerBalances() as $balance) {
            $currency = $this->currency($balance['currency']);
            $conversion = $this->fx->convert(Money::of($balance['amount'], $currency), $huf, $onDate);
            $difference = $conversion->amount->amountMinor - $balance['huf'];

            if ($difference === 0) {
                continue;
            }

            $posted = $this->poster->postAdjustment(
                $this->draft('1100', $difference, $huf, $at),
                Uuid::uuid5(self::NAMESPACE, "{$onDate}:1100:{$balance['currency']}")->toString(),
                null,
                $balance['currency'],
                $conversion->rateIds()[0] ?? null,
                $conversion->quoteDate(),
            );

            $booked += $posted === null ? 0 : 1;
        }

        return $booked;
    }

    /**
     * An asset (1100, 1200) worth more is a gain; a liability (2400) worth
     * more is a loss.
     */
    private function draft(string $account, int $difference, Currency $huf, DateTimeImmutable $at): JournalEntryDraft
    {
        $money = Money::of(abs($difference), $huf);
        $asset = $account !== '2400';
        $gain = $asset === ($difference > 0);

        $lines = match (true) {
            $asset && $gain => [JournalLineDraft::debit($account, $money, $money), JournalLineDraft::credit('4800', $money, $money)],
            $asset => [JournalLineDraft::debit('5400', $money, $money), JournalLineDraft::credit($account, $money, $money)],
            $gain => [JournalLineDraft::debit($account, $money, $money), JournalLineDraft::credit('4800', $money, $money)],
            default => [JournalLineDraft::debit('5400', $money, $money), JournalLineDraft::credit($account, $money, $money)],
        };

        return new JournalEntryDraft($gain ? 'Exchange revaluation gain' : 'Exchange revaluation loss', $huf, $lines, $at);
    }

    /**
     * The provider balance per foreign currency: its amount, and the forints
     * it carries — its own lines plus the forint adjustments that name it.
     *
     * @return list<array{currency: string, amount: int, huf: int}>
     */
    private function providerBalances(): array
    {
        $book = (string) Config::get('ventpay.money.ledger_currency');

        $rows = $this->database->connection()->table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.account_code', '1100')
            ->selectRaw('coalesce(e.realises_currency, l.currency) as currency,
                sum(case when l.currency = e.currency and e.currency <> ? then l.debit_minor - l.credit_minor else 0 end) as amount,
                sum(case when l.debit_minor > 0 then l.huf_amount_minor else -l.huf_amount_minor end) as huf', [$book])
            ->whereRaw('coalesce(e.realises_currency, l.currency) <> ?', [$book])
            ->groupByRaw('coalesce(e.realises_currency, l.currency)')
            ->get();

        return $rows->map(fn (object $row): array => [
            'currency' => (string) $row->currency,
            'amount' => (int) $row->amount,
            'huf' => (int) $row->huf,
        ])->filter(fn (array $row): bool => $row['amount'] !== 0)->values()->all();
    }

    private function currency(string $code): Currency
    {
        return $this->currencies->get($code);
    }
}

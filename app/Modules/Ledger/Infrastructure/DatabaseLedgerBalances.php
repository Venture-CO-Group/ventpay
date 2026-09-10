<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Infrastructure;

use App\Modules\Ledger\Domain\AccountBalance;
use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\Contracts\LedgerBalances;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * Reads the `ledger_balances` view.
 *
 * The view — not the materialized snapshot behind it: row level security does
 * not apply to a materialized view, so the snapshot is owner only and the view
 * carries the tenant filter. The application role has no privilege on the
 * snapshot at all, which is what keeps this from being a policy that has to be
 * remembered.
 */
final class DatabaseLedgerBalances implements LedgerBalances
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly Currencies $currencies,
        private readonly Ledger $ledger,
    ) {}

    public function all(): array
    {
        return $this->balances()
            ->orderBy('account_code')
            ->orderBy('currency')
            ->get()
            ->map(fn (object $row): AccountBalance => $this->toBalance($row))
            ->all();
    }

    public function forAccount(string $accountCode, string $currency): ?AccountBalance
    {
        $row = $this->balances()
            ->where('account_code', $accountCode)
            ->where('currency', $currency)
            ->first();

        return $row === null ? null : $this->toBalance($row);
    }

    public function refreshedAt(): ?Carbon
    {
        /** @var string|null $at */
        $at = $this->balances()->max('refreshed_at');

        return $at === null ? null : Carbon::parse($at);
    }

    public function isProvisional(): bool
    {
        return ! $this->ledger->isAuthoritative() || $this->refreshedAt() === null;
    }

    private function toBalance(object $row): AccountBalance
    {
        /** @var object{account_code: string, currency: string, balance_minor: int|string, huf_balance_minor: int|string, debit_minor: int|string, credit_minor: int|string, line_count: int|string, refreshed_at: string} $row */
        $currency = $this->currencies->get($row->currency);
        $huf = $this->currencies->get('HUF');

        return new AccountBalance(
            accountCode: $row->account_code,
            balance: Money::of((int) $row->balance_minor, $currency),
            hufBalance: Money::of((int) $row->huf_balance_minor, $huf),
            debits: Money::of((int) $row->debit_minor, $currency),
            credits: Money::of((int) $row->credit_minor, $currency),
            lineCount: (int) $row->line_count,
            refreshedAt: Carbon::parse($row->refreshed_at),
        );
    }

    private function balances(): Builder
    {
        return $this->database->connection()->table('ledger_balances');
    }
}

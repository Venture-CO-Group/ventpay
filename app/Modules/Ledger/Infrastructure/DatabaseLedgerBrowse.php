<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Infrastructure;

use App\Modules\Ledger\Domain\AccountingPeriod;
use App\Modules\Ledger\Domain\Contracts\LedgerBrowse;
use App\Modules\Ledger\Domain\LedgerAccount;
use App\Modules\Ledger\Domain\LedgerAccountType;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;

final readonly class DatabaseLedgerBrowse implements LedgerBrowse
{
    public function __construct(private DatabaseManager $database) {}

    public function accounts(): array
    {
        return $this->database->connection()->table('ledger_accounts')
            ->select(['code', 'name', 'type', 'active'])
            ->orderBy('code')->get()
            ->map(fn (object $row): LedgerAccount => new LedgerAccount(
                code: (string) $row->code,
                name: (string) $row->name,
                type: LedgerAccountType::from((string) $row->type),
                active: (bool) $row->active,
            ))->values()->all();
    }

    public function periods(): array
    {
        // Row level security scopes this table to the bound tenant.
        return $this->database->connection()->table('accounting_periods')
            ->select(['id', 'year', 'month', 'closed_at', 'closed_by', 'reopened_at', 'reopened_by', 'reopen_reason'])
            // Newest closing first WITHIN a month too: a reopened month has
            // two rows, and the current state — the later closing — must
            // stand above the one that was reopened.
            ->orderByDesc('year')->orderByDesc('month')->orderByDesc('closed_at')->get()
            ->map(fn (object $row): AccountingPeriod => new AccountingPeriod(
                id: (string) $row->id,
                year: (int) $row->year,
                month: (int) $row->month,
                closedAt: Carbon::parse((string) $row->closed_at),
                closedBy: (string) $row->closed_by,
                reopenedAt: $row->reopened_at === null ? null : Carbon::parse((string) $row->reopened_at),
                reopenedBy: $row->reopened_by === null ? null : (string) $row->reopened_by,
                reopenReason: $row->reopen_reason === null ? null : (string) $row->reopen_reason,
            ))->values()->all();
    }
}

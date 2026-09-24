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
            ->select(['year', 'month', 'closed_at', 'closed_by', 'reopened_at'])
            ->orderByDesc('year')->orderByDesc('month')->get()
            ->map(fn (object $row): AccountingPeriod => new AccountingPeriod(
                year: (int) $row->year,
                month: (int) $row->month,
                closedAt: Carbon::parse((string) $row->closed_at),
                closedBy: (string) $row->closed_by,
                reopenedAt: $row->reopened_at === null ? null : Carbon::parse((string) $row->reopened_at),
            ))->values()->all();
    }
}

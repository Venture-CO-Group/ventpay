<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain;

/**
 * An account's place in the chart — the `ledger_accounts_type_known` CHECK's
 * values, tied to it by a contract test.
 */
enum LedgerAccountType: string
{
    case Asset = 'asset';
    case Liability = 'liability';
    case Revenue = 'revenue';
    case Expense = 'expense';
    case Equity = 'equity';
}

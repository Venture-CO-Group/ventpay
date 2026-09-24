<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Ledger\Domain\AccountBalance;
use App\Modules\Ledger\Domain\AccountingPeriod;
use App\Modules\Ledger\Domain\Contracts\LedgerBalances;
use App\Modules\Ledger\Domain\Contracts\LedgerBrowse;
use App\Modules\Ledger\Domain\LedgerAccount;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The ledger (specifikáció 20.1, 8): balances by account against the chart,
 * and the closed months. `finance` and above. Read only.
 *
 * PROVISIONAL, SAID ON THE PAGE. Until LEDGER_AUTHORITATIVE is on, every
 * figure here is a proposal, and a number read off a screen gets quoted in a
 * board meeting unless the screen says what it is.
 */
final class LedgerController
{
    public function __invoke(AdminScope $scope, LedgerBalances $balances, LedgerBrowse $ledger): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Ledger', ['tenant' => null, 'balances' => []]);
        }

        [$rows, $periods, $provisional, $refreshedAt, $accounts] = $scope->forTenant($tenantId, fn (): array => [
            $balances->all(),
            $ledger->periods(),
            $balances->isProvisional(),
            $balances->refreshedAt(),
            $ledger->accounts(),
        ]);

        /** @var array<string, LedgerAccount> $chart */
        $chart = [];
        foreach ($accounts as $account) {
            $chart[$account->code] = $account;
        }

        return Inertia::render('Ledger', [
            'tenant' => $tenantId,
            'provisional' => $provisional,
            'refreshedAt' => $refreshedAt?->toIso8601String(),
            'balances' => array_map(fn (AccountBalance $b): array => [
                'account' => $b->accountCode,
                'name' => $chart[$b->accountCode]->name ?? null,
                'type' => ($chart[$b->accountCode] ?? null)?->type->value,
                'balance' => $b->balance->formatted(),
                'hufBalance' => $b->hufBalance->formatted(),
                'lineCount' => $b->lineCount,
            ], $rows),
            'periods' => array_map(fn (AccountingPeriod $p): array => [
                'month' => sprintf('%04d-%02d', $p->year, $p->month),
                'closedAt' => $p->closedAt->toIso8601String(),
                'closedBy' => $p->closedBy,
                'reopenedAt' => $p->reopenedAt?->toIso8601String(),
            ], $periods),
        ]);
    }
}

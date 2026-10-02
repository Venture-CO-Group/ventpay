<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Ledger\Domain\AccountBalance;
use App\Modules\Ledger\Domain\AccountingPeriod;
use App\Modules\Ledger\Domain\Contracts\LedgerBalances;
use App\Modules\Ledger\Domain\Contracts\LedgerBrowse;
use App\Modules\Ledger\Domain\LedgerAccount;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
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

        $locale = MoneyDisplay::requestLocale();

        return Inertia::render('Ledger', [
            'tenant' => $tenantId,
            'provisional' => $provisional,
            'refreshedAt' => $refreshedAt?->toIso8601String(),
            // STALE past twice the refresh cadence (every fifteen minutes):
            // after go-live a stopped refresh would otherwise show days-old
            // balances as the book of record, with a bare timestamp beside them.
            'stale' => $refreshedAt !== null && $refreshedAt->lt(now()->subMinutes(self::STALE_AFTER_MINUTES)),
            // Whether the snapshot exists at all. Without it an empty list is
            // "not built yet", never "nothing booked" — a new tenant books
            // before the refresh includes it, and if the refresh stops, that
            // lasts as long as the stoppage.
            'built' => $refreshedAt !== null,
            'balances' => array_map(fn (AccountBalance $b): array => [
                'account' => $b->accountCode,
                'name' => $chart[$b->accountCode]->name ?? null,
                'type' => ($chart[$b->accountCode] ?? null)?->type->value,
                // A SIDE AND A MAGNITUDE, not a signed number. Debit minus
                // credit made every revenue, liability and equity balance
                // negative; "−12 M revenue" read aloud is a loss.
                'balance' => $b->balance->absolute()->displayIn($locale),
                'side' => self::side($b->balance),
                'hufBalance' => $b->hufBalance->absolute()->displayIn($locale),
                'hufSide' => self::side($b->hufBalance),
                'lineCount' => $b->lineCount,
            ], $rows),
            'periods' => array_map(fn (AccountingPeriod $p): array => [
                'id' => $p->id,
                'month' => sprintf('%04d-%02d', $p->year, $p->month),
                'closedAt' => $p->closedAt->toIso8601String(),
                'closedBy' => $p->closedBy,
                'reopenedAt' => $p->reopenedAt?->toIso8601String(),
                // Who reopened it and why — the owner's decision on #33 is
                // that a reader sees both, not the name of whoever closed it.
                'reopenedBy' => $p->reopenedBy,
                'reopenReason' => $p->reopenReason,
            ], $periods),
        ]);
    }

    /**
     * Twice the refresh cadence — `ventpay:refresh-ledger-balances` runs
     * `everyFifteenMinutes()` in routes/console.php. Change one, change both,
     * or every page reads "out of date" (or never does).
     */
    private const STALE_AFTER_MINUTES = 30;

    private static function side(Money $balance): ?string
    {
        return match (true) {
            $balance->isPositive() => 'debit',
            $balance->isNegative() => 'credit',
            default => null,
        };
    }
}

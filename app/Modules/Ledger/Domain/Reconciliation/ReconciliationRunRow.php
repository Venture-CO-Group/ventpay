<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Reconciliation;

use Illuminate\Support\Carbon;

/**
 * One reconciliation run as the accounting report shows it: the three figures
 * that were compared — the provider's, what the payments recorded, and what the
 * ledger's 1100 said (null while the ledger was not authoritative) — in the
 * run's currency's minor units.
 */
final readonly class ReconciliationRunRow
{
    public function __construct(
        public string $provider,
        public Carbon $periodStart,
        public Carbon $periodEnd,
        public string $currency,
        public string $state,
        public int $providerTotalMinor,
        public int $recordedTotalMinor,
        public ?int $ledgerTotalMinor,
        public int $openItems,
    ) {}
}

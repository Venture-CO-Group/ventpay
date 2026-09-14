<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Reconciliation;

use App\Modules\Platform\Domain\Money\Money;

/**
 * What one run compared, and what it found.
 *
 * The totals are on it and not only the differences. A run that found nothing
 * is evidence — but only beside the figures it compared, because a run that
 * compared nothing finds nothing too, and the two look identical from the
 * outside.
 */
final readonly class ReconciliationResult
{
    /**
     * @param  list<ReconciliationFinding>  $findings
     */
    public function __construct(
        public string $runId,
        public Money $providerTotal,
        public Money $recordedTotal,
        /** Null while the ledger is not the official source (HUMAN-QUEUE #1). */
        public ?Money $ledgerTotal,
        public array $findings,
        /**
         * How many of the provider's movements belong to another tenant.
         *
         * One provider account serves every tenant, so its ledger is the whole
         * platform's. The number is here so a reader can tell "we compared
         * nothing because there was nothing" from "we compared nothing because
         * it was all somebody else's".
         */
        public int $foreignCount = 0,
        /**
         * Movements no tenant claims, by reference.
         *
         * Not findings — they are not this tenant's — but not silence either:
         * a charge nobody created is the most alarming thing this job can see.
         *
         * @var list<string>
         */
        public array $unattributed = [],
    ) {}

    public function balances(): bool
    {
        return $this->findings === []
            && $this->providerTotal->amountMinor === $this->recordedTotal->amountMinor;
    }
}

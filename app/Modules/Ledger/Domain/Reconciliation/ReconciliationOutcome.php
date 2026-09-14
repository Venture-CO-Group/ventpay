<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Reconciliation;

/**
 * One run's two audiences, kept apart.
 *
 * `result` is the tenant's: what was compared and what differs. `diagnostics`
 * is the operator's: what the run saw about the provider account everybody
 * shares. Returning one object with both fields mixed in is how the second
 * ends up on the first's screen.
 */
final readonly class ReconciliationOutcome
{
    public function __construct(
        public ReconciliationResult $result,
        public ReconciliationDiagnostics $diagnostics,
    ) {}
}

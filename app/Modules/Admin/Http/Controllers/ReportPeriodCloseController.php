<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Problem\Problem;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Ledger\Domain\Contracts\ReconciliationReadout;
use App\Modules\Ledger\Domain\Reconciliation\MonthNotReconciled;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Closes an accounting month from the Riportok screen (M7.10).
 *
 * The close itself is the Ledger's (`Reconciliation::close`): it refuses a
 * month that is not fully covered by completed reconciliation runs or still has
 * an open difference, records the close in `accounting_periods` and in the
 * audit trail, and never touches a ledger row. This controller adds nothing to
 * that — it asks, names the person, and translates the refusal.
 *
 * `finance` and above; the person is the signed-in administrator's ventSSO
 * subject. Reopening stays the owner's command (`ventpay:reopen-period`).
 */
final class ReportPeriodCloseController
{
    public function __construct(
        private readonly Reconciliation $close,
        private readonly ReconciliationReadout $readout,
        private readonly Tenants $tenants,
    ) {}

    public function __invoke(Request $request, string $period): JsonResponse
    {
        $month = ReportPeriod::parse($period, $this->tenants->timezone());

        abort_if($month === null, 404);

        $identity = $request->attributes->get('admin_identity');

        abort_unless($identity instanceof SsoIdentity, 401);

        if (! $month->hasEnded()) {
            return Problem::response(422, 'period_not_ended', 'Period not ended', 'A month closes on figures that exist: it has not ended yet.');
        }

        if ($this->readout->forMonth($month->year, $month->month)->closed) {
            return Problem::response(422, 'period_already_closed', 'Period already closed', 'This month is already closed. Reopening is a separate, audited act.');
        }

        try {
            $this->close->close($month->year, $month->month, $identity->subject);
        } catch (UniqueConstraintViolationException $e) {
            // Only the one index that says "this month is closed": anything else
            // that is unique is a different problem and must not wear this name.
            if (! str_contains($e->getMessage(), 'accounting_periods_one_standing_close')) {
                throw $e;
            }

            // A concurrent close won between the check above and the insert.
            return Problem::response(422, 'period_already_closed', 'Period already closed', 'This month is already closed. Reopening is a separate, audited act.');
        } catch (MonthNotReconciled $e) {
            // Whatever the reason (a hole in the runs, an open difference), the
            // answer is the same: reconcile first. The detail is the Domain's.
            return Problem::response(422, 'period_not_reconciled', 'Period not reconciled', $e->getMessage());
        }

        return new JsonResponse(['closed' => true, 'period' => $month->label()]);
    }
}

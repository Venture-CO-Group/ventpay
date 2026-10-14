<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Console\Command;

/**
 * Open an accounting month that was closed by mistake — HUMAN-QUEUE #33.
 *
 * A COMMAND RATHER THAN HAND-WRITTEN SQL, and the argument is the one
 * `ventpay:reverse-vat` and `ventpay:reopen-fiscal-document` already make: a
 * step only a `psql` history knows about is the same defect as an automatic
 * one nobody decided — the absence of a trace. This one writes the reason and
 * the name onto the period row itself and into the audit trail.
 *
 * ON THE OWNER CONNECTION, because the application role has no `update` on
 * `accounting_periods` and the owner decided it keeps none. That costs one
 * thing and it is worth naming: the reopening and its audit line are two
 * transactions on two connections, so a process that dies between them leaves
 * an audit trail with no line about a month that really did reopen. The order
 * is chosen so that this is the harmless direction — the reopening goes
 * first, and the period row itself already carries who, why and when. The
 * columns ARE the record; the audit line is the index into it.
 *
 * A COMMAND RATHER THAN A SCREEN because the admin interface is blocked on
 * packages that do not exist yet (HUMAN-QUEUE #56).
 *
 * WHAT THE OPERATOR IS AGREEING TO, and the command says it out loud because
 * it is easy to reopen a month without thinking about the second half:
 *
 * - the month goes back to exactly the state it was in BEFORE the close.
 *   Reconciliation runs may write into it again, which is the point — and
 *   also means fresh open items can appear where the books said there were
 *   none;
 * - closing it again runs the coverage check again, from scratch — but
 *   against the runs that are there, INCLUDING the ones that were there
 *   before the close. Reopening does not invalidate them. The owner was asked
 *   whether a re-close should demand a fresh run and said no (2026-09-21):
 *   when the month was fine and only the month NUMBER was wrong, there is
 *   nothing to re-run, and demanding it would strand the month until the
 *   daily job came round. If the figures themselves were wrong, running the
 *   reconciliation again is the operator's job and this command does not do
 *   it for them.
 *
 * The close is not deleted. It stays on the row with the reopening beside it,
 * so the books show that the month was closed, and then opened again, by
 * somebody, for a stated reason.
 */
final class VentpayReopenPeriodCommand extends Command
{
    use ChoosesMode;

    protected $signature = 'ventpay:reopen-period
        {tenant : The tenant id}
        {year : The accounting year, four digits}
        {month : The accounting month, 1-12}
        {--reason= : Why the close was wrong — recorded on the period and in the audit trail}
        {--operator= : Who is deciding this, as a stated name}
        {--mode= : test or live (required once live payments are on)}';

    protected $description = 'Reopen a closed accounting month, with a reason and a name on it.';

    public function handle(TenantContext $context, Reconciliation $reconciliation): int
    {
        $mode = $this->chosenMode();

        $reason = trim((string) $this->option('reason'));
        $operator = trim((string) $this->option('operator'));

        if ($reason === '') {
            $this->error('--reason is required: say why the close was wrong.');

            return self::FAILURE;
        }

        if ($operator === '') {
            $this->error('--operator is required: the audit trail has to say who decided this.');

            return self::FAILURE;
        }

        $year = (int) $this->argument('year');
        $month = (int) $this->argument('month');

        $context->runFor(
            (string) $this->argument('tenant'),
            function () use ($reconciliation, $year, $month, $reason, $operator): void {
                $reconciliation->reopen($year, $month, $reason, $operator);
            },
            $mode,
        );

        $this->line(sprintf('Accounting month %04d-%02d is open again.', $year, $month));
        $this->line('It is back to the state it was in before the close: runs may write into it, and new open');
        $this->line('items can appear where the books said there were none.');
        $this->line('Closing it again re-runs the coverage check — against the runs that exist, including the');
        $this->line('ones from before the close. If the FIGURES were wrong rather than the month number,');
        $this->line('reconcile the month again yourself first; this command does not do it for you.');
        $this->line('The close itself is kept, with your reason and name beside it.');
        $this->line('And until this month is closed again, no later month can be closed.');

        return self::SUCCESS;
    }
}

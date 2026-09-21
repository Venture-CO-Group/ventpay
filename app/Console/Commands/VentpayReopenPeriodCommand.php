<?php

declare(strict_types=1);

namespace App\Console\Commands;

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
 * the name onto the period row itself and into the audit trail, in one
 * transaction, and it does it through the application role like every other
 * write in the system.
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
 * - closing it again needs FULL COVERAGE again. Not "the runs that were there
 *   at the time": completed runs covering every moment of the month, checked
 *   from scratch. A month reopened and left open is a month that quietly
 *   never closes.
 *
 * The close is not deleted. It stays on the row with the reopening beside it,
 * so the books show that the month was closed, and then opened again, by
 * somebody, for a stated reason.
 */
final class VentpayReopenPeriodCommand extends Command
{
    protected $signature = 'ventpay:reopen-period
        {tenant : The tenant id}
        {year : The accounting year, four digits}
        {month : The accounting month, 1-12}
        {--reason= : Why the close was wrong — recorded on the period and in the audit trail}
        {--operator= : Who is deciding this, as a stated name}';

    protected $description = 'Reopen a closed accounting month, with a reason and a name on it.';

    public function handle(TenantContext $context, Reconciliation $reconciliation): int
    {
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
        );

        $this->line(sprintf('Accounting month %04d-%02d is open again.', $year, $month));
        $this->line('It is back to the state it was in before the close: runs may write into it, and new open');
        $this->line('items can appear where the books said there were none.');
        $this->line('Closing it again needs full coverage again — completed runs over every moment of the month,');
        $this->line('checked from scratch, not the runs that happened to be there the first time.');
        $this->line('The close itself is kept, with your reason and name beside it.');

        return self::SUCCESS;
    }
}

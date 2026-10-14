<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Console\Command;

/**
 * Put a stuck fiscal document back within the queue's reach.
 *
 * THE WAY OUT, and until now there was none. Two paths close a document: the
 * provider refusing, and a storno whose outcome could not be established —
 * and the second one's own message says it is waiting for a person. It was
 * waiting with nothing to wait for. The second reviewer put it plainly: this
 * round built two new roads into `failed` and none out of it.
 *
 * A COMMAND RATHER THAN A SCREEN because the admin interface is blocked on
 * packages that do not exist yet (HUMAN-QUEUE #56). A command rather than
 * hand-written SQL for good, and the argument is `ventpay:reverse-vat`'s: a
 * step that only a `psql` history knows about is the same defect as an
 * automatic one nobody decided — the absence of a trace.
 *
 * WHAT THE OPERATOR HAS TO HAVE DONE FIRST, and what the reason records: gone
 * to the provider and established what actually exists there. For a storno
 * that means checking whether the invoice is already cancelled. Reopening
 * without looking asks the provider for a second real, numbered,
 * tax-reported document.
 *
 * The attempt counter is not reset. How many times the provider was asked is
 * a fact about this document, and a reopening does not unmake it — so a
 * document reopened at its ceiling gets one more attempt, not eight.
 *
 * AND IT QUEUES THE WORK. Putting the row back to `pending` on its own does
 * nothing at all: the two issuance jobs are each dispatched from exactly one
 * place — an outbox listener on an event that will not fire again — so the
 * operator would have done the checking this command demands, been told it
 * succeeded, and left a document that never moves. A recovery path that
 * reports success without recovering anything is worse than no path: nobody
 * looks at it twice.
 */
final class VentpayReopenFiscalDocumentCommand extends Command
{
    use ChoosesMode;

    protected $signature = 'ventpay:reopen-fiscal-document
        {tenant : The tenant id}
        {document : The fiscal document id — not the billing document}
        {--reason= : What was established at the provider, and how}
        {--operator= : Who is deciding this — recorded in the audit trail as a stated name}
        {--mode= : test or live (required once live payments are on)}';

    protected $description = 'Return a failed or abandoned fiscal document to the queue after a person has checked it.';

    public function handle(TenantContext $context, FiscalIssuance $issuance): int
    {
        $mode = $this->chosenMode();

        $reason = trim((string) $this->option('reason'));
        $operator = trim((string) $this->option('operator'));

        if ($reason === '') {
            $this->error('--reason is required: say what you checked at the provider and what you found.');

            return self::FAILURE;
        }

        if ($operator === '') {
            $this->error('--operator is required: the audit trail has to say who decided this.');

            return self::FAILURE;
        }

        $documentId = (string) $this->argument('document');

        $context->runFor((string) $this->argument('tenant'), function () use ($issuance, $documentId, $reason, $operator): void {
            $issuance->reopen($documentId, $reason, $operator);
        }, $mode);

        $this->line("Fiscal document {$documentId} is pending again, and its issuance job is queued.");
        $this->line('Its attempt count was kept: the provider was asked those times, and reopening does not unmake that.');
        $this->line('If a job for it is still in flight, this one stands down — run the command again in a minute.');
        $this->line('And if the provider does not answer the next query either, what you established is used up:');
        $this->line('check again and reopen again. It authorises one send, never a standing permission.');

        return self::SUCCESS;
    }
}

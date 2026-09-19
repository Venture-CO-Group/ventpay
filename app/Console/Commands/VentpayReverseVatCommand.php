<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Console\Command;

/**
 * Reduce the output tax on a written-off receivable (HUMAN-QUEUE #1/b).
 *
 * Owner decision of 2026-09-19: the write-off no longer reverses VAT by
 * itself. Áfa tv. 77. § (7) makes the reduction conditional, and the
 * conditions — that the receivable is uncollectible in the law's sense, that
 * the customer was notified, that there is documentary proof — are checked by
 * a person, not by a dunning run.
 *
 * A COMMAND RATHER THAN A SCREEN, for now: the admin interface is blocked on
 * packages that do not exist yet (HUMAN-QUEUE #56). A command rather than
 * hand-written SQL for good: the same argument as the period reopening in
 * HUMAN-QUEUE #33 — a tax step that only a `psql` history knows about is the
 * same defect as an automatic one nobody decided. The absence of a trace.
 *
 * The reason is required and goes into the audit log and into the event. It is
 * where the documentary proof is named, so an accountant reading the return
 * months later can find it.
 */
final class VentpayReverseVatCommand extends Command
{
    protected $signature = 'ventpay:reverse-vat
        {tenant : The tenant id}
        {document : The written-off billing document}
        {--reason= : Why the conditions of Áfa tv. 77. § (7) are met, and what proves it}';

    protected $description = 'Reverse the output VAT on a receivable already written off as uncollectible.';

    public function handle(TenantContext $context, BillingDocuments $documents): int
    {
        $reason = trim((string) $this->option('reason'));

        if ($reason === '') {
            // Refused here as well as in the contract, so nothing is written
            // and the operator is told what is missing rather than shown an
            // exception from three layers down.
            $this->error('--reason is required: say which conditions were checked and what documents them.');

            return self::FAILURE;
        }

        $documentId = (string) $this->argument('document');

        $context->runFor((string) $this->argument('tenant'), function () use ($documents, $documentId, $reason): void {
            $documents->reverseVat($documentId, $reason);
        });

        $this->line("The VAT on billing document {$documentId} is reversed.");
        $this->line('The entry reaches the ledger through the outbox, and only while LEDGER_AUTHORITATIVE is on.');

        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Documents\DocumentRef;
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
        {document? : The written-off billing document — omit to LIST what is waiting}
        {--reason= : Why the conditions of Áfa tv. 77. § (7) are met, and what proves it}
        {--operator= : Who is deciding this — recorded in the audit trail as a stated name}';

    protected $description = 'Reverse the output VAT on a receivable already written off as uncollectible.';

    public function handle(TenantContext $context, BillingDocuments $documents): int
    {
        $tenantId = (string) $this->argument('tenant');

        if ($this->argument('document') === null) {
            // WITHOUT A DOCUMENT, IT LISTS. The owner's decision of
            // 2026-09-20 leaves the VAT of a written-off receivable standing
            // on the claim until a person establishes that Áfa tv. 77. § (7)
            // applies — which is the right treatment and has one consequence:
            // the reversal waits on somebody REMEMBERING. Nothing in this
            // system showed which documents were waiting, and what is not
            // listed is not done.
            return $this->listWaiting($context, $documents, $tenantId);
        }

        $reason = trim((string) $this->option('reason'));
        $operator = trim((string) $this->option('operator'));

        if ($reason === '') {
            // Refused here as well as in the contract, so nothing is written
            // and the operator is told what is missing rather than shown an
            // exception from three layers down.
            $this->error('--reason is required: say which conditions were checked and what documents them.');

            return self::FAILURE;
        }

        if ($operator === '') {
            // The whole argument for a command rather than hand-written SQL is
            // the trace. A console run has no signed-in member, so the audit
            // actor is the system — without a stated name the trail says why
            // the output tax fell and not who decided it should.
            $this->error('--operator is required: the audit trail has to say who decided this.');

            return self::FAILURE;
        }

        $documentId = (string) $this->argument('document');

        $context->runFor($tenantId, function () use ($documents, $documentId, $reason, $operator): void {
            $documents->reverseVat($documentId, $reason, $operator);
        });

        $this->line("The VAT on billing document {$documentId} is reversed.");
        // Not "only while LEDGER_AUTHORITATIVE is on", which this used to say:
        // the ledger posts regardless, and the switch only decides whether its
        // figures are the book of record or marked provisional.
        $this->line('The entry reaches the ledger through the outbox; until LEDGER_AUTHORITATIVE is on, its figures are marked provisional.');

        return self::SUCCESS;
    }

    /**
     * What is waiting, oldest first.
     *
     * Oldest first because the oldest is the one whose window is closing: the
     * right to reduce output tax is not open for ever, and a list ordered by
     * anything else buries the urgent item.
     */
    private function listWaiting(TenantContext $context, BillingDocuments $documents, string $tenantId): int
    {
        /** @var list<DocumentRef> $waiting */
        $waiting = $context->runFor($tenantId, fn (): array => $documents->awaitingVatReversal());

        if ($waiting === []) {
            $this->line('No written-off document is waiting for a VAT reversal.');

            return self::SUCCESS;
        }

        $this->line('Written off, with output tax not yet reversed — oldest first:');
        $this->newLine();

        $this->table(
            ['Billing document', 'VAT still standing', 'Written off'],
            array_map(fn ($document): array => [
                $document->id,
                $document->outstandingTax()->formatted(),
                // The date the claim was given up on — not the period's end,
                // which is a different fact and was under this heading.
                $document->writtenOffAt?->toDateString() ?? '—',
            ], $waiting),
        );

        $this->newLine();
        $this->line('Each one needs somebody to check Áfa tv. 77. § (7) before it is reversed.');
        $this->line('Then: ventpay:reverse-vat '.$tenantId.' <document> --reason=... --operator=...');

        return self::SUCCESS;
    }
}

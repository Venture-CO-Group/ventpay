<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Infrastructure\DocumentArchiveFactory;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\MaintenanceLog;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Support\Fiscal\FiscalArchiveLock;
use App\Support\Fiscal\FiscalRetentionEligibility;
use App\Support\Fiscal\FiscalRetentionLine;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The eight-year horizon (M6.6b — HUMAN-QUEUE #10, #12, #50).
 *
 * `ventpay.retention.fiscal_years` existed and nothing read it. The audit
 * trail and the archived invoice PDFs — unencrypted, naming the buyer, until
 * ventVault takes them — were kept for ever.
 *
 * The count starts at the end of the fiscal year (Számv. tv. 169. §), with a
 * year of margin while the legal reading is open (HUMAN-QUEUE #79): what
 * belongs to year Y may go from 1 January of Y + fiscal_years + margin + 1.
 * So on 27 September 2026, with the defaults, the line is 1 January 2017.
 *
 * What goes: audit rows older than the line, and archived PDFs of fiscal
 * documents issued before it. What stays: the fiscal document ROW (number,
 * state, amounts — the register itself), with the PDF reference marked
 * `[retention]` so nothing tries to archive it again. Documents, the ledger
 * and payments are not touched here.
 */
final class VentpayPruneFiscalCommand extends Command
{
    private const MINIMUM_YEARS = 8;

    /** @var string */
    protected $signature = 'ventpay:prune-fiscal
        {--force : Do not ask for confirmation}
        {--dry-run : Report what would go and remove nothing}
        {--connection=pgsql_owner : The owner connection to run as}';

    /** @var string */
    protected $description = 'Remove audit rows and archived invoice PDFs past the fiscal retention horizon.';

    public function __construct(
        private readonly CurrentActor $actors,
        private readonly MaintenanceLog $maintenance,
        private readonly AuditLog $audit,
    ) {
        parent::__construct();
    }

    public function handle(DatabaseManager $database, TenantContext $context): int
    {
        $years = (int) Config::get('ventpay.retention.fiscal_years');
        $margin = max(0, (int) Config::get('ventpay.retention.fiscal_margin_years', 1));

        if ($years < self::MINIMUM_YEARS) {
            // The law's floor, not a preference: a shorter setting would
            // delete records a tax audit is entitled to see.
            $this->error("ventpay.retention.fiscal_years is {$years}; accounting records are kept for at least ".self::MINIMUM_YEARS.' years.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $boundary = Date::now()->startOfYear()->subYears($years + $margin)->toDateString();

        if (! $dryRun && $this->option('force') !== true
            && ! $this->confirm("Remove audit rows and invoice PDFs from before {$boundary} (each tenant's own calendar)?", false)) {
            return self::FAILURE;
        }

        /** @var string $connectionName */
        $connectionName = $this->option('connection') ?: 'pgsql_owner';
        $owner = $database->connection($connectionName);
        $variable = (string) Config::get('ventpay.tenancy.session_variable');

        $audit = 0;
        $pdfs = 0;
        $failed = 0;

        try {
            foreach ($owner->table('tenants')->orderBy('id')->get(['id', 'timezone']) as $tenant) {
                $tenantId = (string) $tenant->id;

                try {
                    // The tenant's New Year, not UTC's: a Budapest document
                    // from 00:30 on 1 January is still 31 December in UTC.
                    // And a year of margin on top of the eight (HUMAN-QUEUE
                    // #79): where the count starts — the balance sheet date,
                    // the approval of the accounts, a fiscal year that is not
                    // the calendar year — is a legal reading not yet made,
                    // and keeping a year longer is lawful where deleting a
                    // year early is not.
                    $line = FiscalRetentionLine::for((string) ($tenant->timezone ?: 'UTC'));
                } catch (Throwable $e) {
                    $failed++;
                    Log::warning('ventPay skipped a tenant in the fiscal prune: unreadable time zone.', ['tenant_id' => $tenantId]);

                    continue;
                }

                $owner->statement('select set_config(?, ?, false)', [$variable, $tenantId]);

                [$removedAudit, $removedPdfs, $failedPdfs] = $this->pruneTenant($owner, $connectionName, $context, $tenantId, $line, $dryRun);

                $audit += $removedAudit;
                $pdfs += $removedPdfs;
                $failed += $failedPdfs;
            }
        } finally {
            // Whatever happened: a reused owner connection must not run its
            // next job inside the last tenant.
            $owner->statement('select set_config(?, ?, false)', [$variable, '']);
        }

        $verb = $dryRun ? 'would be removed' : 'removed';
        $this->info("Before {$boundary} (each tenant's calendar): {$audit} audit row(s) and {$pdfs} invoice PDF(s) {$verb}.");

        if ($failed > 0) {
            $this->warn("{$failed} item(s) could not be removed; see the log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * One tenant. Every query names the tenant: an owner that is a superuser
     * (dev, CI — and nothing in the repository says production is not)
     * bypasses row level security, and the first tenant's pass would reach
     * every tenant.
     *
     * @return array{int, int, int} audit rows, PDFs, failures
     */
    private function pruneTenant(
        ConnectionInterface $owner,
        string $connectionName,
        TenantContext $context,
        string $tenantId,
        Carbon $line,
        bool $dryRun,
    ): array {
        $oldAudit = $owner->table('audit_logs')->where('tenant_id', $tenantId)->where('created_at', '<', $line);

        if ($dryRun) {
            $oldPdfsCount = FiscalRetentionEligibility::applyPrunable(
                $owner->table('fiscal_documents')->where('tenant_id', $tenantId),
                'fiscal_documents',
                $tenantId,
                $line,
            )->count();

            return [$oldAudit->count(), $oldPdfsCount, 0];
        }

        $pdfs = 0;
        $failed = 0;
        $lockAcquired = false;

        // Held for the whole tenant, BEFORE the SELECT: `ventpay:archive-
        // pending-to-vault` takes the same lock for the same reason, and a
        // row it is mid-move on must not be read here — let alone discarded
        // — between the transfer's own read and its write. A row the
        // transfer had already claimed but this SELECT still saw as prunable
        // would be exactly the interleaving the lock exists to prevent.
        try {
            FiscalArchiveLock::acquire($owner, $tenantId);
            $lockAcquired = true;
        } catch (Throwable $e) {
            $failed++;
            Log::warning('ventPay could not acquire the fiscal archive lock for a tenant; its PDFs were skipped this run.', [
                'tenant_id' => $tenantId,
                'exception' => $e::class,
            ]);
        }

        if ($lockAcquired) {
            try {
                // Issued before the line — and not a document a NEWER,
                // still-kept correction refers to: a 2017 invoice corrected
                // in 2020 is read together with that correction until the
                // correction's own horizon. Shared with `ventpay:archive-
                // pending-to-vault` (`FiscalRetentionEligibility`) so the two
                // commands never disagree about which row that is.
                $oldPdfs = FiscalRetentionEligibility::applyPrunable(
                    $owner->table('fiscal_documents')->where('tenant_id', $tenantId),
                    'fiscal_documents',
                    $tenantId,
                    $line,
                )->get(['id', 'pdf_reference', 'livemode']);

                foreach ($oldPdfs as $document) {
                    // The owner reads both worlds; the document's own is the
                    // one its archive and audit row belong to (ADR 0004).
                    $mode = Mode::fromLivemode((bool) $document->livemode);

                    try {
                        if ($document->pdf_reference !== null) {
                            $reference = (string) $document->pdf_reference;

                            // Which archive OWNS this reference: a row still
                            // shaped like `PendingVaultArchive` wrote it —
                            // possibly issued before the driver switch, or by
                            // a worker still running the old config — reads
                            // through the KNOWN pending reader regardless of
                            // what is configured now. Anything else reads
                            // through whatever IS configured. Without this
                            // split, a `ventvault-pending/…` row left behind
                            // after the switch could never be pruned again:
                            // the configured archive would not recognise its
                            // shape, and PAYMENTS_LIVE-style factories throw
                            // rather than guess.
                            $archive = str_starts_with($reference, 'ventvault-pending/')
                                ? app(DocumentArchiveFactory::class)->make('pending')
                                : app(DocumentArchive::class);

                            // The file through the archive, under the
                            // tenant: the path check lives there. It throws
                            // when the file stays.
                            $context->runFor($tenantId, fn () => $archive->discard($reference), $mode);
                        }

                        // Marked even without a file: an issued document with no PDF
                        // past its horizon must not have one fetched and archived now.
                        $owner->table('fiscal_documents')->where('tenant_id', $tenantId)->where('id', $document->id)->update([
                            'pdf_reference' => FiscalRetentionEligibility::RETENTION_MARKER,
                            'updated_at' => Date::now(),
                        ]);

                        $context->runFor($tenantId, fn () => $this->audit->record(
                            action: 'fiscal_document.pdf_discarded',
                            resourceType: 'fiscal_document',
                            resourceId: (string) $document->id,
                            actor: $this->actors->actor(),
                            changes: ['reason' => 'retention', 'cutoff' => $line->toIso8601String(), 'file' => $document->pdf_reference !== null],
                        ), $mode);

                        $pdfs++;
                    } catch (Throwable $e) {
                        $failed++;

                        Log::warning('ventPay could not remove an archived invoice past its retention.', [
                            'fiscal_document_id' => (string) $document->id,
                            'exception' => $e::class,
                        ]);
                    }
                }
            } finally {
                FiscalArchiveLock::release($owner, $tenantId);
            }
        }

        if ($pdfs > 0) {
            $this->maintenance->record(
                connection: $connectionName,
                command: 'ventpay:prune-fiscal',
                target: 'invoice_pdfs',
                affected: $pdfs,
                actor: $this->actors->actor(),
                options: ['tenant_id' => $tenantId],
                cutoff: $line,
            );
        }

        // The retained buyer of a forgotten customer (M6.6a) goes when none
        // of the customer's invoices is still inside the horizon: it exists
        // to correct those invoices, and outlives them for no reason.
        $buyers = (int) $owner->transaction(function () use ($owner, $connectionName, $tenantId, $line): int {
            // Kept while ANY of the customer's billing documents still needs
            // it: one with a fiscal document inside the horizon or not issued
            // yet — and one with no issued fiscal document at all, whose
            // invoice may still be coming and would be built from this row.
            $removed = $owner->table('fiscal_buyers')
                ->where('tenant_id', $tenantId)
                ->whereNotExists(fn ($query) => $query
                    ->from('billing_documents')
                    ->where('billing_documents.tenant_id', $tenantId)
                    ->whereColumn('billing_documents.customer_id', 'fiscal_buyers.customer_id')
                    ->where(fn ($needs) => $needs
                        // No finished fiscal document before the line: an
                        // issued one, or one a person abandoned (terminal,
                        // nothing will retry it) — dated by its creation.
                        ->whereNotExists(fn ($finished) => $finished
                            ->from('fiscal_documents')
                            ->whereColumn('fiscal_documents.billing_document_id', 'billing_documents.id')
                            ->where(fn ($done) => $done
                                ->where(fn ($issued) => $issued->where('fiscal_documents.state', 'issued')->where('fiscal_documents.issued_at', '<', $line))
                                ->orWhere(fn ($abandoned) => $abandoned->where('fiscal_documents.state', 'abandoned')->where('fiscal_documents.created_at', '<', $line))))
                        // Or one still open (pending, failed) or issued
                        // inside the horizon.
                        ->orWhereExists(fn ($recent) => $recent
                            ->from('fiscal_documents')
                            ->whereColumn('fiscal_documents.billing_document_id', 'billing_documents.id')
                            ->where(fn ($open) => $open
                                ->whereIn('fiscal_documents.state', ['pending', 'failed'])
                                ->orWhere('fiscal_documents.issued_at', '>=', $line)))))
                ->delete();

            if ($removed > 0) {
                $this->maintenance->record(
                    connection: $connectionName,
                    command: 'ventpay:prune-fiscal',
                    target: 'fiscal_buyers',
                    affected: $removed,
                    actor: $this->actors->actor(),
                    options: ['tenant_id' => $tenantId],
                    cutoff: $line,
                );
            }

            return $removed;
        });

        // The audit rows and the record of their going, in one transaction:
        // thinning an append-only table must not be able to leave nothing
        // behind saying how much went.
        $audit = (int) $owner->transaction(function () use ($oldAudit, $connectionName, $tenantId, $line): int {
            $removed = $oldAudit->delete();

            if ($removed > 0) {
                $this->maintenance->record(
                    connection: $connectionName,
                    command: 'ventpay:prune-fiscal',
                    target: 'audit_logs',
                    affected: $removed,
                    actor: $this->actors->actor(),
                    options: ['tenant_id' => $tenantId],
                    cutoff: $line,
                );
            }

            return $removed;
        });

        return [$audit, $pdfs, $failed];
    }
}

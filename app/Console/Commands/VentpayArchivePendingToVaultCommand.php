<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Infrastructure\DocumentArchiveFactory;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Tenancy\TenantSummary;
use App\Support\Fiscal\FiscalArchiveLock;
use App\Support\Fiscal\FiscalRetentionLine;
use App\Support\Logging\SafeReason;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Moving what `PendingVaultArchive` wrote, once a later archive exists (M6.6e).
 *
 * `PendingVaultArchive` never migrates itself — it only ever writes and reads
 * its own prefix. This command is the other half: once
 * `ventpay.invoicing.archive.driver` names something other than `'pending'`,
 * it walks every tenant's `fiscal_documents` rows still pointing at a
 * `ventvault-pending/…` reference and moves each, one row at a time:
 *
 * 1. read the bytes back from the pending archive;
 * 2. store them at the CONFIGURED archive;
 * 3. read them back FROM the configured archive and compare — store() not
 *    throwing is not proof the bytes landed intact;
 * 4. repoint the row and write the audit entry, together, in one transaction,
 *    with a compare-and-set on the OLD reference so a concurrent writer for
 *    the same row is detected rather than overwritten;
 * 5. only now, discard the local copy — and a discard failure here does not
 *    undo any of the above: the row is already correct and audited, and only
 *    the orphaned local file is left for the next run's recovery pass.
 *
 * Any earlier step failing leaves the row and the local file exactly as they
 * were, so the next run finds the same document again rather than losing it
 * between two archives.
 *
 * There is no live archive to point this at yet: `DocumentArchiveFactory`
 * refuses the only other driver name it knows, `'ventvault'`, unconditionally
 * — ventVault's `/v1` API is zero routes today (`docs/roadmap.md` F4b). This
 * command exists anyway, tested against a double bound in the container,
 * because the day that changes this is the piece that should already be
 * there and already be tested — not something written under the pressure of
 * an actual eight-year archive waiting to move.
 *
 * Dry run by default, the opposite convention from `ventpay:prune-fiscal`:
 * this command's whole job is a bulk copy of every tenant's invoice PDFs to a
 * NEW place, and finding out what that would touch costs nothing, while
 * undoing a wrong destination does not.
 */
final class VentpayArchivePendingToVaultCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:archive-pending-to-vault
        {--force : Actually move files; without it, report only and change nothing}';

    /** @var string */
    protected $description = 'Move locally pending invoice PDFs into the configured document archive.';

    public function __construct(
        private readonly CurrentActor $actors,
        private readonly AuditLog $audit,
    ) {
        parent::__construct();
    }

    public function handle(
        TenantDirectory $tenants,
        TenantContext $context,
        DocumentArchive $archive,
        DocumentArchiveFactory $factory,
    ): int {
        $driver = (string) Config::get('ventpay.invoicing.archive.driver', 'pending');

        if ($driver === 'pending') {
            // Nothing to move TO: the configured archive is the same place
            // the files already are.
            $this->error("ventpay.invoicing.archive.driver is still 'pending' — no other archive is configured to move these into.");

            return self::FAILURE;
        }

        // The known reader for what PendingVaultArchive wrote — through the
        // factory rather than importing the Infrastructure class directly,
        // exactly like every other caller of a Domain\Contracts interface.
        $pending = $factory->make('pending');

        if ($archive::class === $pending::class) {
            // The RESOLVED instance, not only the config string: a rebinding
            // or a future driver alias could still answer with the exact
            // implementation `PendingVaultArchive` is — and moving "into"
            // that would mean moving a file onto itself.
            $this->error('The configured archive resolves to the same implementation the pending archive does — nothing to move into.');

            return self::FAILURE;
        }

        $force = (bool) $this->option('force');
        $moved = 0;
        $failed = 0;
        $recovered = 0;
        $recoveryFailed = 0;

        foreach ($tenants->all() as $tenant) {
            try {
                $result = $context->runFor(
                    $tenant->id,
                    fn (): array => $this->processTenant($tenant, $archive, $pending, $driver, $force),
                );
            } catch (Throwable $e) {
                $failed++;
                Log::error('ventPay could not bind a tenant while archiving pending invoice PDFs.', [
                    'tenant_id' => $tenant->id,
                    'reason' => SafeReason::of($e),
                ]);

                continue;
            }

            [$tenantMoved, $tenantFailed, $tenantRecovered, $tenantRecoveryFailed] = $result;

            $moved += $tenantMoved;
            $failed += $tenantFailed;
            $recovered += $tenantRecovered;
            $recoveryFailed += $tenantRecoveryFailed;

            if ($tenantMoved > 0 || $tenantFailed > 0 || $tenantRecovered > 0 || $tenantRecoveryFailed > 0) {
                $this->line(sprintf(
                    '%s: %d moved, %d failed, %d orphan(s) recovered, %d recovery failure(s).',
                    $tenant->slug,
                    $tenantMoved,
                    $tenantFailed,
                    $tenantRecovered,
                    $tenantRecoveryFailed,
                ));
            }
        }

        $verb = $force ? 'moved' : 'would be moved';
        $this->info("{$moved} invoice PDF(s) {$verb}.");

        if ($recovered > 0 || $recoveryFailed > 0) {
            $recoverVerb = $force ? 'recovered' : 'would be recovered';
            $this->info("{$recovered} orphaned local copy(ies) {$recoverVerb}.");
        }

        $totalFailed = $failed + $recoveryFailed;

        if ($totalFailed > 0) {
            $this->warn("{$totalFailed} item(s) could not be processed; see the log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * One tenant, already bound. The lock is held across BOTH passes below —
     * `ventpay:prune-fiscal` takes the very same one before it discards a
     * file or repoints a `pdf_reference` for this tenant, so the two cannot
     * interleave on the same row.
     *
     * @return array{int, int, int, int} moved, failed, recovered, recovery failed
     */
    private function processTenant(
        TenantSummary $tenant,
        DocumentArchive $archive,
        DocumentArchive $pending,
        string $driver,
        bool $force,
    ): array {
        try {
            $line = FiscalRetentionLine::for($tenant->timezone !== '' ? $tenant->timezone : 'UTC');
        } catch (Throwable $e) {
            Log::warning('ventPay skipped a tenant while archiving pending invoice PDFs: unreadable time zone.', [
                'tenant_id' => $tenant->id,
            ]);

            return [0, 1, 0, 0];
        }

        $connection = DB::connection();

        FiscalArchiveLock::acquire($connection, $tenant->id);

        try {
            [$moved, $failed] = $this->moveRows($tenant->id, $archive, $pending, $driver, $line, $force);
            [$recovered, $recoveryFailed] = $this->recoverOrphans($tenant->id, $pending, $force);
        } finally {
            FiscalArchiveLock::release($connection, $tenant->id);
        }

        return [$moved, $failed, $recovered, $recoveryFailed];
    }

    /**
     * One tenant's still-pending rows. Every failure is its own row's — one
     * document's rejected upload must not stop the rest of this tenant's
     * book, exactly like `ventpay:check-fiscal` beside it.
     *
     * @return array{int, int} moved, failed
     */
    private function moveRows(
        string $tenantId,
        DocumentArchive $archive,
        DocumentArchive $pending,
        string $driver,
        Carbon $line,
        bool $force,
    ): array {
        $rows = DB::table('fiscal_documents')
            ->where('tenant_id', $tenantId)
            ->where('pdf_reference', 'like', 'ventvault-pending/%')
            // S3: never a fresh copy of a document already past its own
            // retention horizon — `ventpay:prune-fiscal` is about to remove
            // it, using the same line.
            ->where('issued_at', '>=', $line)
            ->get(['id', 'pdf_reference']);

        if (! $force) {
            return [$rows->count(), 0];
        }

        $moved = 0;
        $failed = 0;

        foreach ($rows as $row) {
            $fiscalId = (string) $row->id;
            $oldReference = (string) $row->pdf_reference;

            try {
                // Read, THEN store, THEN verify the readback, THEN repoint,
                // THEN discard — in that order. Any step failing leaves the
                // row and the local file exactly as they were.
                $pdf = $pending->retrieve($oldReference);
            } catch (Throwable $e) {
                $failed++;
                Log::warning('ventPay could not read a pending invoice PDF to move it.', [
                    'fiscal_document_id' => $fiscalId,
                    'reason' => SafeReason::of($e),
                ]);

                continue;
            }

            try {
                $newReference = $archive->store($fiscalId, $pdf);
            } catch (Throwable $e) {
                $failed++;
                Log::warning('ventPay could not store an invoice PDF at the configured archive.', [
                    'fiscal_document_id' => $fiscalId,
                    'reason' => SafeReason::of($e),
                ]);

                continue;
            }

            try {
                // store() not throwing is not proof the bytes are actually
                // there — only a read of what the configured archive itself
                // now answers with is.
                $verify = $archive->retrieve($newReference);
            } catch (Throwable $e) {
                $failed++;
                Log::error('ventPay stored an invoice PDF but could not read it back to verify it.', [
                    'fiscal_document_id' => $fiscalId,
                    'reason' => SafeReason::of($e),
                ]);

                continue;
            }

            if (! hash_equals($pdf->bytes, $verify->bytes)) {
                $failed++;
                Log::error('ventPay stored an invoice PDF, but the readback did not match what was sent.', [
                    'fiscal_document_id' => $fiscalId,
                ]);

                continue;
            }

            try {
                // The compare-and-set IS the concurrency guard: the UPDATE
                // and the audit entry commit together, or neither does.
                $affected = DB::transaction(function () use ($tenantId, $fiscalId, $oldReference, $newReference, $driver): int {
                    $updated = DB::table('fiscal_documents')
                        ->where('tenant_id', $tenantId)
                        ->where('id', $fiscalId)
                        ->where('pdf_reference', $oldReference)
                        ->update(['pdf_reference' => $newReference, 'updated_at' => Date::now()]);

                    if ($updated > 0) {
                        $this->audit->record(
                            action: 'fiscal_document.archived_to_vault',
                            resourceType: 'fiscal_document',
                            resourceId: $fiscalId,
                            actor: $this->actors->actor(),
                            changes: ['from' => $oldReference, 'to' => $newReference, 'driver' => $driver],
                        );
                    }

                    return $updated;
                });
            } catch (Throwable $e) {
                $failed++;
                Log::warning('ventPay could not repoint a fiscal document to its newly archived PDF.', [
                    'fiscal_document_id' => $fiscalId,
                    'reason' => SafeReason::of($e),
                ]);

                continue;
            }

            if ($affected === 0) {
                // Raced with another writer between the SELECT above and
                // this UPDATE — the shared FiscalArchiveLock makes this rare
                // for `ventpay:prune-fiscal`, not impossible for a second
                // run of this very command. Not ours to discard, and not a
                // failure: whichever writer actually won the row is
                // responsible for what happens to it next.
                continue;
            }

            $moved++;

            if ($newReference === $oldReference) {
                // Defensive: if the configured archive ever answered with
                // the exact reference the pending one already used, the
                // "old" and the "new" copy would be the SAME file — and
                // discarding it would delete the only copy there is.
                continue;
            }

            try {
                $pending->discard($oldReference);
            } catch (Throwable $e) {
                // The row already points at the new archive and is
                // audited — this is not a failed MOVE, only an unremoved
                // local copy, and the next run's recovery pass will find
                // it. Distinct message, ids only: not the path, not a
                // reason that might carry more than that.
                Log::warning('ventPay moved an invoice PDF to the configured archive but could not remove the local copy.', [
                    'fiscal_document_id' => $fiscalId,
                ]);
            }
        }

        return [$moved, $failed];
    }

    /**
     * Rows whose `pdf_reference` no longer names a pending file — moved by
     * an earlier run of this command, or by `ventpay:prune-fiscal` — but
     * whose DETERMINISTIC local path (`ventvault-pending/{tenant}/{id}.pdf`,
     * `PendingVaultArchive`'s own naming) still holds a file regardless: a
     * discard that failed on an earlier run, or one raced out of a CAS
     * mismatch above. Idempotent — a re-run finds nothing once the file is
     * actually gone.
     *
     * @return array{int, int} recovered, failed
     */
    private function recoverOrphans(string $tenantId, DocumentArchive $pending, bool $force): array
    {
        $rows = DB::table('fiscal_documents')
            ->where('tenant_id', $tenantId)
            ->where(fn ($query) => $query->whereNull('pdf_reference')->orWhere('pdf_reference', 'not like', 'ventvault-pending/%'))
            ->get(['id']);

        $recovered = 0;
        $failed = 0;

        foreach ($rows as $row) {
            $candidate = 'ventvault-pending/'.$tenantId.'/'.$row->id.'.pdf';

            if (! Storage::disk('local')->exists($candidate)) {
                continue;
            }

            if (! $force) {
                $recovered++;

                continue;
            }

            try {
                $pending->discard($candidate);
                $recovered++;

                Log::info('ventPay removed an orphaned local invoice PDF copy left behind by an earlier archive move.', [
                    'fiscal_document_id' => (string) $row->id,
                ]);
            } catch (Throwable $e) {
                $failed++;
                Log::warning('ventPay found an orphaned local invoice PDF copy but could not remove it.', [
                    'fiscal_document_id' => (string) $row->id,
                    'reason' => SafeReason::of($e),
                ]);
            }
        }

        return [$recovered, $failed];
    }
}

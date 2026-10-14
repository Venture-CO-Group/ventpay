<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Infrastructure\DocumentArchiveFactory;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Tenancy\TenantSummary;
use App\Support\Fiscal\FiscalArchiveLock;
use App\Support\Fiscal\FiscalRetentionEligibility;
use App\Support\Fiscal\FiscalRetentionLine;
use App\Support\Logging\SafeReason;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
 * NEVER a row `ventpay:prune-fiscal` would remove: `FiscalRetentionEligibility`
 * is the SAME predicate that command uses to decide what is past its horizon,
 * including the exception for an invoice a newer, still-in-retention
 * correction refers to. Skipping only on the invoice's OWN `issued_at` would
 * silently drop exactly that invoice out of the vault forever — prune reads
 * it together with its correction until the correction's own horizon, and
 * the vault has to keep the same promise.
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
    use ChoosesMode;

    /** @var string */
    protected $signature = 'ventpay:archive-pending-to-vault
        {--force : Actually move files; without it, report only and change nothing}
        {--mode= : test or live (default: every world this deployment serves)}';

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
        $reported = 0;

        foreach ($tenants->all() as $tenant) {
            foreach ($this->modesToSweep() as $mode) {
                try {
                    $result = $context->runFor(
                        $tenant->id,
                        fn (): array => $this->processTenant($tenant, $archive, $pending, $driver, $force),
                        $mode,
                    );
                } catch (Throwable $e) {
                    $failed++;
                    Log::error('ventPay could not process a tenant while archiving pending invoice PDFs.', [
                        'tenant_id' => $tenant->id,
                        'reason' => SafeReason::of($e),
                    ]);

                    continue;
                }

                $moved += $result['moved'];
                $failed += $result['failed'];
                $recovered += $result['recovered'];
                $recoveryFailed += $result['recoveryFailed'];
                $reported += $result['reported'];

                if ($result['moved'] > 0 || $result['failed'] > 0 || $result['recovered'] > 0 || $result['recoveryFailed'] > 0 || $result['reported'] > 0) {
                    $this->line(sprintf(
                        '%s: %d moved, %d failed, %d orphan(s) recovered, %d recovery failure(s), %d reported (not removed).',
                        $this->inMode($tenant->slug, $mode),
                        $result['moved'],
                        $result['failed'],
                        $result['recovered'],
                        $result['recoveryFailed'],
                        $result['reported'],
                    ));
                }
            }
        }

        $verb = $force ? 'moved' : 'would be moved';
        $this->info("{$moved} invoice PDF(s) {$verb}.");

        if ($recovered > 0 || $recoveryFailed > 0) {
            $recoverVerb = $force ? 'recovered' : 'would be recovered';
            $this->info("{$recovered} orphaned local copy(ies) {$recoverVerb}.");
        }

        if ($reported > 0) {
            // Informational, not a failure: a local file with no archive
            // reference yet is not necessarily an orphan — issuance may
            // simply not have written the reference back yet.
            $this->info("{$reported} local copy(ies) with no archive reference yet — reported, not removed.");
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
     * @return array{moved: int, failed: int, recovered: int, recoveryFailed: int, reported: int}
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

            return ['moved' => 0, 'failed' => 1, 'recovered' => 0, 'recoveryFailed' => 0, 'reported' => 0];
        }

        $connection = DB::connection();

        try {
            FiscalArchiveLock::acquire($connection, $tenant->id);
        } catch (Throwable $e) {
            Log::warning('ventPay could not acquire the fiscal archive lock for a tenant; it was skipped this run.', [
                'tenant_id' => $tenant->id,
                'reason' => SafeReason::of($e),
            ]);

            return ['moved' => 0, 'failed' => 1, 'recovered' => 0, 'recoveryFailed' => 0, 'reported' => 0];
        }

        try {
            $move = $this->moveRows($tenant->id, $archive, $pending, $driver, $line, $force);
            $recovery = $this->recoverOrphans($tenant->id, $pending, $force);
        } finally {
            FiscalArchiveLock::release($connection, $tenant->id);
        }

        return [
            'moved' => $move['moved'],
            'failed' => $move['failed'],
            'recovered' => $recovery['recovered'],
            'recoveryFailed' => $recovery['failed'],
            'reported' => $recovery['reported'],
        ];
    }

    /**
     * One tenant's still-pending rows. Every failure is its own row's — one
     * document's rejected upload must not stop the rest of this tenant's
     * book, exactly like `ventpay:check-fiscal` beside it.
     *
     * @return array{moved: int, failed: int}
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
            // Never a row `ventpay:prune-fiscal` would remove — the SAME
            // predicate, negated: a self-referencing NOT EXISTS is how a
            // compound AND-predicate gets its logical negation without a
            // second, hand-written copy of the `whereNotExists` exception
            // for a newer correction.
            ->whereNotExists(function ($prunable) use ($tenantId, $line): void {
                $prunable->select(DB::raw(1))
                    ->from('fiscal_documents as p')
                    ->whereColumn('p.id', 'fiscal_documents.id');

                FiscalRetentionEligibility::applyPrunable($prunable, 'p', $tenantId, $line);
            })
            ->get(['id', 'pdf_reference']);

        if (! $force) {
            return ['moved' => $rows->count(), 'failed' => 0];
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

        return ['moved' => $moved, 'failed' => $failed];
    }

    /**
     * Local files under `ventvault-pending/{tenant}/` whose OWN fiscal
     * document no longer needs them there — driven off the DIRECTORY, not off
     * every fiscal document row: a tenant's book can hold years of documents
     * that never had a local file at all, and calling exists() once per row
     * would mean one filesystem round trip per row for a question the
     * directory listing answers in one call.
     *
     * A row whose `pdf_reference` is NULL is NOT an orphan and is never
     * discarded here, only reported: issuance writes the local file and the
     * database reference in two separate steps, and a worker still running
     * the PRE-switch code can be mid-store right now — for either reason, the
     * local file may be the only copy of that document that exists anywhere.
     * `[retention]` rows DO qualify: `ventpay:prune-fiscal` already discarded
     * whatever it found under the OLD reference, so a file still on disk
     * under that id is unambiguously left over, not in progress.
     *
     * Idempotent — a re-run finds nothing once the file is actually gone.
     *
     * @return array{recovered: int, failed: int, reported: int}
     */
    private function recoverOrphans(string $tenantId, DocumentArchive $pending, bool $force): array
    {
        $directory = 'ventvault-pending/'.$tenantId;
        $disk = Storage::disk('local');

        $ids = [];

        foreach ($disk->files($directory) as $file) {
            if (str_ends_with($file, '.pdf')) {
                $ids[] = basename($file, '.pdf');
            }
        }

        $recovered = 0;
        $failed = 0;
        $reported = 0;

        if ($ids === []) {
            return ['recovered' => $recovered, 'failed' => $failed, 'reported' => $reported];
        }

        // `fiscal_documents.id` is a uuid column — a filename that is not
        // one (planted by hand, or a leftover from something else entirely)
        // would fail the query below at the DATABASE level, not just find no
        // match, and take every other file in the same directory down with
        // it. Filtered out here, it falls through to the same "no row for
        // this id" branch a genuinely deleted row would.
        $uuids = array_values(array_filter($ids, fn (string $id): bool => Str::isUuid($id)));

        /** @var array<string, string|null> $referenceById */
        $referenceById = $uuids === [] ? [] : DB::table('fiscal_documents')
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $uuids)
            ->pluck('pdf_reference', 'id')
            ->all();

        foreach ($ids as $id) {
            // A row this id does not even belong to (the file outlived its
            // row somehow, or the filename was never a valid id) is treated
            // exactly like a NULL reference: reported, never guessed at.
            $reference = $referenceById[$id] ?? null;

            if ($reference !== null && str_starts_with($reference, 'ventvault-pending/')) {
                // Still legitimately pending — this is not an orphan, it is
                // simply a document `ventpay:archive-pending-to-vault` has
                // not reached yet this run (moveRows() above already tried,
                // and either moved it or logged why not).
                continue;
            }

            $candidate = $directory.'/'.$id.'.pdf';

            if ($reference === null) {
                $reported++;
                Log::warning('ventPay found a local invoice PDF copy for a fiscal document with no archive reference yet — not removing it.', [
                    'fiscal_document_id' => $id,
                ]);

                continue;
            }

            if (! $force) {
                $recovered++;

                continue;
            }

            try {
                // The audit first, in the same transaction as the discard: a
                // discard that fails rolls its audit back, and an audit that
                // fails leaves the file for the next run — never a copy gone
                // without its record, which nothing could put back later.
                DB::transaction(function () use ($pending, $candidate, $id): void {
                    $this->audit->record(
                        action: 'fiscal_document.local_copy_discarded',
                        resourceType: 'fiscal_document',
                        resourceId: $id,
                        actor: $this->actors->actor(),
                        changes: ['reason' => 'orphan_after_move'],
                    );

                    $pending->discard($candidate);
                });

                $recovered++;

                Log::info('ventPay removed an orphaned local invoice PDF copy left behind by an earlier archive move.', [
                    'fiscal_document_id' => $id,
                ]);
            } catch (Throwable $e) {
                $failed++;
                Log::warning('ventPay found an orphaned local invoice PDF copy but could not remove it.', [
                    'fiscal_document_id' => $id,
                    'reason' => SafeReason::of($e),
                ]);
            }
        }

        return ['recovered' => $recovered, 'failed' => $failed, 'reported' => $reported];
    }
}

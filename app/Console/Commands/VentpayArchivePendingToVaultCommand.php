<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Infrastructure\PendingVaultArchive;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Support\Logging\SafeReason;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Moving what `PendingVaultArchive` wrote, once a later archive exists (M6.6e).
 *
 * `PendingVaultArchive` never migrates itself — it only ever writes and reads
 * its own prefix. This command is the other half: once
 * `ventpay.invoicing.archive.driver` names something other than `'pending'`,
 * it walks every tenant's `fiscal_documents` rows still pointing at a
 * `ventvault-pending/…` reference, reads the bytes back, stores them at the
 * CONFIGURED archive, repoints the row, and only then discards the local
 * copy — in that order, so a failure at any step leaves the local file where
 * it was and the row pointing at it, for the next run to find again.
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
        PendingVaultArchive $pending,
    ): int {
        $driver = (string) Config::get('ventpay.invoicing.archive.driver', 'pending');

        if ($driver === 'pending') {
            // Nothing to move TO: the configured archive is the same place
            // the files already are.
            $this->error("ventpay.invoicing.archive.driver is still 'pending' — no other archive is configured to move these into.");

            return self::FAILURE;
        }

        $force = (bool) $this->option('force');
        $moved = 0;
        $failed = 0;

        foreach ($tenants->all() as $tenant) {
            try {
                [$tenantMoved, $tenantFailed] = $context->runFor(
                    $tenant->id,
                    fn (): array => $this->processTenant($tenant->id, $archive, $pending, $force),
                );
            } catch (Throwable $e) {
                $failed++;
                Log::error('ventPay could not bind a tenant while archiving pending invoice PDFs.', [
                    'tenant_id' => $tenant->id,
                    'reason' => SafeReason::of($e),
                ]);

                continue;
            }

            $moved += $tenantMoved;
            $failed += $tenantFailed;

            if ($tenantMoved > 0 || $tenantFailed > 0) {
                $this->line(sprintf('%s: %d moved, %d failed.', $tenant->slug, $tenantMoved, $tenantFailed));
            }
        }

        $verb = $force ? 'moved' : 'would be moved';
        $this->info("{$moved} invoice PDF(s) {$verb}.");

        if ($failed > 0) {
            $this->warn("{$failed} document(s) could not be moved; see the log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * One tenant, already bound. Every failure is its own row's — one
     * document's rejected upload must not stop the rest of this tenant's
     * book, exactly like `ventpay:check-fiscal` beside it.
     *
     * @return array{int, int} moved, failed
     */
    private function processTenant(string $tenantId, DocumentArchive $archive, PendingVaultArchive $pending, bool $force): array
    {
        $rows = DB::table('fiscal_documents')
            ->where('tenant_id', $tenantId)
            ->where('pdf_reference', 'like', 'ventvault-pending/%')
            ->get(['id', 'pdf_reference']);

        if (! $force) {
            return [$rows->count(), 0];
        }

        $moved = 0;
        $failed = 0;

        foreach ($rows as $row) {
            $oldReference = (string) $row->pdf_reference;

            try {
                // Read, THEN store, THEN repoint, THEN discard — in that
                // order. Any step failing leaves the row and the local file
                // exactly as they were, so the next run finds the same
                // document again rather than losing it between two archives.
                $pdf = $pending->retrieve($oldReference);
                $newReference = $archive->store((string) $row->id, $pdf);

                DB::table('fiscal_documents')->where('tenant_id', $tenantId)->where('id', $row->id)->update([
                    'pdf_reference' => $newReference,
                    'updated_at' => Date::now(),
                ]);

                $pending->discard($oldReference);

                $this->audit->record(
                    action: 'fiscal_document.archived_to_vault',
                    resourceType: 'fiscal_document',
                    resourceId: (string) $row->id,
                    actor: $this->actors->actor(),
                    changes: [],
                );

                $moved++;
            } catch (Throwable $e) {
                $failed++;

                Log::warning('ventPay could not move a pending invoice PDF to the configured archive.', [
                    'fiscal_document_id' => (string) $row->id,
                    'reason' => SafeReason::of($e),
                ]);
            }
        }

        return [$moved, $failed];
    }
}

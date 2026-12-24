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
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The end of a merchant fiscal document's life (v1.36.0, BACKLOG V7b-utó
 * "megőrzés lejárta", HUMAN-QUEUE #152; owner decision: ten years).
 *
 * `retain_until` is stamped when a document issues (issuing day + the
 * `merchant_fiscal_years`). Once it has passed, the document's PERSONAL data
 * goes — the guest's `buyer` snapshot and the archived PDF, which names them —
 * and the non-personal skeleton stays (number, kind, state, figures, rate), the
 * PDF reference marked `[retention]` so nothing archives it again: the same
 * shape the platform's `ventpay:prune-fiscal` leaves of `fiscal_documents`.
 * Not while a NEWER document that is still kept builds on it (a correction or
 * storno via `parent_document_id`, a final invoice via `advance_document_id`):
 * those are read together, and an open one still issues from its parent.
 *
 * A document that never issued (`failed`, `abandoned`) has no `retain_until`,
 * yet carries the buyer snapshot written when it was prepared. Conservatively,
 * the same ten years — counted from its creation — bound it: past that, the
 * snapshot is nulled too (HUMAN-QUEUE #155, BACKLOG V7b-utó (6): the legal
 * reading is open; ten years is the longer, safe side). Only `pending` keeps a
 * snapshot without bound, since it is still being issued.
 *
 * The guest's billing details (`merchant_fiscal_buyers`) go when they have not
 * been given for the same ten years AND none of that guest's documents with
 * the merchant still needs them (pending, failed inside the bound, issued
 * inside retention, or younger).
 *
 * The owner connection: the application role has no DELETE on the documents
 * (and may not null a kept snapshot — the freeze trigger refuses it). It does
 * have DELETE on `merchant_fiscal_buyers` (forgetting a guest, GDPR art. 17),
 * but a retention sweep across every tenant is maintenance, not a request, and
 * belongs on the connection that leaves a `maintenance_runs` trail. Per tenant,
 * with the tenant's session variable: in production the owner is NOT a
 * superuser and FORCE row level security binds it too — unbound, it would see
 * no row and report "nothing to do" forever. Every query also names the tenant
 * and the world, for the dev/CI owner that does bypass the policy.
 *
 * A dry run unless `--force`; bounded batches; the trail holds counts only.
 */
final class VentpayPruneMerchantFiscalCommand extends Command
{
    private const COMMAND = 'ventpay:prune-merchant-fiscal';

    /** @var string */
    protected $signature = 'ventpay:prune-merchant-fiscal
        {--force : Purge (without it: a dry run that only counts)}
        {--batch=200 : Rows per batch}
        {--connection=pgsql_owner : The owner connection to run as}';

    /** @var string */
    protected $description = 'Forget the buyer and the PDF of merchant fiscal documents past their retention date (dry run unless --force).';

    public function __construct(
        private readonly CurrentActor $actors,
        private readonly MaintenanceLog $maintenance,
        private readonly AuditLog $audit,
    ) {
        parent::__construct();
    }

    public function handle(DatabaseManager $database, TenantContext $context): int
    {
        $force = $this->option('force') === true;
        $batch = min(5000, max(1, (int) $this->option('batch')));
        /** @var string $connectionName */
        $connectionName = $this->option('connection') ?: 'pgsql_owner';
        $owner = $database->connection($connectionName);

        // The database's day, not PHP's: the freeze trigger lets a snapshot go only when
        // `retain_until < current_date`, and the two must not disagree around midnight.
        $today = (string) $owner->scalar('select current_date::text');
        // The guest's details: untouched for as long as a document is kept.
        $horizon = Date::now()->subYears(max(1, (int) Config::get('ventpay.retention.merchant_fiscal_years', 10)));
        $variable = (string) Config::get('ventpay.tenancy.session_variable');

        $totals = ['documents' => 0, 'pdfs' => 0, 'snapshots' => 0, 'buyers' => 0, 'failed' => 0];

        try {
            foreach ($owner->table('tenants')->orderBy('id')->pluck('id') as $tenant) {
                $tenantId = (string) $tenant;
                // The tenant's own rows, under FORCE RLS as under a superuser owner.
                $owner->statement('select set_config(?, ?, false)', [$variable, $tenantId]);

                $counts = $force
                    ? $this->purgeTenant($owner, $connectionName, $context, $tenantId, $today, $horizon, $batch)
                    : $this->countTenant($owner, $tenantId, $today, $horizon);

                foreach ($counts as $key => $value) {
                    $totals[$key] += $value;
                }
            }
        } finally {
            // A reused owner connection must not run its next job inside the last tenant.
            $owner->statement('select set_config(?, ?, false)', [$variable, '']);
        }

        $summary = "{$totals['documents']} document(s) ({$totals['pdfs']} PDF(s)), {$totals['snapshots']} unissued snapshot(s) and {$totals['buyers']} buyer record(s)";

        if (! $force) {
            $this->info("Dry run — nothing changed. Past retention (before {$today}): {$summary} would be purged. Run with --force to purge.");

            return self::SUCCESS;
        }

        $this->info("Past retention (before {$today}): {$summary} purged.");

        if ($totals['failed'] > 0) {
            $this->warn("{$totals['failed']} item(s) could not be purged; see the log. They stay for the next run.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @return array{documents: int, pdfs: int, snapshots: int, buyers: int, failed: int}
     */
    private function countTenant(ConnectionInterface $owner, string $tenantId, string $today, Carbon $horizon): array
    {
        $counts = ['documents' => 0, 'pdfs' => 0, 'snapshots' => 0, 'buyers' => 0, 'failed' => 0];

        foreach ([false, true] as $live) {
            $counts['documents'] += $this->expired($owner, $tenantId, $live, $today, $horizon)->count();
            $counts['snapshots'] += $this->unissuedSnapshots($owner, $tenantId, $live, $horizon)->count();
            $counts['pdfs'] += $this->expired($owner, $tenantId, $live, $today, $horizon)
                ->whereNotNull('d.pdf_reference')->where('d.pdf_reference', '!=', FiscalRetentionEligibility::RETENTION_MARKER)->count();
            $counts['buyers'] += $this->staleBuyers($owner, $tenantId, $live, $today, $horizon)->count();
        }

        return $counts;
    }

    /**
     * @return array{documents: int, pdfs: int, snapshots: int, buyers: int, failed: int}
     */
    private function purgeTenant(
        ConnectionInterface $owner,
        string $connectionName,
        TenantContext $context,
        string $tenantId,
        string $today,
        Carbon $horizon,
        int $batch,
    ): array {
        $counts = ['documents' => 0, 'pdfs' => 0, 'snapshots' => 0, 'buyers' => 0, 'failed' => 0];

        // The same lock `ventpay:prune-fiscal` and `ventpay:archive-pending-to-vault` take before
        // touching a tenant's PDF references: the day the transfer learns the merchant documents
        // (BACKLOG V7b-utó (4)), a row it is mid-move on must not be discarded here.
        try {
            FiscalArchiveLock::acquire($owner, $tenantId);
        } catch (Throwable $e) {
            Log::warning('ventPay could not acquire the fiscal archive lock for a tenant; its merchant documents were skipped this run.', [
                'tenant_id' => $tenantId,
                'exception' => $e::class,
            ]);

            return ['documents' => 0, 'pdfs' => 0, 'snapshots' => 0, 'buyers' => 0, 'failed' => 1];
        }

        try {
            foreach ([false, true] as $live) {
                $mode = Mode::fromLivemode($live);
                [$documents, $pdfs, $failed] = $this->purgeDocuments($owner, $context, $tenantId, $live, $mode, $today, $horizon, $batch);
                $snapshots = $this->purgeUnissuedSnapshots($owner, $connectionName, $tenantId, $live, $horizon, $batch);
                $buyers = $this->purgeBuyers($owner, $connectionName, $tenantId, $live, $today, $horizon, $batch);

                if ($documents > 0) {
                    $this->trail($connectionName, 'merchant_fiscal_documents', $documents, $tenantId, $live);
                }

                if ($pdfs > 0) {
                    $this->trail($connectionName, 'merchant_invoice_pdfs', $pdfs, $tenantId, $live);
                }

                if ($documents + $snapshots + $buyers + $failed > 0) {
                    // In the tenant's own audit, in the world the rows belong to — counts only:
                    // no document id, no guest.
                    $context->runFor($tenantId, fn () => $this->audit->record(
                        action: 'merchant_fiscal_document.retention_purged',
                        resourceType: 'tenant',
                        resourceId: $tenantId,
                        actor: $this->actors->actor(),
                        changes: ['documents' => $documents, 'pdfs' => $pdfs, 'snapshots' => $snapshots, 'buyers' => $buyers, 'failed' => $failed, 'retained_until_before' => $today],
                    ), $mode);
                }

                $counts['documents'] += $documents;
                $counts['pdfs'] += $pdfs;
                $counts['snapshots'] += $snapshots;
                $counts['buyers'] += $buyers;
                $counts['failed'] += $failed;
            }
        } finally {
            FiscalArchiveLock::release($owner, $tenantId);
        }

        return $counts;
    }

    /**
     * Keyset batches by id: a row that fails stays as it was and is not read again this run.
     *
     * @return array{int, int, int} documents, PDFs, failures
     */
    private function purgeDocuments(ConnectionInterface $owner, TenantContext $context, string $tenantId, bool $live, Mode $mode, string $today, Carbon $horizon, int $batch): array
    {
        $documents = 0;
        $pdfs = 0;
        $failed = 0;
        $after = null;

        do {
            $rows = $this->expired($owner, $tenantId, $live, $today, $horizon)
                ->when($after !== null, fn (Builder $q) => $q->where('d.id', '>', $after))
                ->orderBy('d.id')
                ->limit($batch)
                ->get(['d.id', 'd.pdf_reference']);

            foreach ($rows as $row) {
                $after = (string) $row->id;
                $reference = $row->pdf_reference === null ? null : (string) $row->pdf_reference;
                $hasFile = $reference !== null && $reference !== FiscalRetentionEligibility::RETENTION_MARKER;

                try {
                    if ($hasFile) {
                        // Which archive owns the reference — the pending one for its own shape,
                        // whatever is configured now (the reasoning is `ventpay:prune-fiscal`'s).
                        // Under the tenant: the path check lives there. It throws when the file stays.
                        $archive = str_starts_with($reference, 'ventvault-pending/')
                            ? app(DocumentArchiveFactory::class)->make('pending')
                            : app(DocumentArchive::class);
                        $context->runFor($tenantId, fn () => $archive->discard($reference), $mode);
                    }

                    // The file first, then the row: a file that stayed keeps its row as it was.
                    $documents += $owner->table('merchant_fiscal_documents')
                        ->where('tenant_id', $tenantId)->where('livemode', $live)->where('id', $row->id)
                        ->update(['buyer' => null, 'pdf_reference' => FiscalRetentionEligibility::RETENTION_MARKER, 'updated_at' => Date::now()]);
                    $pdfs += $hasFile ? 1 : 0;
                } catch (Throwable $e) {
                    $failed++;
                    // The id and the class: a database message may quote the row.
                    Log::warning('ventPay could not purge a merchant fiscal document past its retention.', [
                        'merchant_fiscal_document_id' => (string) $row->id,
                        'exception' => $e::class,
                    ]);
                }
            }
        } while ($rows->count() === $batch);

        return [$documents, $pdfs, $failed];
    }

    /**
     * Never-issued documents past the bound lose their buyer snapshot — bounded updates, each in
     * one transaction with the record of it.
     */
    private function purgeUnissuedSnapshots(ConnectionInterface $owner, string $connectionName, string $tenantId, bool $live, Carbon $horizon, int $batch): int
    {
        $cleared = 0;

        do {
            $updated = (int) $owner->transaction(function () use ($owner, $connectionName, $tenantId, $live, $horizon, $batch): int {
                $ids = $this->unissuedSnapshots($owner, $tenantId, $live, $horizon)->orderBy('d.id')->limit($batch)->pluck('d.id')->all();

                if ($ids === []) {
                    return 0;
                }

                $updated = $owner->table('merchant_fiscal_documents')->where('tenant_id', $tenantId)->where('livemode', $live)
                    ->whereIn('state', ['failed', 'abandoned'])->whereIn('id', $ids)
                    ->update(['buyer' => null, 'updated_at' => Date::now()]);

                if ($updated > 0) {
                    $this->trail($connectionName, 'merchant_fiscal_unissued_snapshots', $updated, $tenantId, $live);
                }

                return $updated;
            });

            $cleared += $updated;
        } while ($updated === $batch);

        return $cleared;
    }

    /**
     * Bounded deletes, each in one transaction with the record of its going.
     */
    private function purgeBuyers(ConnectionInterface $owner, string $connectionName, string $tenantId, bool $live, string $today, Carbon $horizon, int $batch): int
    {
        $removed = 0;

        do {
            $deleted = (int) $owner->transaction(function () use ($owner, $connectionName, $tenantId, $live, $today, $horizon, $batch): int {
                $ids = $this->staleBuyers($owner, $tenantId, $live, $today, $horizon)->orderBy('b.id')->limit($batch)->pluck('b.id')->all();

                if ($ids === []) {
                    return 0;
                }

                $deleted = $owner->table('merchant_fiscal_buyers')->where('tenant_id', $tenantId)->where('livemode', $live)->whereIn('id', $ids)->delete();

                if ($deleted > 0) {
                    $this->trail($connectionName, 'merchant_fiscal_buyers', $deleted, $tenantId, $live);
                }

                return $deleted;
            });

            $removed += $deleted;
        } while ($deleted === $batch);

        return $removed;
    }

    /**
     * Issued documents past `retain_until` whose buyer or PDF is still there, and that no newer,
     * still-kept document builds on.
     */
    private function expired(ConnectionInterface $owner, string $tenantId, bool $live, string $today, Carbon $horizon): Builder
    {
        return $owner->table('merchant_fiscal_documents as d')
            ->where('d.tenant_id', $tenantId)
            ->where('d.livemode', $live)
            ->where('d.state', 'issued')
            ->whereNotNull('d.retain_until')
            ->where('d.retain_until', '<', $today)
            ->where(fn (Builder $q) => $q->whereNotNull('d.buyer')
                ->orWhereNull('d.pdf_reference')
                ->orWhere('d.pdf_reference', '!=', FiscalRetentionEligibility::RETENTION_MARKER))
            ->whereNotExists(fn (Builder $newer) => $newer
                ->from('merchant_fiscal_documents as c')
                ->where('c.tenant_id', $tenantId)
                ->where('c.livemode', $live)
                ->where(fn (Builder $ref) => $ref->whereColumn('c.parent_document_id', 'd.id')->orWhereColumn('c.advance_document_id', 'd.id'))
                // Still to issue (it reads its parent's buyer) — pending, or failed inside the bound — or
                // issued and still kept.
                ->where(fn (Builder $needs) => $needs->where('c.state', 'pending')
                    ->orWhere(fn (Builder $failed) => $failed->where('c.state', 'failed')->where('c.created_at', '>=', $horizon))
                    ->orWhere('c.retain_until', '>=', $today)));
    }

    /**
     * Documents that never issued (terminal: failed, abandoned), created before the bound, still
     * carrying a buyer snapshot.
     */
    private function unissuedSnapshots(ConnectionInterface $owner, string $tenantId, bool $live, Carbon $horizon): Builder
    {
        return $owner->table('merchant_fiscal_documents as d')
            ->where('d.tenant_id', $tenantId)
            ->where('d.livemode', $live)
            ->whereIn('d.state', ['failed', 'abandoned'])
            ->whereNotNull('d.buyer')
            ->where('d.created_at', '<', $horizon);
    }

    /**
     * A guest's details not given again for the retention period, that none of their documents
     * with the merchant still needs.
     */
    private function staleBuyers(ConnectionInterface $owner, string $tenantId, bool $live, string $today, Carbon $horizon): Builder
    {
        return $owner->table('merchant_fiscal_buyers as b')
            ->where('b.tenant_id', $tenantId)
            ->where('b.livemode', $live)
            ->where('b.updated_at', '<', $horizon)
            ->whereNotExists(fn (Builder $needed) => $needed
                ->from('merchant_fiscal_documents as d')
                ->where('d.tenant_id', $tenantId)
                ->where('d.livemode', $live)
                ->whereColumn('d.merchant_id', 'b.merchant_id')
                ->whereColumn('d.customer_id', 'b.customer_id')
                // A failed document older than the bound no longer pins them (its own snapshot goes too).
                ->where(fn (Builder $needs) => $needs
                    ->where('d.state', 'pending')
                    ->orWhere(fn (Builder $kept) => $kept->where('d.state', 'issued')->where('d.retain_until', '>=', $today))
                    ->orWhere('d.created_at', '>=', $horizon)));
    }

    private function trail(string $connectionName, string $target, int $affected, string $tenantId, bool $live): void
    {
        $this->maintenance->record(
            connection: $connectionName,
            command: self::COMMAND,
            target: $target,
            affected: $affected,
            actor: $this->actors->actor(),
            options: ['tenant_id' => $tenantId, 'livemode' => $live],
            cutoff: Date::now()->startOfDay(),
        );
    }
}

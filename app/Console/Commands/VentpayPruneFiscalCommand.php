<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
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
 * The count starts at the end of the fiscal year (Számv. tv. 169. §): what
 * belongs to year Y may go from 1 January of Y + fiscal_years + 1. So on
 * 27 September 2026 the line is 1 January 2018.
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

    private const RETENTION = '[retention]';

    /** @var string */
    protected $signature = 'ventpay:prune-fiscal
        {--force : Do not ask for confirmation}
        {--dry-run : Report what would go and remove nothing}
        {--connection=pgsql_owner : The owner connection to run as}';

    /** @var string */
    protected $description = 'Remove audit rows and archived invoice PDFs past the fiscal retention horizon.';

    public function handle(DatabaseManager $database, TenantContext $context, DocumentArchive $archive): int
    {
        $years = (int) Config::get('ventpay.retention.fiscal_years');

        if ($years < self::MINIMUM_YEARS) {
            // The law's floor, not a preference: a shorter setting would
            // delete records a tax audit is entitled to see.
            $this->error("ventpay.retention.fiscal_years is {$years}; accounting records are kept for at least ".self::MINIMUM_YEARS.' years.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $boundary = Date::now()->startOfYear()->subYears($years)->toDateString();

        if (! $dryRun && $this->option('force') !== true
            && ! $this->confirm("Remove audit rows and invoice PDFs from before {$boundary} (each tenant's own calendar)?", false)) {
            return self::FAILURE;
        }

        $name = $this->option('connection');
        $owner = $database->connection(is_string($name) && $name !== '' ? $name : 'pgsql_owner');
        $variable = (string) Config::get('ventpay.tenancy.session_variable');

        $audit = 0;
        $pdfs = 0;
        $failed = 0;

        foreach ($owner->table('tenants')->orderBy('id')->get(['id', 'timezone']) as $tenant) {
            $tenantId = (string) $tenant->id;

            // The tenant's New Year, not UTC's: a Budapest document from 00:30
            // on 1 January is still 31 December in UTC, and a UTC line would
            // take it a whole year early.
            $line = Date::now()->setTimezone((string) ($tenant->timezone ?: 'UTC'))->startOfYear()->subYears($years)->utc();

            $owner->statement('select set_config(?, ?, false)', [$variable, $tenantId]);

            // The tenant named in the query too, not only in the session
            // variable: an owner that is a superuser (dev, CI — and nothing in
            // the repository says production is not) bypasses row level
            // security, and the first tenant's pass would reach every tenant.
            $oldAudit = $owner->table('audit_logs')->where('tenant_id', $tenantId)->where('created_at', '<', $line);
            $oldPdfs = $owner->table('fiscal_documents')
                ->where('tenant_id', $tenantId)
                ->where('issued_at', '<', $line)
                ->whereNotNull('pdf_reference')
                ->where('pdf_reference', '!=', self::RETENTION)
                ->get(['id', 'pdf_reference']);

            if ($dryRun) {
                $audit += $oldAudit->count();
                $pdfs += $oldPdfs->count();

                continue;
            }

            foreach ($oldPdfs as $document) {
                try {
                    // The file through the archive, under the tenant: the path
                    // check lives there, not here.
                    $context->runFor($tenantId, fn () => $archive->discard((string) $document->pdf_reference));

                    $owner->table('fiscal_documents')->where('tenant_id', $tenantId)->where('id', $document->id)->update([
                        'pdf_reference' => self::RETENTION,
                        'updated_at' => Date::now(),
                    ]);

                    $pdfs++;
                } catch (Throwable $e) {
                    $failed++;

                    Log::warning('ventPay could not remove an archived invoice past its retention.', [
                        'fiscal_document_id' => (string) $document->id,
                        'exception' => $e::class,
                    ]);
                }
            }

            $audit += $oldAudit->delete();
        }

        $owner->statement('select set_config(?, ?, false)', [$variable, '']);

        $verb = $dryRun ? 'would be removed' : 'removed';
        $this->info("Before {$boundary} (each tenant's calendar): {$audit} audit row(s) and {$pdfs} invoice PDF(s) {$verb}.");

        if ($failed > 0) {
            $this->warn("{$failed} PDF(s) could not be removed; see the log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}

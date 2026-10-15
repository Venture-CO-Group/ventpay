<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Platform\Domain\Tenancy\Mode;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * The monthly ledger export for the eight-year retention (owner decision
 * 2026-10-12, HUMAN-QUEUE #114; Szt. 169. §).
 *
 * One CSV per month: every journal line of every tenant whose entry occurred
 * in that month (Europe/Budapest calendar), integer minor units, the chart of
 * accounts' codes, plus a SHA-256 file beside it. Encryption, upload and the
 * eight-year Object Lock are the box's job (venture-infra export-ledger.sh):
 * this command only writes files it never overwrites.
 *
 * And a second one beside it (#114 (c), owner decision 2026-10-15: everything
 * is kept eight years): the billing documents finalised in the month, one row
 * per line with the head repeated, and the credit notes raised in the month —
 * the documents the journal lines were booked from, as they stand at export.
 *
 * On the owner connection, read-only, tenant by tenant: the journal and
 * billing tables FORCE row level security, which binds the owner too.
 */
final class VentpayExportLedgerCommand extends Command
{
    private const COLUMNS = [
        'tenant_slug', 'entry_sequence', 'entry_id', 'occurred_at', 'description', 'line_number',
        'account_code', 'debit_minor', 'credit_minor', 'currency', 'huf_amount_minor',
        'reverses_entry_id', 'manual', 'created_by', 'approved_by',
    ];

    private const DOCUMENT_COLUMNS = [
        'record', 'tenant_slug', 'document_id', 'customer_id', 'subscription_id', 'source', 'status', 'currency',
        'period_start', 'period_end', 'subtotal_minor', 'discount_minor', 'tax_minor', 'total_minor',
        'credited_total_minor', 'credited_tax_minor', 'paid_minor', 'finalized_at', 'paid_at', 'voided_at',
        'written_off_at', 'vat_reversed_at', 'line_number', 'line_kind', 'line_quantity', 'line_unit_amount_minor',
        'line_amount_minor', 'line_tax_minor', 'line_tax_rate_id', 'credit_id', 'credit_amount_minor',
        'credit_tax_minor', 'credit_receivable_relief_minor', 'credit_refund_due_minor', 'credited_at',
    ];

    /** @var string */
    protected $signature = 'ventpay:export-ledger
        {--month= : YYYY-MM; defaults to the previous month}
        {--dir= : Where to write (defaults to storage/app/private/ledger-export)}
        {--connection=pgsql_owner : The owner connection to run as}
        {--mode=live : live (the default) or test — one world per file (ADR 0004 §8)}';

    /** @var string */
    protected $description = 'Export one month of the ledger and its billing documents (every tenant) to CSV + SHA-256, for long-term retention';

    public function handle(DatabaseManager $database): int
    {
        $zone = 'Europe/Budapest';
        $month = $this->option('month');

        if ($month === null) {
            $start = Carbon::now($zone)->startOfMonth()->subMonth();
        } elseif (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1) {
            $start = Carbon::createFromFormat('Y-m-d H:i:s', $month.'-01 00:00:00', $zone);
        } else {
            $this->components->error('--month must be YYYY-MM.');

            return self::FAILURE;
        }

        $mode = Mode::tryFrom((string) $this->option('mode'));

        if ($mode === null) {
            $this->components->error("--mode must be 'live' or 'test'.");

            return self::FAILURE;
        }

        $end = $start->copy()->addMonth();
        // The test world says so in the file name; the live one keeps the
        // name an export has always had, so nothing downstream changes.
        $label = ($mode->isLive() ? '' : 'test-').$start->format('Y-m');
        $dir = is_string($this->option('dir')) && $this->option('dir') !== '' ? $this->option('dir') : storage_path('app/private/ledger-export');
        $ledgerFile = "{$dir}/ventpay-ledger-{$label}.csv";
        $documentsFile = "{$dir}/ventpay-documents-{$label}.csv";

        foreach ([$ledgerFile, $documentsFile] as $file) {
            if (file_exists($file)) {
                $this->components->error("{$file} exists; an export is never overwritten.");

                return self::FAILURE;
            }
        }

        if (! is_dir($dir) && ! mkdir($dir, 0o700, true) && ! is_dir($dir)) {
            $this->components->error("Cannot create {$dir}.");

            return self::FAILURE;
        }

        /** @var string $connectionName */
        $connectionName = $this->option('connection');
        $owner = $database->connection($connectionName);
        $from = $start->copy()->utc();
        $until = $end->copy()->utc();
        $live = $mode->isLive();

        // Both written in full before either is put in place: a failure in the
        // second must not leave the first behind, or the rerun stops on
        // "exists; never overwritten" with half a month in the retention dir.
        try {
            $lines = $this->write($owner, $ledgerFile, self::COLUMNS, fn (object $tenant, $out): int => $this->ledgerRows($owner, $tenant, $live, $from, $until, $out));
            $documents = $this->write($owner, $documentsFile, self::DOCUMENT_COLUMNS, fn (object $tenant, $out): int => $this->documentRows($owner, $tenant, $live, $from, $until, $out));
        } catch (Throwable $e) {
            @unlink($ledgerFile.'.partial');
            @unlink($documentsFile.'.partial');

            throw $e;
        }

        if ($lines === null || $documents === null) {
            @unlink($ledgerFile.'.partial');
            @unlink($documentsFile.'.partial');

            return self::FAILURE;
        }

        $this->place($ledgerFile);
        $this->place($documentsFile);

        $this->components->info("{$label}: {$lines} journal line(s) → {$ledgerFile}");
        $this->components->info("{$label}: {$documents} document row(s) → {$documentsFile}");

        return self::SUCCESS;
    }

    /**
     * One file, tenant by tenant, written to `.partial` — or nothing, and
     * null. `place()` puts it where it belongs, once every file is written.
     *
     * @param  list<string>  $columns
     * @param  Closure(object, resource): int  $rows
     */
    private function write(Connection $owner, string $file, array $columns, Closure $rows): ?int
    {
        $variable = (string) Config::get('ventpay.tenancy.session_variable');
        $partial = $file.'.partial';
        $out = fopen($partial, 'wb');

        if ($out === false) {
            $this->components->error("Cannot write {$partial}.");

            return null;
        }

        $count = 0;

        try {
            fputcsv($out, $columns, escape: '');

            foreach ($owner->table('tenants')->orderBy('slug')->get(['id', 'slug']) as $tenant) {
                $owner->statement('select set_config(?, ?, false)', [$variable, (string) $tenant->id]);
                $count += $rows($tenant, $out);
            }
        } finally {
            fclose($out);
            $owner->statement('select set_config(?, ?, false)', [$variable, '']);
        }

        return $count;
    }

    private function place(string $file): void
    {
        rename($file.'.partial', $file);
        chmod($file, 0o600);
        file_put_contents($file.'.sha256', hash_file('sha256', $file).'  '.basename($file)."\n");
        chmod($file.'.sha256', 0o600);
    }

    /**
     * @param  resource  $out
     */
    private function ledgerRows(Connection $owner, object $tenant, bool $live, Carbon $from, Carbon $until, $out): int
    {
        $count = 0;

        $rows = $owner->table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.tenant_id', (string) $tenant->id)
            // The owner reads both worlds; the file holds one.
            ->where('e.livemode', $live)
            ->where('e.occurred_at', '>=', $from)
            ->where('e.occurred_at', '<', $until)
            ->orderBy('e.sequence')
            ->orderBy('l.line_number')
            ->select([
                'e.sequence', 'e.id as entry_id', 'e.occurred_at', 'e.description', 'l.line_number',
                'l.account_code', 'l.debit_minor', 'l.credit_minor', 'l.currency', 'l.huf_amount_minor',
                'e.reverses_entry_id', 'e.manual', 'e.created_by', 'e.approved_by',
            ])
            ->cursor();

        foreach ($rows as $row) {
            fputcsv($out, [
                (string) $tenant->slug, (int) $row->sequence, (string) $row->entry_id,
                $this->moment($row->occurred_at),
                (string) $row->description, (int) $row->line_number, (string) $row->account_code,
                (int) $row->debit_minor, (int) $row->credit_minor, (string) $row->currency,
                (int) $row->huf_amount_minor, (string) ($row->reverses_entry_id ?? ''),
                $row->manual ? '1' : '0', (string) $row->created_by, (string) ($row->approved_by ?? ''),
            ], escape: '');
            $count++;
        }

        return $count;
    }

    /**
     * The documents finalised in the month, a row per line, then the credit
     * notes raised in it. Amounts in integer minor units, moments in UTC.
     *
     * @param  resource  $out
     */
    private function documentRows(Connection $owner, object $tenant, bool $live, Carbon $from, Carbon $until, $out): int
    {
        $count = 0;
        $blankLine = array_fill(0, 7, '');
        $blankCredit = array_fill(0, 6, '');

        $lines = $owner->table('billing_documents as d')
            ->join('billing_document_lines as l', 'l.billing_document_id', '=', 'd.id')
            ->where('d.tenant_id', (string) $tenant->id)
            ->where('d.livemode', $live)
            ->where('d.finalized_at', '>=', $from)
            ->where('d.finalized_at', '<', $until)
            ->orderBy('d.finalized_at')
            ->orderBy('d.id')
            ->orderBy('l.line_number')
            ->select([
                'd.*', 'l.line_number', 'l.kind as line_kind', 'l.quantity as line_quantity',
                'l.unit_amount_minor as line_unit_amount_minor', 'l.amount_minor as line_amount_minor',
                'l.tax_amount_minor as line_tax_minor', 'l.tax_rate_id as line_tax_rate_id',
            ])
            ->cursor();

        foreach ($lines as $row) {
            fputcsv($out, [
                'document_line', ...$this->head($tenant, $row),
                (int) $row->line_number, (string) $row->line_kind, (int) $row->line_quantity,
                (int) $row->line_unit_amount_minor, (int) $row->line_amount_minor, (int) $row->line_tax_minor,
                (string) ($row->line_tax_rate_id ?? ''),
                ...$blankCredit,
            ], escape: '');
            $count++;
        }

        $credits = $owner->table('billing_document_credits as c')
            ->join('billing_documents as d', 'd.id', '=', 'c.billing_document_id')
            ->where('c.tenant_id', (string) $tenant->id)
            ->where('c.livemode', $live)
            ->where('c.created_at', '>=', $from)
            ->where('c.created_at', '<', $until)
            ->orderBy('c.created_at')
            ->orderBy('c.id')
            ->select([
                'd.*', 'c.id as credit_id', 'c.amount_minor as credit_amount_minor', 'c.tax_minor as credit_tax_minor',
                'c.receivable_relief_minor as credit_receivable_relief_minor',
                'c.refund_due_minor as credit_refund_due_minor', 'c.created_at as credited_at',
            ])
            ->cursor();

        foreach ($credits as $row) {
            fputcsv($out, [
                'credit_note', ...$this->head($tenant, $row), ...$blankLine,
                (string) $row->credit_id, (int) $row->credit_amount_minor, (int) $row->credit_tax_minor,
                (int) $row->credit_receivable_relief_minor, (int) $row->credit_refund_due_minor,
                $this->moment($row->credited_at),
            ], escape: '');
            $count++;
        }

        return $count;
    }

    /**
     * The document's head, the columns every document row repeats.
     *
     * @return list<string|int>
     */
    private function head(object $tenant, object $row): array
    {
        return [
            (string) $tenant->slug, (string) $row->id, (string) $row->customer_id, (string) ($row->subscription_id ?? ''),
            (string) $row->source, (string) $row->status, (string) $row->currency,
            $this->moment($row->period_start), $this->moment($row->period_end),
            (int) $row->subtotal_minor, (int) $row->discount_minor, (int) $row->tax_minor, (int) $row->total_minor,
            (int) $row->credited_total_minor, (int) $row->credited_tax_minor, (int) $row->paid_minor,
            $this->moment($row->finalized_at), $this->moment($row->paid_at), $this->moment($row->voided_at),
            $this->moment($row->written_off_at), $this->moment($row->vat_reversed_at),
        ];
    }

    private function moment(mixed $value): string
    {
        return $value === null ? '' : Carbon::parse((string) $value)->utc()->toIso8601ZuluString();
    }
}

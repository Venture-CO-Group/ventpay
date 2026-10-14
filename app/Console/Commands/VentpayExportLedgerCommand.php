<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;

/**
 * The monthly ledger export for the eight-year retention (owner decision
 * 2026-10-12, HUMAN-QUEUE #114; Szt. 169. §).
 *
 * One CSV per month: every journal line of every tenant whose entry occurred
 * in that month (Europe/Budapest calendar), integer minor units, the chart of
 * accounts' codes, plus a SHA-256 file beside it. Encryption, upload and the
 * eight-year Object Lock are the box's job (venture-infra export-ledger.sh):
 * this command only writes a file it never overwrites.
 *
 * On the owner connection, read-only, tenant by tenant: the journal tables
 * FORCE row level security, which binds the owner too.
 */
final class VentpayExportLedgerCommand extends Command
{
    private const COLUMNS = [
        'tenant_slug', 'entry_sequence', 'entry_id', 'occurred_at', 'description', 'line_number',
        'account_code', 'debit_minor', 'credit_minor', 'currency', 'huf_amount_minor',
        'reverses_entry_id', 'manual', 'created_by', 'approved_by',
    ];

    /** @var string */
    protected $signature = 'ventpay:export-ledger
        {--month= : YYYY-MM; defaults to the previous month}
        {--dir= : Where to write (defaults to storage/app/private/ledger-export)}
        {--connection=pgsql_owner : The owner connection to run as}
        {--mode=live : live (the default) or test — one world per file (ADR 0004 §8)}';

    /** @var string */
    protected $description = 'Export one month of the ledger (every tenant) to CSV + SHA-256, for long-term retention';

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
        $file = "{$dir}/ventpay-ledger-{$label}.csv";

        if (file_exists($file)) {
            $this->components->error("{$file} exists; an export is never overwritten.");

            return self::FAILURE;
        }

        if (! is_dir($dir) && ! mkdir($dir, 0o700, true) && ! is_dir($dir)) {
            $this->components->error("Cannot create {$dir}.");

            return self::FAILURE;
        }

        /** @var string $connectionName */
        $connectionName = $this->option('connection');
        $owner = $database->connection($connectionName);
        $variable = (string) Config::get('ventpay.tenancy.session_variable');
        $partial = $file.'.partial';
        $out = fopen($partial, 'wb');

        if ($out === false) {
            $this->components->error("Cannot write {$partial}.");

            return self::FAILURE;
        }

        $lines = 0;

        try {
            fputcsv($out, self::COLUMNS, escape: '');

            foreach ($owner->table('tenants')->orderBy('slug')->get(['id', 'slug']) as $tenant) {
                $owner->statement('select set_config(?, ?, false)', [$variable, (string) $tenant->id]);

                $rows = $owner->table('journal_lines as l')
                    ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                    ->where('e.tenant_id', (string) $tenant->id)
                    // The owner reads both worlds; the file holds one.
                    ->where('e.livemode', $mode->isLive())
                    ->where('e.occurred_at', '>=', $start->copy()->utc())
                    ->where('e.occurred_at', '<', $end->copy()->utc())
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
                        Carbon::parse((string) $row->occurred_at)->utc()->toIso8601ZuluString(),
                        (string) $row->description, (int) $row->line_number, (string) $row->account_code,
                        (int) $row->debit_minor, (int) $row->credit_minor, (string) $row->currency,
                        (int) $row->huf_amount_minor, (string) ($row->reverses_entry_id ?? ''),
                        $row->manual ? '1' : '0', (string) $row->created_by, (string) ($row->approved_by ?? ''),
                    ], escape: '');
                    $lines++;
                }
            }
        } finally {
            fclose($out);
            $owner->statement('select set_config(?, ?, false)', [$variable, '']);
        }

        rename($partial, $file);
        chmod($file, 0o600);
        file_put_contents($file.'.sha256', hash_file('sha256', $file).'  '.basename($file)."\n");
        chmod($file.'.sha256', 0o600);

        $this->components->info("{$label}: {$lines} journal line(s) → {$file}");

        return self::SUCCESS;
    }
}

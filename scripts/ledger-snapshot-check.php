<?php

declare(strict_types=1);

/*
 * CI only, against a NON-superuser owner (HUMAN-QUEUE #11): posts journal lines
 * for two tenants as the application role, then checks that the snapshot the
 * scheduler refreshes (as the application role, through the owner-run
 * function) holds both. Dev and the Pest suite run with a superuser owner, for
 * which row level security never applies — the path production takes is only
 * exercised here.
 *
 * Usage: php scripts/ledger-snapshot-check.php post|expect
 */

use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$step = $argv[1] ?? '';
$huf = new Currency('HUF', 0);

if ($step === 'post') {
    foreach (['snapshot-a' => 100, 'snapshot-b' => 300] as $slug => $minor) {
        $tenant = Tenant::create(['slug' => $slug, 'name' => $slug, 'timezone' => 'Europe/Budapest']);
        app(TenantContext::class)->bind($tenant->id, Mode::Test);
        app(Ledger::class)->post(new JournalEntryDraft(
            description: 'ci snapshot check',
            currency: $huf,
            lines: [
                JournalLineDraft::debit('1200', Money::of($minor, $huf), Money::of($minor, $huf)),
                JournalLineDraft::credit('4100', Money::of($minor, $huf), Money::of($minor, $huf)),
            ],
        ));
    }

    fwrite(STDOUT, "posted\n");
    exit(0);
}

if ($step === 'expect') {
    /** @var object{tenants: int|string, debit: int|string|null} $row */
    $row = DB::connection('pgsql_owner')->selectOne(<<<'SQL'
        select count(distinct s.tenant_id) as tenants, sum(s.debit_minor) as debit
          from ledger_balances_snapshot s
          join tenants t on t.id = s.tenant_id
         where t.slug in ('snapshot-a', 'snapshot-b') and s.account_code = '1200'
    SQL);

    if ((int) $row->tenants !== 2 || (int) $row->debit !== 400) {
        fwrite(STDERR, "snapshot holds {$row->tenants} tenant(s), debit {$row->debit}; expected 2 and 400\n");
        exit(1);
    }

    fwrite(STDOUT, "snapshot holds both tenants\n");
    exit(0);
}

fwrite(STDERR, "usage: post|expect\n");
exit(2);

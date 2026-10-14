<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

/**
 * Havi főkönyvi export a 8 éves megőrzéshez (tulajdonosi döntés 2026-10-12,
 * HUMAN-QUEUE #114). Minden bérlő minden tételsora a hónapból, egész minor
 * egységben, a számlatükör kódjaival; a fájl mellé ellenőrzőösszeg. A
 * titkosítás és a feltöltés az infra dolga (export-ledger.sh).
 */
uses(RebuildsSchemaWithoutTransaction::class);

beforeEach(function () {
    $this->dir = storage_path('framework/testing/ledger-export-'.Str::random(6));
    $this->alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);
});

afterEach(function () {
    foreach (glob($this->dir.'/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($this->dir);
});

function export_test_post(string $tenantId, string $when, int $gross): void
{
    Carbon::setTestNow(Carbon::parse($when, 'Europe/Budapest'));
    $huf = new Currency('HUF', 0);
    $m = fn (int $x) => Money::of($x, $huf);
    $vat = intdiv($gross * 27, 127);

    app(TenantContext::class)->runFor($tenantId, fn () => app(Ledger::class)->post(new JournalEntryDraft('Export test entry', $huf, [
        JournalLineDraft::debit('1200', $m($gross), $m($gross)),
        JournalLineDraft::credit('4100', $m($gross - $vat), $m($gross - $vat)),
        JournalLineDraft::credit('2100', $m($vat), $m($vat)),
    ])), Mode::Test);
    Carbon::setTestNow();
}

function export_test_lines(string $path): array
{
    $rows = array_map('str_getcsv', array_filter(explode("\n", (string) file_get_contents($path))));
    $head = array_shift($rows);

    return array_map(fn ($r) => array_combine($head, $r), $rows);
}

it('a hónap minden bérlőjének minden tételsorát exportálja, egész minor egységben', function () {
    export_test_post($this->alpha->id, '2026-09-15 12:00', 12_700);
    export_test_post($this->beta->id, '2026-09-30 23:30', 25_400);   // still September in Budapest
    export_test_post($this->alpha->id, '2026-10-01 00:30', 1_270);   // October in Budapest

    $this->artisan('ventpay:export-ledger', ['--mode' => 'test', '--month' => '2026-09', '--dir' => $this->dir])->assertSuccessful();

    $rows = export_test_lines($this->dir.'/ventpay-ledger-test-2026-09.csv');

    expect($rows)->toHaveCount(6)
        ->and(array_unique(array_column($rows, 'tenant_slug')))->toEqualCanonicalizing(['alpha', 'beta'])
        ->and(array_unique(array_column($rows, 'account_code')))->toEqualCanonicalizing(['1200', '4100', '2100'])
        ->and(array_sum(array_map('intval', array_column($rows, 'debit_minor'))))
        ->toBe(array_sum(array_map('intval', array_column($rows, 'credit_minor'))))
        ->and($rows[0]['debit_minor'])->toMatch('/^\d+$/');
});

it('a fájl mellé SHA-256 ellenőrzőösszeget ír, ami egyezik', function () {
    export_test_post($this->alpha->id, '2026-09-15 12:00', 12_700);

    $this->artisan('ventpay:export-ledger', ['--mode' => 'test', '--month' => '2026-09', '--dir' => $this->dir])->assertSuccessful();

    $csv = $this->dir.'/ventpay-ledger-test-2026-09.csv';
    $sum = trim((string) file_get_contents($csv.'.sha256'));

    expect($sum)->toBe(hash_file('sha256', $csv).'  ventpay-ledger-test-2026-09.csv');
});

it('alapértelmezésben az ELŐZŐ hónapot exportálja', function () {
    export_test_post($this->alpha->id, '2026-09-15 12:00', 12_700);
    Carbon::setTestNow(Carbon::parse('2026-10-01 03:00', 'Europe/Budapest'));

    $this->artisan('ventpay:export-ledger', ['--mode' => 'test', '--dir' => $this->dir])->assertSuccessful();

    expect(is_file($this->dir.'/ventpay-ledger-test-2026-09.csv'))->toBeTrue();
    Carbon::setTestNow();
});

it('üres hónapra is ír (fejléc), hogy a hiány látható legyen', function () {
    $this->artisan('ventpay:export-ledger', ['--mode' => 'test', '--month' => '2026-08', '--dir' => $this->dir])->assertSuccessful();

    expect(export_test_lines($this->dir.'/ventpay-ledger-test-2026-08.csv'))->toBe([]);
});

it('meglévő exportot nem ír felül', function () {
    $this->artisan('ventpay:export-ledger', ['--mode' => 'test', '--month' => '2026-08', '--dir' => $this->dir])->assertSuccessful();

    $this->artisan('ventpay:export-ledger', ['--mode' => 'test', '--month' => '2026-08', '--dir' => $this->dir])->assertFailed();
});

it('hibás hónapot elutasít', function () {
    $this->artisan('ventpay:export-ledger', ['--mode' => 'test', '--month' => '2026-13', '--dir' => $this->dir])->assertFailed();
});

it('alapból az éles világot exportálja: a teszt tételek nem kerülnek bele (ADR 0004 §8)', function () {
    export_test_post($this->alpha->id, '2026-09-15 12:00', 12_700);

    $this->artisan('ventpay:export-ledger', ['--month' => '2026-09', '--dir' => $this->dir])->assertSuccessful();

    expect(export_test_lines($this->dir.'/ventpay-ledger-2026-09.csv'))->toBe([])
        ->and(is_file($this->dir.'/ventpay-ledger-test-2026-09.csv'))->toBeFalse();
});

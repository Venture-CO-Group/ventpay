<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Reporting\Application\GenerateCurrencyStatement;
use App\Modules\Reporting\Application\ReportFileWriter;
use App\Modules\Reporting\Domain\Accounting\Export\ReportDocument;
use App\Modules\Reporting\Domain\Accounting\Export\ReportFormat;
use App\Modules\Reporting\Domain\Accounting\ReportMeta;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Contracts\CurrencyStatementExports;
use App\Modules\Reporting\Domain\Contracts\ReportExportJobs;
use App\Modules\Reporting\Domain\Contracts\ReportExports;
use App\Modules\Reporting\Domain\Contracts\ReportWriter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\PostsAccountingFixtures;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, PostsAccountingFixtures::class);

/**
 * M7.11: the statement files are generated ASYNC (CSV and PDF), saved
 * IDEMPOTENTLY, on the local disk (TODO ventVault), in the tenant and world
 * they were asked in, and marked IDEIGLENES while the ledger is not authoritative.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-08-01T10:00:00Z'));
    Storage::fake('local');
    Queue::fake();

    $this->tenant = Tenant::create(['slug' => 'cs-exp', 'name' => 'CS Exp', 'timezone' => 'UTC']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    $this->postAccountingFixture($this->accountingFixture('currency-statement-01.json'), $this->tenant->id);
    Queue::fake();

    $this->request = fn (string $currency = 'EUR', ReportFormat $format = ReportFormat::Csv, string $subject = 'sso|fin', string $locale = 'hu', int $month = 5) => app(CurrencyStatementExports::class)
        ->request($subject, $currency, new ReportPeriod(2026, $month, 'UTC'), $format, $locale);

    $this->generate = function (string $id): void {
        app()->call([new GenerateCurrencyStatement($id, $this->tenant->id, Mode::Test), 'handle']);
    };
});

afterEach(fn () => Carbon::setTestNow());

it('a kérés sorba áll, nem a payments soron, a job konstruktora csak skalár, és auditált szám nélkül', function () {
    $export = ($this->request)();

    Queue::assertPushed(GenerateCurrencyStatement::class, function (GenerateCurrencyStatement $job): bool {
        foreach ((new ReflectionClass($job))->getConstructor()?->getParameters() ?? [] as $parameter) {
            expect(in_array((string) $parameter->getType(), ['string', 'int', Mode::class], true))->toBeTrue();
        }

        return $job->queue !== 'payments' && $job->queue === config('ventpay.reports.queue');
    });

    $audit = DB::table('audit_logs')->where('action', 'currency_statement.requested')->get();

    expect($export->status)->toBe('queued')->and($export->currency)->toBe('EUR')
        ->and($audit)->toHaveCount(1)
        ->and((string) $audit[0]->resource_id)->toBe($export->id)
        ->and(json_encode($audit[0], JSON_THROW_ON_ERROR))->not->toContain('22700');
});

it('a mentés idempotens: ugyanaz a kérés ugyanazt a sort adja, egy sorba állítással', function () {
    $first = ($this->request)();
    $second = ($this->request)();

    expect($second->id)->toBe($first->id)
        ->and(DB::table('report_exports')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'currency_statement.requested')->count())->toBe(1);

    Queue::assertPushed(GenerateCurrencyStatement::class, 1);
});

it('a kész, le nem járt fájlra ugyanaz a kérés a kész sort adja, újragenerálás nélkül', function () {
    $first = ($this->request)();
    ($this->generate)($first->id);
    Queue::fake();

    $again = ($this->request)();

    expect($again->id)->toBe($first->id)->and($again->status)->toBe('ready');
    Queue::assertNothingPushed();
});

it('más deviza, formátum, nyelv, időszak vagy igénylő más sor; az elbukott és a lejárt újra kérhető', function () {
    $base = ($this->request)();
    $ids = [
        ($this->request)('HUF')->id,
        ($this->request)('EUR', ReportFormat::Pdf)->id,
        ($this->request)('EUR', ReportFormat::Csv, 'sso|fin', 'en')->id,
        ($this->request)('EUR', ReportFormat::Csv, 'sso|fin', 'hu', 6)->id,
        ($this->request)('EUR', ReportFormat::Csv, 'sso|other')->id,
    ];

    expect(array_unique([$base->id, ...$ids]))->toHaveCount(6);

    app(ReportExportJobs::class)->markFailed($base->id);
    $retry = ($this->request)();
    expect($retry->id)->not->toBe($base->id);

    ($this->generate)($retry->id);
    DB::table('report_exports')->where('id', $retry->id)->update(['expires_at' => now()->subMinute()]);

    expect(($this->request)()->id)->not->toBe($retry->id);
});

it('a sorban futó azonos kérés egyedi indexen ütközik, nem kettőződik', function () {
    $jobs = app(ReportExportJobs::class);
    $jobs->insert('sso|fin', 2026, 5, ReportFormat::Csv, 'hu', 'EUR');

    $jobs->insert('sso|fin', 2026, 5, ReportFormat::Csv, 'hu', 'EUR');
})->throws(UniqueConstraintViolationException::class);

it('a könyvelési riport listája nem mutatja a kimutatásokat, és fordítva', function () {
    $statement = ($this->request)();
    $accounting = app(ReportExports::class)->request('sso|fin', new ReportPeriod(2026, 5, 'UTC'), ReportFormat::Csv, 'hu');

    expect(array_map(fn ($e) => $e->id, app(ReportExports::class)->recent('sso|fin')))->toBe([$accounting->id])
        ->and(array_map(fn ($e) => $e->id, app(CurrencyStatementExports::class)->recent('sso|fin')))->toBe([$statement->id]);
});

it('csak CSV és PDF kérhető, és ismeretlen deviza nem', function () {
    expect(fn () => ($this->request)('EUR', ReportFormat::Xlsx))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ($this->request)('ZZZ'))->toThrow(InvalidArgumentException::class);

    expect(DB::table('report_exports')->count())->toBe(0);
});

it('a CSV a deviza saját minor egységében, nyitó + mozgás = záró soronként, IDEIGLENES jelzéssel', function () {
    config()->set('ventpay.live.ledger_authoritative', false);

    $export = ($this->request)('EUR', ReportFormat::Csv, locale: 'en');
    ($this->generate)($export->id);
    $csv = Storage::disk('local')->get((string) app(ReportExports::class)->find('sso|fin', $export->id)?->path);

    // EUR has exponent 2: 22 700 minor units print as 227.00, never as a float cell.
    expect($csv)->toStartWith("\xEF\xBB\xBF")
        ->and($csv)->toContain(ReportMeta::PROVISIONAL_MARK)
        ->and($csv)->toContain('EUR')
        ->and($csv)->toContain('2026-05')
        ->and($csv)->toContain('1200;')
        ->and($csv)->toContain('227.00')
        ->and($csv)->toContain('-200.00')
        ->and($csv)->not->toContain('12380');
});

it('a HUF kimutatás egész számokat ír, kitevő 0', function () {
    $export = ($this->request)('HUF', ReportFormat::Csv);
    ($this->generate)($export->id);
    $csv = Storage::disk('local')->get((string) app(ReportExports::class)->find('sso|fin', $export->id)?->path);

    expect($csv)->toContain('12380')->and($csv)->toContain('-12700')->and($csv)->not->toContain('123.80');
});

it('a PDF minden oldalán ott az IDEIGLENES jelzés, és szerkezetileg érvényes', function () {
    config()->set('ventpay.live.ledger_authoritative', false);

    $export = ($this->request)('HUF', ReportFormat::Pdf);
    ($this->generate)($export->id);
    $pdf = Storage::disk('local')->get((string) app(ReportExports::class)->find('sso|fin', $export->id)?->path);
    $pages = preg_match_all('#/Type /Page\b#', $pdf);

    expect($pdf)->toStartWith('%PDF-1.4')
        ->and(substr_count($pdf, ReportMeta::PROVISIONAL_MARK))->toBeGreaterThanOrEqual($pages)
        ->and(rtrim($pdf))->toEndWith('%%EOF');
});

it('hiteles főkönyvnél a jelzés egyik formátumban sincs ott', function (ReportFormat $format) {
    config()->set('ventpay.live.ledger_authoritative', true);

    $export = ($this->request)('HUF', $format);
    ($this->generate)($export->id);
    $content = Storage::disk('local')->get((string) app(ReportExports::class)->find('sso|fin', $export->id)?->path);

    expect($content)->not->toContain('IDEIGLENES')->and($content)->not->toContain('PROVISIONAL');
})->with([ReportFormat::Csv, ReportFormat::Pdf]);

it('a fájl a bérlő és a világ könyvtárában van, a kész sor a lejáratot és az ideiglenes jelzést viszi', function () {
    config()->set('ventpay.live.ledger_authoritative', false);

    $export = ($this->request)();
    ($this->generate)($export->id);
    $done = app(ReportExports::class)->find('sso|fin', $export->id);

    expect($done?->status)->toBe('ready')
        ->and($done?->path)->toBe("reports/{$this->tenant->id}/test/{$export->id}.csv")
        ->and($done?->expiresAt)->not->toBeNull()
        ->and(DB::table('report_exports')->where('id', $export->id)->value('provisional'))->toBeTrue();
});

it('a másik világ munkása a sort nem látja, és nem ír fájlt', function () {
    $export = ($this->request)();

    app()->call([new GenerateCurrencyStatement($export->id, $this->tenant->id, Mode::Live), 'handle']);

    expect(Storage::disk('local')->allFiles())->toBe([])
        ->and(DB::table('report_exports')->where('id', $export->id)->value('status'))->toBe('queued');
});

it('a hibázó generálás hibára állítja a sort, és nem hagy fájlt', function () {
    $export = ($this->request)();
    $failing = new class implements ReportWriter
    {
        public function write(ReportDocument $document, string $path): void
        {
            throw new RuntimeException('disk full');
        }
    };
    $this->app->instance(ReportFileWriter::class, new ReportFileWriter(['csv' => $failing, 'pdf' => $failing]));

    ($this->generate)($export->id);

    expect(DB::table('report_exports')->where('id', $export->id)->value('status'))->toBe('failed')
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('az idő- és újrapróbálási kapcsolat azonos az M7.10 jobbal: egyszeri, korlátos, a retry_after alatt', function () {
    $job = new GenerateCurrencyStatement('x', 'y', Mode::Live);

    expect($job->tries)->toBe(1)
        ->and($job->failOnTimeout)->toBeTrue()
        ->and($job->timeout)->toBeLessThan((int) config('queue.connections.redis.retry_after', 90));
});

<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Reporting\Application\AccountingReportRunner;
use App\Modules\Reporting\Application\GenerateAccountingReport;
use App\Modules\Reporting\Domain\Accounting\Export\ReportFormat;
use App\Modules\Reporting\Domain\Accounting\ReportMeta;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Contracts\ReportExports;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Tests\Concerns\PostsAccountingFixtures;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, PostsAccountingFixtures::class);

/**
 * M7.10: exports are generated ASYNC, on the local disk (TODO ventVault),
 * and fetched by the administrator who asked — in the tenant and the world
 * they were made in. Every output says IDEIGLENES / PROVISIONAL while the
 * ledger is not the book of record.
 */
beforeEach(function () {
    Storage::fake('local');

    $this->tenant = Tenant::create(['slug' => 'exports', 'name' => 'Exports', 'timezone' => 'UTC']);
    $this->context = app(TenantContext::class);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->scenario = $this->accountingFixture('trial-balance-01.json');
    Queue::fake();
    $this->postAccountingFixture($this->scenario, $this->tenant->id);
});

/** @return array{0: string, 1: string} the export id and the path of the file it produced */
function export_generate(object $test, ReportFormat $format, string $subject = 'sso|finance-1', string $locale = 'hu'): array
{
    Queue::fake();

    $export = app(ReportExports::class)->request($subject, new ReportPeriod(2026, 5, 'UTC'), $format, $locale);

    Queue::assertPushed(GenerateAccountingReport::class);

    (new GenerateAccountingReport($export->id, $test->tenant->id, Mode::Test))->handle(
        app(TenantContext::class),
        app(App\Modules\Reporting\Domain\Contracts\ReportExportJobs::class),
        app(AccountingReportRunner::class),
        app(App\Modules\Reporting\Application\ReportFileWriter::class),
    );

    $done = app(ReportExports::class)->find($subject, $export->id);

    return [$export->id, (string) $done?->path];
}

it('a kérés sorba áll, nem a payments soron, és a job konstruktora csak skalár', function () {
    Queue::fake();

    app(ReportExports::class)->request('sso|finance-1', new ReportPeriod(2026, 5, 'UTC'), ReportFormat::Csv, 'hu');

    Queue::assertPushed(GenerateAccountingReport::class, function (GenerateAccountingReport $job): bool {
        foreach ((new ReflectionClass($job))->getConstructor()?->getParameters() ?? [] as $parameter) {
            expect(in_array((string) $parameter->getType(), ['string', 'int', Mode::class], true))->toBeTrue();
        }

        return $job->queue !== 'payments' && $job->queue === config('ventpay.reports.queue');
    });
});

it('a CSV a kivonatot, az ÁFA-bontást és a bizonylatlistát tartalmazza, IDEIGLENES jelzéssel', function () {
    config()->set('ventpay.live.ledger_authoritative', false);

    [, $path] = export_generate($this, ReportFormat::Csv);
    $csv = Storage::disk('local')->get($path);

    expect($csv)->toStartWith("\xEF\xBB\xBF")
        ->and($csv)->toContain(ReportMeta::PROVISIONAL_MARK)
        ->and($csv)->toContain('1200;')
        ->and($csv)->toContain('100963');
});

it('az XLSX minden lapja az IDEIGLENES jelzéssel kezdődik', function () {
    config()->set('ventpay.live.ledger_authoritative', false);

    [, $path] = export_generate($this, ReportFormat::Xlsx);

    $reader = new XlsxReader;
    $reader->open(Storage::disk('local')->path($path));

    $sheets = 0;
    foreach ($reader->getSheetIterator() as $sheet) {
        $sheets++;
        foreach ($sheet->getRowIterator() as $row) {
            expect(implode(' ', array_map('strval', $row->toArray())))->toContain(ReportMeta::PROVISIONAL_MARK);
            break;
        }
    }
    $reader->close();

    expect($sheets)->toBeGreaterThanOrEqual(4);
});

it('a PDF minden oldalán ott az IDEIGLENES jelzés, és szerkezetileg érvényes', function () {
    config()->set('ventpay.live.ledger_authoritative', false);

    [, $path] = export_generate($this, ReportFormat::Pdf);
    $pdf = Storage::disk('local')->get($path);

    $pages = preg_match_all('#/Type /Page\b#', $pdf);

    expect($pdf)->toStartWith('%PDF-1.4')
        ->and($pages)->toBeGreaterThanOrEqual(1)
        ->and(substr_count($pdf, ReportMeta::PROVISIONAL_MARK))->toBeGreaterThanOrEqual($pages)
        ->and(rtrim($pdf))->toEndWith('%%EOF');
});

it('hiteles főkönyvnél a jelzés egyik formátumban sincs ott', function (ReportFormat $format) {
    config()->set('ventpay.live.ledger_authoritative', true);

    [, $path] = export_generate($this, $format);
    $content = Storage::disk('local')->get($path);

    if ($format === ReportFormat::Xlsx) {
        // A sheet XML is compressed: read the cells instead of the bytes.
        $reader = new XlsxReader;
        $reader->open(Storage::disk('local')->path($path));
        $content = '';
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $content .= implode(' ', array_map('strval', $row->toArray()))."\n";
            }
        }
        $reader->close();
    }

    expect($content)->not->toContain(ReportMeta::PROVISIONAL_MARK)->and($content)->not->toContain('IDEIGLENES');
})->with([ReportFormat::Csv, ReportFormat::Xlsx, ReportFormat::Pdf]);

it('a fájl a bérlő és a világ könyvtárában van, nem kitalálható néven', function () {
    [$id, $path] = export_generate($this, ReportFormat::Csv);

    expect($path)->toBe("reports/{$this->tenant->id}/test/{$id}.csv");
});

it('a letöltés az igénylő admin sajátja: más alany és más bérlő számára nem létezik', function () {
    [$id] = export_generate($this, ReportFormat::Csv);
    $exports = app(ReportExports::class);

    expect($exports->find('sso|finance-1', $id))->not->toBeNull()
        ->and($exports->find('sso|someone-else', $id))->toBeNull();

    $other = Tenant::create(['slug' => 'exports-other', 'name' => 'Other', 'timezone' => 'UTC']);
    $this->context->bind($other->id, Mode::Test);

    expect($exports->find('sso|finance-1', $id))->toBeNull();
});

it('a másik világban (élő) a teszt export nem látszik', function () {
    [$id] = export_generate($this, ReportFormat::Csv);

    $this->context->bind($this->tenant->id, Mode::Live);

    expect(app(ReportExports::class)->find('sso|finance-1', $id))->toBeNull();
});

it('a második futás egy kész exporton semmit nem ír újra', function () {
    [$id, $path] = export_generate($this, ReportFormat::Csv);
    Storage::disk('local')->put($path, 'ÉRINTETLEN');

    (new GenerateAccountingReport($id, $this->tenant->id, Mode::Test))->handle(
        app(TenantContext::class),
        app(App\Modules\Reporting\Domain\Contracts\ReportExportJobs::class),
        app(AccountingReportRunner::class),
        app(App\Modules\Reporting\Application\ReportFileWriter::class),
    );

    expect(Storage::disk('local')->get($path))->toBe('ÉRINTETLEN');
});

it('a lejárt exportot a takarítás törli, a fájlját is', function () {
    [$id, $path] = export_generate($this, ReportFormat::Csv);

    DB::table('report_exports')->where('id', $id)->update(['expires_at' => CarbonImmutable::now()->subMinute()]);

    $paths = app(App\Modules\Reporting\Domain\Contracts\ReportExportJobs::class)->pruneExpired(CarbonImmutable::now());

    expect($paths)->toBe([$path])->and(DB::table('report_exports')->count())->toBe(0);
});

it('a futtató alapból csak ÉLŐ adatot olvas, a teszt világot csak kérésre', function () {
    // The fixture sits in the TEST world (bound above); the live world is empty.
    $runner = app(AccountingReportRunner::class);
    $period = new ReportPeriod(2026, 5, 'UTC');

    $default = $runner->run($this->tenant->id, $period);
    $test = $runner->run($this->tenant->id, $period, Mode::Test);

    expect($default->meta->livemode)->toBeTrue()
        ->and($default->trialBalance->rows)->toBe([])
        ->and($default->trialBalance->totalDebit->amountMinor)->toBe(0)
        ->and($test->meta->livemode)->toBeFalse()
        ->and($test->trialBalance->totalDebit->amountMinor)->toBe(126_683);
});

it('a hibázó generálás hibára állítja a sort, és nem hagy fájlt', function () {
    $export = app(ReportExports::class)->request('sso|finance-1', new ReportPeriod(2026, 5, 'UTC'), ReportFormat::Csv, 'hu');
    Storage::fake('local');

    $failing = new class implements App\Modules\Reporting\Domain\Contracts\ReportWriter
    {
        public function write(App\Modules\Reporting\Domain\Accounting\Export\ReportDocument $document, string $path): void
        {
            throw new RuntimeException('disk full');
        }
    };

    (new GenerateAccountingReport($export->id, $this->tenant->id, Mode::Test))->handle(
        app(TenantContext::class),
        app(App\Modules\Reporting\Domain\Contracts\ReportExportJobs::class),
        app(AccountingReportRunner::class),
        new App\Modules\Reporting\Application\ReportFileWriter(['csv' => $failing, 'xlsx' => $failing, 'pdf' => $failing]),
    );

    expect(app(ReportExports::class)->find('sso|finance-1', $export->id)?->status)->toBe('failed')
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

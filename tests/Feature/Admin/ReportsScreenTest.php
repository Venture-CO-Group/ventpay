<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Reporting\Application\AccountingReportRunner;
use App\Modules\Reporting\Application\GenerateAccountingReport;
use App\Modules\Reporting\Application\ReportFileWriter;
use App\Modules\Reporting\Domain\Contracts\ReportExportJobs;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\PostsAccountingFixtures;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, PostsAccountingFixtures::class);

/**
 * "Riportok" (M7.10): the accounting report on the admin screen, its async
 * exports and the month close. `finance` and above; the page only SHOWS what
 * the backend computed and formatted.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-06-10T10:00:00Z'));
    Storage::fake('local');
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'reports', 'name' => 'Reports Kft.', 'timezone' => 'UTC']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $subject = 'sso-anna', string $role = 'finance'): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity($subject, roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
        AdminScope::MODE_SESSION_KEY => 'test',
    ];

    $this->post = function (string $uri, array $body = [], ?array $session = null, ?string $key = null) {
        // The header of the previous request sticks to the test case until flushed.
        $this->flushHeaders();

        return $this
            ->withSession($session ?? ($this->sessionAs)())
            ->withHeaders($key === '' ? [] : ['Idempotency-Key' => $key ?? (string) Str::uuid()])
            ->postJson($uri, $body);
    };

    $this->scenario = $this->accountingFixture('trial-balance-01.json');
    Queue::fake();
    $this->postAccountingFixture($this->scenario, $this->tenant->id);
});

afterEach(fn () => Carbon::setTestNow());

it('a képernyő a hónap kivonatát, az ÁFA-bontást és az ideiglenes jelzést a szerverről kapja, formázva', function () {
    config()->set('ventpay.live.ledger_authoritative', false);

    $props = $this->withSession(($this->sessionAs)())->get('/admin/reports?period=2026-05')->assertOk()->viewData('page')['props'];

    expect($props['period'])->toBe('2026-05')
        ->and($props['provisional'])->toBeTrue()
        ->and($props['livemode'])->toBeFalse()
        ->and($props['trialBalance']['rows'])->toHaveCount(5)
        ->and($props['trialBalance']['rows'][1]['debit'])->toBeString()
        ->and($props['trialBalance']['balances'])->toBeTrue()
        ->and($props['vat']['agrees'])->toBeTrue()
        ->and($props['vat']['buckets'])->not->toBeEmpty()
        ->and($props['payout']['status'])->toBe('not_available');

    // The page adds nothing up: no raw minor figure is for the screen to format.
    $encoded = json_encode($props['trialBalance'], JSON_THROW_ON_ERROR);
    expect($encoded)->not->toMatch('/"debit":\d/');
});

it('hiteles főkönyvnél nincs ideiglenes jelzés a képernyőn', function () {
    config()->set('ventpay.live.ledger_authoritative', true);

    $props = $this->withSession(($this->sessionAs)())->get('/admin/reports?period=2026-05')->assertOk()->viewData('page')['props'];

    expect($props['provisional'])->toBeFalse();
});

it('az alapértelmezett időszak a legutóbb LEZÁRULT hónap, és a hibás időszak is oda vezet', function () {
    $default = $this->withSession(($this->sessionAs)())->get('/admin/reports')->assertOk()->viewData('page')['props'];
    $bad = $this->withSession(($this->sessionAs)())->get('/admin/reports?period=nincs%0Ailyen')->assertOk()->viewData('page')['props'];

    expect($default['period'])->toBe('2026-05')->and($bad['period'])->toBe('2026-05');
});

it('csak finance és fölötte nyithatja meg, a readonly nem', function () {
    $this->withSession(($this->sessionAs)('sso-pista', 'readonly'))->get('/admin/reports')->assertForbidden();
    $this->withSession(($this->sessionAs)('sso-pista', 'support'))->get('/admin/reports')->assertForbidden();
});

it('az export kérése 202, sorba áll a riport soron, és kulcs nélkül nem megy', function () {
    $answer = ($this->post)('/admin/reports/exports', ['period' => '2026-05', 'format' => 'xlsx'])->assertStatus(202)->json();

    Queue::assertPushed(GenerateAccountingReport::class, fn (GenerateAccountingReport $job): bool => $job->queue !== 'payments');

    expect($answer['status'])->toBe('queued')->and($answer['poll'])->toContain('/admin/reports/exports/');

    ($this->post)('/admin/reports/exports', ['period' => '2026-05', 'format' => 'xlsx'], null, '')->assertStatus(400);
    expect(DB::table('report_exports')->count())->toBe(1);
});

it('ismeretlen formátum vagy időszak 422, és semmi nem íródik', function () {
    ($this->post)('/admin/reports/exports', ['period' => '2026-05', 'format' => 'docx'])->assertStatus(422);
    ($this->post)('/admin/reports/exports', ['period' => '2026-13', 'format' => 'csv'])->assertStatus(422);
    ($this->post)('/admin/reports/exports', ['format' => 'csv'])->assertStatus(422);

    expect(DB::table('report_exports')->count())->toBe(0);
});

it('ugyanazzal a kulccsal kétszer kérve egyetlen export készül', function () {
    $key = (string) Str::uuid();

    ($this->post)('/admin/reports/exports', ['period' => '2026-05', 'format' => 'csv'], null, $key)->assertStatus(202);
    ($this->post)('/admin/reports/exports', ['period' => '2026-05', 'format' => 'csv'], null, $key)->assertStatus(202);

    expect(DB::table('report_exports')->count())->toBe(1);
});

it('a kész export aláírt linken tölthető le, auditálva, és a link az igénylőé', function () {
    $id = ($this->post)('/admin/reports/exports', ['period' => '2026-05', 'format' => 'csv'])->json('id');

    (new GenerateAccountingReport($id, $this->tenant->id, Mode::Test))->handle(
        app(TenantContext::class), app(ReportExportJobs::class), app(AccountingReportRunner::class), app(ReportFileWriter::class),
    );

    $status = $this->withSession(($this->sessionAs)())->getJson("/admin/reports/exports/{$id}")->assertOk()->json();

    expect($status['status'])->toBe('ready')->and($status['download'])->not->toBeNull();

    $file = $this->withSession(($this->sessionAs)())->get($status['download'])->assertOk();

    expect($file->headers->get('Content-Type'))->toContain('text/csv')
        ->and($file->headers->get('Cache-Control'))->toContain('no-store')
        ->and($file->streamedContent())->toContain('100963')
        ->and(DB::table('audit_logs')->where('action', 'report_export.downloaded')->count())->toBe(1);

    // Someone else's link, or id, is not there for them: the row binding decides, not the URL.
    $this->withSession(($this->sessionAs)('sso-bela'))->get($status['download'])->assertNotFound();
    $this->withSession(($this->sessionAs)('sso-bela'))->getJson("/admin/reports/exports/{$id}")->assertNotFound();
});

it('a lejárt fájl letöltése 410, nem hiba', function () {
    $id = ($this->post)('/admin/reports/exports', ['period' => '2026-05', 'format' => 'csv'])->json('id');

    (new GenerateAccountingReport($id, $this->tenant->id, Mode::Test))->handle(
        app(TenantContext::class), app(ReportExportJobs::class), app(AccountingReportRunner::class), app(ReportFileWriter::class),
    );

    $link = $this->withSession(($this->sessionAs)())->getJson("/admin/reports/exports/{$id}")->json('download');
    DB::table('report_exports')->where('id', $id)->update(['expires_at' => now()->subMinute()]);

    $this->withSession(($this->sessionAs)())->get($link)->assertStatus(410);
});

function reports_cover_may(object $test, int $openItems = 0): void
{
    $run = (string) Str::uuid();
    DB::table('reconciliation_runs')->insert([
        'id' => $run, 'tenant_id' => $test->tenant->id, 'provider' => 'stripe',
        'period_start' => '2026-05-01T00:00:00Z', 'period_end' => '2026-06-01T00:00:00Z', 'state' => 'completed',
        'provider_total_minor' => 0, 'recorded_total_minor' => 0, 'ledger_total_minor' => 0, 'currency' => 'HUF',
        'item_count' => $openItems, 'started_at' => '2026-06-01T00:00:00Z', 'finished_at' => '2026-06-01T00:00:00Z',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    for ($i = 0; $i < $openItems; $i++) {
        DB::table('reconciliation_items')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $test->tenant->id, 'reconciliation_run_id' => $run,
            'type' => 'amount_mismatch', 'external_reference' => 'x', 'internal_reference' => 'y', 'provider_reference' => (string) Str::uuid(),
            'amount_minor' => 5, 'currency' => 'HUF', 'state' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}

it('a lezárás teljes egyeztetési lefedettséggel megy, és rögzítve, auditálva van', function () {
    reports_cover_may($this);

    $answer = ($this->post)('/admin/reports/periods/2026-05/close')->assertOk()->json();

    expect($answer['closed'])->toBeTrue();

    $period = DB::table('accounting_periods')->where('year', 2026)->where('month', 5)->first();

    expect($period->closed_by)->toBe('sso-anna')
        ->and(DB::table('audit_logs')->where('action', 'accounting_period.closed')->count())->toBe(1);

    $props = $this->withSession(($this->sessionAs)())->get('/admin/reports?period=2026-05')->viewData('page')['props'];
    expect($props['periodStatus']['closed'])->toBeTrue()->and($props['periodStatus']['closable'])->toBeFalse();
});

it('lefedettség nélkül a lezárás 422, és semmi nem íródik', function () {
    $answer = ($this->post)('/admin/reports/periods/2026-05/close')->assertStatus(422)->json();

    expect($answer['type'])->toBe('https://ventpay.app/problems/period_not_reconciled')
        ->and(DB::table('accounting_periods')->count())->toBe(0);
});

it('nyitott eltérés mellett a lezárás 422', function () {
    reports_cover_may($this, openItems: 2);

    ($this->post)('/admin/reports/periods/2026-05/close')->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/period_not_reconciled');

    expect(DB::table('accounting_periods')->count())->toBe(0);
});

it('a folyó hónap nem zárható, és a hibás időszak 404', function () {
    ($this->post)('/admin/reports/periods/2026-06/close')->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/period_not_ended');
    ($this->post)('/admin/reports/periods/jovo/close')->assertNotFound();
});

it('a lezárást readonly és support szerepkör nem végezheti', function () {
    reports_cover_may($this);

    ($this->post)('/admin/reports/periods/2026-05/close', [], ($this->sessionAs)('sso-pista', 'support'))->assertForbidden();

    expect(DB::table('accounting_periods')->count())->toBe(0);
});

it('a lezárás kétszer, ugyanazzal a kulccsal, egyszer történik meg', function () {
    reports_cover_may($this);
    $key = (string) Str::uuid();

    ($this->post)('/admin/reports/periods/2026-05/close', [], null, $key)->assertOk();
    ($this->post)('/admin/reports/periods/2026-05/close', [], null, $key)->assertOk();

    expect(DB::table('accounting_periods')->count())->toBe(1);
});

it('az már lezárt hónap újabb lezárása 422, nem második sor', function () {
    reports_cover_may($this);

    ($this->post)('/admin/reports/periods/2026-05/close')->assertOk();
    ($this->post)('/admin/reports/periods/2026-05/close')->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/period_already_closed');

    expect(DB::table('accounting_periods')->count())->toBe(1);
});

it('a link nem hordoz ventSSO azonosítót, a kötést a sor adja', function () {
    $id = ($this->post)('/admin/reports/exports', ['period' => '2026-05', 'format' => 'csv'])->json('id');

    (new GenerateAccountingReport($id, $this->tenant->id, Mode::Test))->handle(
        app(TenantContext::class), app(ReportExportJobs::class), app(AccountingReportRunner::class), app(ReportFileWriter::class),
    );

    $link = $this->withSession(($this->sessionAs)())->getJson("/admin/reports/exports/{$id}")->json('download');

    expect($link)->not->toContain('sub=')->not->toContain('sso-anna');
});

it('a párhuzamos zárás, ami az egyedi indexen bukik, 422 period_already_closed, nem 500', function () {
    reports_cover_may($this);

    // The competitor commits between the controller's check and the insert:
    // the real close then hits accounting_periods_one_standing_close.
    $real = app(Reconciliation::class);
    $tenantId = $this->tenant->id;

    $this->mock(Reconciliation::class)
        ->shouldReceive('close')->once()->andReturnUsing(function (int $year, int $month, string $closedBy) use ($real, $tenantId): void {
            DB::table('accounting_periods')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'year' => $year, 'month' => $month,
                'closed_at' => now(), 'closed_by' => 'sso-someone-else', 'created_at' => now(), 'updated_at' => now(),
            ]);

            $real->close($year, $month, $closedBy);
        });

    ($this->post)('/admin/reports/periods/2026-05/close')->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/period_already_closed');

    expect(DB::table('accounting_periods')->count())->toBe(1);
});

it('a 2000 előtti év 404 a zárásnál, 422 az exportnál és a képernyőn is az utolsó lezárult hónap, nem 500', function () {
    ($this->post)('/admin/reports/periods/1999-12/close')->assertNotFound();
    ($this->post)('/admin/reports/periods/0000-01/close')->assertNotFound();
    ($this->post)('/admin/reports/exports', ['period' => '0000-01', 'format' => 'csv'])->assertStatus(422);
    ($this->post)('/admin/reports/exports', ['period' => '1999-12', 'format' => 'csv'])->assertStatus(422);

    $props = $this->withSession(($this->sessionAs)())->get('/admin/reports?period=1999-12')->assertOk()->viewData('page')['props'];

    expect($props['period'])->toBe('2026-05')->and(DB::table('report_exports')->count())->toBe(0);
});

it('a generáló job hibájakor az export failed lesz, hogy a képernyő abbahagyja a lekérdezést, és van időkorlátja', function () {
    $id = ($this->post)('/admin/reports/exports', ['period' => '2026-05', 'format' => 'csv'])->json('id');

    $job = new GenerateAccountingReport($id, $this->tenant->id, Mode::Test);
    $job->failed(new RuntimeException('killed'));

    expect(DB::table('report_exports')->where('id', $id)->value('status'))->toBe('failed')
        ->and($job->timeout)->toBeGreaterThan(0)
        // Below the queue's retry_after: otherwise the broker redelivers a run that is still going.
        ->and($job->timeout)->toBeLessThan((int) config('queue.connections.redis.retry_after'))
        ->and($job->failOnTimeout)->toBeTrue();
});

it('a már kész vagy elbukott export állapotát a késői jelzés nem írja át', function () {
    $id = ($this->post)('/admin/reports/exports', ['period' => '2026-05', 'format' => 'csv'])->json('id');
    $exports = app(ReportExportJobs::class);

    // The redelivered duplicate failed the row while the first run was still going ...
    $exports->markFailed($id);
    // ... and the first run then finishes: it must not flip the row to ready with a file nobody tracks.
    $exports->markReady($id, 'reports/x/y/z.csv', CarbonImmutable::now()->addHour(), false);

    expect(DB::table('report_exports')->where('id', $id)->value('status'))->toBe('failed')
        ->and(DB::table('report_exports')->where('id', $id)->value('path'))->toBeNull();

    // And the other way round: a ready export cannot be failed afterwards.
    $second = ($this->post)('/admin/reports/exports', ['period' => '2026-05', 'format' => 'xlsx'])->json('id');
    $exports->markReady($second, 'reports/x/y/q.xlsx', CarbonImmutable::now()->addHour(), false);
    $exports->markFailed($second);

    expect(DB::table('report_exports')->where('id', $second)->value('status'))->toBe('ready');
});

it('csak az egyedi zárási index ütközése period_already_closed, bármi más egyedi ütközés továbbdobódik', function () {
    reports_cover_may($this);

    $this->mock(Reconciliation::class)
        ->shouldReceive('close')->once()->andThrow(new UniqueConstraintViolationException(
            'pgsql', 'insert into other_table', [], new PDOException('SQLSTATE[23505]: Unique violation: duplicate key value violates unique constraint "other_table_unique"'),
        ));

    ($this->post)('/admin/reports/periods/2026-05/close')->assertStatus(500);
});

it('a képernyő a nem meghatározható alapú bizonylatot is kimondja', function () {
    config()->set('ventpay.live.ledger_authoritative', true);

    $props = $this->withSession(($this->sessionAs)())->get('/admin/reports?period=2026-05')->assertOk()->viewData('page')['props'];

    expect($props['vat'])->toHaveKey('undeterminable')->and($props['vat']['undeterminable'])->toBe([]);
});

it('ha a sor közben már nem queued, a most megírt fájlt a job törli, és nem lesz ready', function () {
    $id = ($this->post)('/admin/reports/exports', ['period' => '2026-05', 'format' => 'csv'])->json('id');
    $real = app(ReportExportJobs::class);
    $export = $real->findForJob($id);

    // The row was failed by a duplicate delivery while this run was still writing.
    $this->mock(ReportExportJobs::class)
        ->shouldReceive('pruneExpired')->andReturn([])
        ->shouldReceive('findForJob')->andReturn($export)
        ->shouldReceive('markReady')->once()->andReturn(false)
        ->shouldReceive('markFailed')->never();

    (new GenerateAccountingReport($id, $this->tenant->id, Mode::Test))->handle(
        app(TenantContext::class), app(ReportExportJobs::class), app(AccountingReportRunner::class), app(ReportFileWriter::class),
    );

    $path = sprintf('reports/%s/test/%s.csv', $this->tenant->id, $id);

    expect(Storage::disk('local')->exists($path))->toBeFalse();
});

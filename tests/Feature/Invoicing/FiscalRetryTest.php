<?php

declare(strict_types=1);

use App\Modules\Invoicing\Application\IssueFiscalDocument;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\InvoicerRejected;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Domain\RetrySchedule;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedInvoicer;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Specifikáció 13.2: exponenciális újrapróbálás, külön soron. A lényeg nem a
 * várakozás hossza, hanem hogy a kiállítás sose fusson végtelen körben, és a
 * feladás is nyomot hagyjon — egy csendben elfelejtett számla teljesítés
 * bizonylat nélkül.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    DB::table('invoicer_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'null',
        'active' => true, 'display_name' => 'Teszt', 'created_at' => now(), 'updated_at' => now(),
    ]);

    Carbon::setTestNow(Carbon::parse('2026-05-01T10:00:00Z'));
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Egy invoicer, ami mindig ugyanazt teszi.
 *
 * Egy helyen, mert a nyolc metódus közül itt egyik sem érdekes külön: a
 * kérdés a kiállítás ÉLETCIKLUSA, nem az, melyik művelet hívódik.
 */
function invoicer_always(callable $behaviour): void
{
    app()->instance(Invoicer::class, new ScriptedInvoicer(
        onIssue: fn ($request) => $behaviour($request),
        onFetchPdf: fn (): PdfResult => new PdfResult('%PDF-1.4'),
    ));

    app()->forgetInstance(FiscalIssuance::class);
}

/**
 * A sor viselkedése, kézzel lejátszva: a job addig dobja vissza a munkát, amíg
 * van mit próbálni, és akkor hallgat el, amikor a dokumentumot feladtuk.
 */
function retry_until_quiet(string $tenantId, string $documentId, int $rounds): void
{
    $job = new IssueFiscalDocument($tenantId, $documentId, Mode::Test);

    for ($i = 0; $i < $rounds; $i++) {
        try {
            app()->call([$job, 'handle']);
        } catch (InvoicerUnavailable) {
            // A queue ilyenkor a backoff szerint újrapróbálja.
        }
    }
}

function always_unavailable(): void
{
    invoicer_always(fn () => throw InvoicerUnavailable::because('teszt'));
}

it('a kimaradás a KÜSZÖBIG próbálkozik, aztán FELADJA — hangosan', function () {
    // Végtelen kör helyett: a feladás állapot, nem hallgatás. Egy örökké
    // pending sor senkinek nem tűnik fel, egy `abandoned` sor igen.
    Log::spy();
    always_unavailable();

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    $max = (int) config('ventpay.invoicing.max_attempts');

    // A JOB-on keresztül, mert élesben ez az egyetlen hívó. Egy kézi
    // issueFor-ciklus olyan hívási mintát bizonyítana, ami a futó
    // rendszerben nem fordul elő.
    retry_until_quiet($this->tenant->id, $documentId, $max);

    /** @var object{state: string, attempts: int} $row */
    $row = DB::table('fiscal_documents')->first();

    expect($row->state)->toBe('abandoned')
        ->and((int) $row->attempts)->toBe($max);

    Log::shouldHaveReceived('error');
});

it('a feladott dokumentumot nem próbálja tovább', function () {
    always_unavailable();

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $max = (int) config('ventpay.invoicing.max_attempts');

    retry_until_quiet($this->tenant->id, $documentId, $max + 3);

    // A küszöb fölött nincs több kísérlet-sor: a feladás megállította.
    expect(DB::table('fiscal_document_attempts')->count())->toBe($max);
});

it('minden kísérlet külön sor, növekvő sorszámmal', function () {
    always_unavailable();

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    retry_until_quiet($this->tenant->id, $documentId, 2);

    expect(DB::table('fiscal_document_attempts')->orderBy('attempt')->pluck('attempt')->all())
        ->toBe([1, 2]);
});

it('a késleltetés EXPONENCIÁLIS, és van felső korlátja', function () {
    // A korlát azért kell, mert a kiállítás nem várhat napokat: a bizonylat
    // nyolc évig él, de a vevő most várja a számláját.
    $backoff = app(RetrySchedule::class);

    expect($backoff->secondsBefore(1))->toBe(60)
        ->and($backoff->secondsBefore(2))->toBe(120)
        ->and($backoff->secondsBefore(3))->toBe(240)
        ->and($backoff->secondsBefore(9))->toBe(3_600)
        ->and($backoff->secondsBefore(20))->toBe(3_600);
});

it('az ELUTASÍTÁST nem érinti a küszöb — az egy kísérlet után áll', function () {
    // A visszautasítás nem kimaradás: ugyanazt küldve ugyanazt kapnánk.
    invoicer_always(fn () => throw InvoicerRejected::withCode('54'));

    app()->forgetInstance(FiscalIssuance::class);

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    app(FiscalIssuance::class)->issueFor($documentId);
    app(FiscalIssuance::class)->issueFor($documentId);

    expect(DB::table('fiscal_documents')->value('state'))->toBe('failed')
        ->and(DB::table('fiscal_document_attempts')->count())->toBe(1);
});

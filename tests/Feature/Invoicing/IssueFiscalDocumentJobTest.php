<?php

declare(strict_types=1);

use App\Modules\Invoicing\Application\IssueFiscalDocument;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedInvoicer;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Specifikáció 13.2: a kiállítás SAJÁT soron fut, és nem a véglegesítés
 * kérésében.
 *
 * Ez nem teljesítménykérdés. A számlázó egy külső szolgáltató; ha a
 * véglegesítés megvárná, akkor a szolgáltató kimaradása a bevételt állítaná
 * meg — a tizenharmadik fejezet első mondata pont ezt tiltja. A sor a
 * mechanizmus, ami a két életciklust szétválasztja.
 */
beforeEach(function () {
    Storage::fake('local');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    DB::table('invoicer_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'null',
        'active' => true, 'display_name' => 'Teszt', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

it('a véglegesített bizonylat kiállítást INDÍT, de nem vár rá', function () {
    Queue::fake();

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    Event::dispatch(new OutboxEvent(
        name: 'billing_document.finalized',
        // Ugyanaz az alak, amit a Billing valóban küld: a ledger listener is
        // erre az eseményre ül, és egy hiányos payload ott áll meg.
        payload: [
            'billing_document_id' => $documentId,
            'total_minor' => 12_700,
            'tax_minor' => 2_700,
            'currency' => 'HUF',
        ],
        id: (string) Str::uuid(),
        tenantId: $this->tenant->id,
    ));

    Queue::assertPushed(
        IssueFiscalDocument::class,
        fn (IssueFiscalDocument $job): bool => $job->billingDocumentId === $documentId
            && $job->tenantId === $this->tenant->id
    );
});

it('más esemény nem indít számlázást', function () {
    Queue::fake();

    Event::dispatch(new OutboxEvent(
        name: 'payment.succeeded',
        payload: ['billing_document_id' => (string) Str::uuid()],
        tenantId: $this->tenant->id,
    ));

    Queue::assertNothingPushed();
});

it('a saját sorára megy, nem a közösre', function () {
    // Egy havi riport vagy egy levélküldés nem állhat egy számla elé, és a
    // számla sem egy fizetési értesítés elé.
    $job = new IssueFiscalDocument('t', 'd', Mode::Test);

    expect($job->queue)->toBe('invoicing')
        ->and(IssueFiscalDocument::QUEUE)->toBe('invoicing');
});

it('a bérlőt a munka viszi magával', function () {
    // A worker nem kérésben fut: ha a job nem kötné be a bérlőt, a sor a
    // RLS-en akadna el — vagy ami rosszabb, az előző job bérlőjeként futna.
    app()->instance(Invoicer::class, new ScriptedInvoicer(
        fn () => new FiscalDocumentResult(
            externalId: 'JOB-1',
            number: 'JOB-1',
            kind: FiscalDocumentKind::Invoice,
            isFiscal: true,
            pdf: null,
            navStatus: 'reported',
        ),
        fn () => new PdfResult('%PDF-1.4'),
    ));
    app()->forgetInstance(FiscalIssuance::class);

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    // Ahogy a workerben: semmi nincs bekötve.
    $this->context->forget();

    app()->call([new IssueFiscalDocument($this->tenant->id, $documentId, Mode::Test), 'handle']);

    $this->context->bind($this->tenant->id, Mode::Test);

    /** @var object{state: string, number: string} $row */
    $row = DB::table('fiscal_documents')->where('billing_document_id', $documentId)->first();

    expect($row->state)->toBe('issued')
        ->and($row->number)->toBe('JOB-1');
});

it('és utána NEM hagyja bekötve', function () {
    // Egy worker túléli a jobot. A bekötve felejtett bérlő a következő munka
    // csendes adatszivárgása.
    app()->instance(Invoicer::class, new ScriptedInvoicer(
        fn () => throw new RuntimeException('mindegy'),
        fn () => new PdfResult('%PDF'),
    ));
    app()->forgetInstance(FiscalIssuance::class);

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $this->context->forget();

    try {
        app()->call([new IssueFiscalDocument($this->tenant->id, $documentId, Mode::Test), 'handle']);
    } catch (RuntimeException) {
        // A hiba a soré; itt az utána maradó állapot a kérdés.
    }

    expect($this->context->has())->toBeFalse();
});

it('a várakozás nő, de van teteje', function () {
    $backoff = (new IssueFiscalDocument('t', 'd', Mode::Test))->backoff();

    expect($backoff)->not->toBeEmpty();

    $previous = 0;
    foreach ($backoff as $seconds) {
        expect($seconds)->toBeGreaterThanOrEqual($previous)
            ->and($seconds)->toBeLessThanOrEqual((int) config('ventpay.invoicing.retry_ceiling_seconds'));
        $previous = $seconds;
    }

    // Ahányszor a queue próbálkozik, annyiszor kérdezünk — és a
    // max_attempts a dokumentum sorára is ugyanezt a határt teszi.
    expect((new IssueFiscalDocument('t', 'd', Mode::Test))->tries)
        ->toBeLessThanOrEqual((int) config('ventpay.invoicing.max_attempts'));
});

it('a feladás nyomot hagy', function () {
    Log::spy();

    (new IssueFiscalDocument('t-1', 'd-1', Mode::Test))->failed(new RuntimeException('a szolgáltató nem válaszol'));

    Log::shouldHaveReceived('error')->withArgs(
        fn (string $message): bool => str_contains($message, 'fiscal')
    );
});

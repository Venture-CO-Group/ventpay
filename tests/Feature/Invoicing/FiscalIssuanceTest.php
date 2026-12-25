<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Contracts\Issuers;
use App\Modules\Invoicing\Domain\InvoicerRejected;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Domain\Issuing\Issuer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedInvoicer;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Specifikáció 13.2: a bizonylat véglegesítése fiskális kiállítást INDÍT, de
 * nem vár rá. A kettő külön életciklus — egy szolgáltatói kimaradás nem
 * állíthatja meg a bevételt, és egy kártyahiba nem hagyhat számlázatlan
 * teljesítést.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->accountId = (string) Str::uuid();

    DB::table('invoicer_accounts')->insert([
        'id' => $this->accountId, 'tenant_id' => $this->tenant->id, 'provider' => 'null',
        'active' => true, 'display_name' => 'Teszt', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->issuance = app(FiscalIssuance::class);
});

/**
 * Egy invoicer, ami azt teszi, amit mondunk neki.
 */
function invoicer_that(callable $behaviour): void
{
    app()->instance(Invoicer::class, new ScriptedInvoicer(
        onIssue: fn ($request) => $behaviour($request),
        onFetchPdf: fn (): PdfResult => new PdfResult('%PDF-1.4'),
    ));

    app()->forgetInstance(FiscalIssuance::class);
    test()->issuance = app(FiscalIssuance::class);
}

function issued_result(string $number = '2026-A-1'): FiscalDocumentResult
{
    return new FiscalDocumentResult(
        externalId: $number,
        number: $number,
        kind: FiscalDocumentKind::Invoice,
        isFiscal: true,
        pdf: new PdfResult('%PDF-1.4 teszt'),
        navStatus: 'reported',
    );
}

it('a sikeres kiállítás sorszámmal és NAV-státusszal rögzül', function () {
    invoicer_that(fn () => issued_result());

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $id = $this->issuance->issueFor($documentId);

    /** @var object{state: string, number: string, external_id: string, nav_status: string} $row */
    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->state)->toBe('issued')
        ->and($row->number)->toBe('2026-A-1')
        ->and($row->external_id)->toBe('2026-A-1')
        // Amit a szolgáltató mondott, szó szerint. ventPay nem hív NAV-ot.
        ->and($row->nav_status)->toBe('reported');
});

it('a kibocsátó feloldása a szolgáltatói hívás ELŐTT történik: konfigurációs hiba után nem marad kiállított, de itt rögzítetlen bizonylat', function () {
    $calls = 0;
    invoicer_that(function () use (&$calls) {
        $calls++;

        return issued_result();
    });

    // The issuer cannot be resolved (a configuration error).
    app()->instance(Issuers::class, new class implements Issuers
    {
        public function forTenant(string $tenantId): Issuer
        {
            throw new InvalidArgumentException('No issuer is configured.');
        }

        public function current(): Issuer
        {
            throw new InvalidArgumentException('No issuer is configured.');
        }
    });
    app()->forgetInstance(FiscalIssuance::class);
    $this->issuance = app(FiscalIssuance::class);

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    expect(fn () => $this->issuance->issueFor($documentId))->toThrow(InvalidArgumentException::class);

    $row = DB::table('fiscal_documents')->where('billing_document_id', $documentId)->first();

    // The provider was never asked, so no number exists there that is not
    // recorded here; the row is still retryable (not issued, not claimed).
    expect($calls)->toBe(0)
        ->and($row->state)->not->toBe('issued')
        ->and($row->number)->toBeNull()
        ->and($row->claimed_at)->toBeNull();
});

it('a kiállítás rögzíti a kibocsátó nevét és a fizetési határidőt — a számla saját adata, nem a mai konfiguráció', function () {
    config()->set('ventpay.invoicing.szamlazz.payment_terms_days', 14);
    $request = null;
    invoicer_that(function (IssueInvoiceRequest $given) use (&$request) {
        $request = $given;

        return issued_result();
    });

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $id = $this->issuance->issueFor($documentId);

    config()->set('ventpay.invoicing.szamlazz.payment_terms_days', 99);

    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->issuer_name)->toBe(app(Issuers::class)->current()->name)
        ->and($row->due_on)->toBe($request->dueDate);
});

it('MINDEN kísérlet sort hagy — a sikeres is', function () {
    invoicer_that(fn () => issued_result());

    $id = $this->issuance->issueFor($this->createBillingDocument($this->tenant->id, withTaxDetermination: true));

    /** @var object{attempt: int, outcome: string, payload_digest: string} $attempt */
    $attempt = DB::table('fiscal_document_attempts')->where('fiscal_document_id', $id)->first();

    expect((int) $attempt->attempt)->toBe(1)
        ->and($attempt->outcome)->toBe('issued')
        ->and($attempt->payload_digest)->toHaveLength(64);
});

it('a KIMARADÁS pending állapotban hagyja, és újrapróbálható', function () {
    // A szolgáltató nem válaszol: a dokumentum vár, a kulcs ugyanaz marad.
    invoicer_that(fn () => throw InvoicerUnavailable::because('teszt'));

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    // A kimaradás a HÍVÓRA száll vissza — élesben a sorra, ami újrapróbálja.
    // Lenyelve a job sikerrel zárna, és a sor örökre pending maradna.
    $id = null;
    try {
        $this->issuance->issueFor($documentId);
    } catch (InvoicerUnavailable) {
        $id = DB::table('fiscal_documents')->where('billing_document_id', $documentId)->value('id');
    }

    expect($id)->not->toBeNull();

    /** @var object{state: string, attempts: int, number: ?string} $row */
    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->state)->toBe('pending')
        ->and((int) $row->attempts)->toBe(1)
        ->and($row->number)->toBeNull();

    // Másodszorra sikerül — UGYANAZ a sor, ugyanaz a kulcs.
    invoicer_that(fn () => issued_result());

    expect($this->issuance->issueFor($documentId))->toBe($id);

    expect(DB::table('fiscal_documents')->where('id', $id)->value('state'))->toBe('issued')
        ->and(DB::table('fiscal_document_attempts')->where('fiscal_document_id', $id)->count())->toBe(2);
});

it('az ELUTASÍTÁS failed állapotba visz, és NEM próbálja újra', function () {
    // A szolgáltató megértette és visszautasította: ugyanazt küldve ugyanazt
    // kapnánk. A dokumentum emberre vár, nem újabb körre.
    invoicer_that(fn () => throw InvoicerRejected::withCode('54'));

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $id = $this->issuance->issueFor($documentId);

    /** @var object{state: string, last_error_code: string} $row */
    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->state)->toBe('failed')
        ->and($row->last_error_code)->toBe('54');

    // Újrahívva sem próbálkozik: a failed nem pending.
    invoicer_that(fn () => throw new RuntimeException('ezt nem szabad meghívni'));

    expect($this->issuance->issueFor($documentId))->toBe($id);
    expect(DB::table('fiscal_document_attempts')->where('fiscal_document_id', $id)->count())->toBe(1);
});

it('a MÁR KIÁLLÍTOTT bizonylatot nem állítja ki újra', function () {
    invoicer_that(fn () => issued_result());

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $id = $this->issuance->issueFor($documentId);

    invoicer_that(fn () => throw new RuntimeException('ezt nem szabad meghívni'));

    expect($this->issuance->issueFor($documentId))->toBe($id);
    expect(DB::table('fiscal_documents')->count())->toBe(1);
});

it('az idempotencia-kulcs a BIZONYLATBÓL származik, nem véletlenből', function () {
    // Egy megismételt job ugyanazt a kulcsot küldi, tehát a szolgáltató a
    // meglévő számlát adja vissza — nem állít ki egy másodikat.
    $keys = [];

    invoicer_that(function (IssueInvoiceRequest $request) use (&$keys) {
        $keys[] = $request->idempotencyKey;

        throw InvoicerUnavailable::because('teszt');
    });

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    foreach ([1, 2] as $ignored) {
        try {
            $this->issuance->issueFor($documentId);
        } catch (InvoicerUnavailable) {
        }
    }

    // A VALÓDI állítás: a kulcs a bizonylatból számolódik. Az, hogy a két
    // hívás ugyanazt látja, egy véletlen UUID mellett is igaz lenne — a
    // második hívás ugyanabból a sorból olvassa vissza.
    expect($keys)->toBe([
        'fiscal:invoice:'.$documentId,
        'fiscal:invoice:'.$documentId,
    ]);
});

it('a kiállítás NEM blokkolja a fizetést — a bizonylat állapota változatlan', function () {
    // Spec 13.2 kritikus szabálya. A fiskális kudarc a fiskális táblában marad.
    invoicer_that(fn () => throw InvoicerRejected::withCode('54'));

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $before = DB::table('billing_documents')->where('id', $documentId)->value('status');

    $this->issuance->issueFor($documentId);

    expect(DB::table('billing_documents')->where('id', $documentId)->value('status'))->toBe($before);
});

it('aktív invoicer fiók nélkül nem kezd bele', function () {
    DB::table('invoicer_accounts')->where('id', $this->accountId)->update(['active' => false]);

    invoicer_that(fn () => throw new RuntimeException('ezt nem szabad meghívni'));

    expect(fn () => $this->issuance->issueFor($this->createBillingDocument($this->tenant->id, withTaxDetermination: true)))
        ->toThrow(RuntimeException::class);

    expect(DB::table('fiscal_documents')->count())->toBe(0);
});

it('vevő NÉV nélkül nem kér számlát', function () {
    // Üres névvel a szolgáltató elutasít, az elutasítást pedig sosem próbáljuk
    // újra — a dokumentum failed állapotban ülne egy olyan hibakóddal, ami
    // ránk mutat, nem rájuk.
    invoicer_that(fn () => throw new RuntimeException('ezt nem szabad meghívni'));

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');

    DB::table('customers')->where('id', $customerId)->update(['name' => '  ']);

    expect(fn () => $this->issuance->issueFor($documentId))
        ->toThrow(RuntimeException::class, 'needs a buyer');
});

it('UTÓLAG számlázott periódusnál a TELJESÍTÉS dátuma a periódus utolsó napja a bérlő naptárában', function () {
    // Egy augusztusban kiállított, júliusi periódusra szóló bizonylat
    // júliusban teljesült. A teljesítési dátum adóügyi állítás — és ugyanaz a
    // nap, amire az adókulcsot kérdeztük (PR #63: a kettő eltérhetett). A
    // periódus félig nyitott, [kezdet, vég), tehát az utolsó nap a vég előtti.
    $seen = null;

    invoicer_that(function (IssueInvoiceRequest $request) use (&$seen) {
        $seen = $request->fulfilmentDate;

        return issued_result();
    });

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    DB::table('billing_documents')->where('id', $documentId)->update([
        'period_start' => '2026-07-01 00:00:00+02', 'period_end' => '2026-08-01 00:00:00+02',
        'created_at' => '2026-08-03 09:00:00+02',
    ]);

    $this->issuance->issueFor($documentId);

    expect($seen)->toBe('2026-07-31');
});

it('ELŐRE számlázott periódusnál a TELJESÍTÉS dátuma a kiállítás napja, nem a periódus vége (#119 d)', function () {
    // Tulajdonosi döntés (2026-10-15, B4): az előre kiállított előfizetési
    // számla teljesítési napja a kiállítás napja. A periódus vége egy
    // hónappal későbbi teljesítést és fizetési határidőt mondana.
    $seen = null;
    $due = null;

    invoicer_that(function (IssueInvoiceRequest $request) use (&$seen, &$due) {
        $seen = $request->fulfilmentDate;
        $due = $request->dueDate;

        return issued_result();
    });

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    // A bérlő naptárában már 10-e van, UTC-ben még 9-e: a nap a bérlőé.
    DB::table('billing_documents')->where('id', $documentId)->update([
        'period_start' => '2026-10-09 22:30:00+00', 'period_end' => '2026-11-09 23:30:00+00',
        'created_at' => '2026-10-09 22:30:00+00',
    ]);

    $this->issuance->issueFor($documentId);

    expect($seen)->toBe('2026-10-10')
        ->and($due)->toBe('2026-10-10');
});

it('a NAV-státusz a szolgáltatóé — nem a mienk', function () {
    // A hatodik tiltás pereme: a ventPay nem hív NAV-ot, tehát nem is tudhat
    // róla semmit. Amit a sor tart, az a szolgáltató szava, szó szerint.
    invoicer_that(fn () => new FiscalDocumentResult(
        externalId: 'X-1',
        number: 'X-1',
        kind: FiscalDocumentKind::Invoice,
        isFiscal: true,
        pdf: null,
        navStatus: 'pending',
    ));

    $id = $this->issuance->issueFor($this->createBillingDocument($this->tenant->id, withTaxDetermination: true));

    expect(DB::table('fiscal_documents')->where('id', $id)->value('nav_status'))->toBe('pending');
});

it('a NEM FISKÁLIS bizonylat nem állíthat NAV-státuszt', function () {
    // A null driver számai nem bizonylatok. Ha a sor mégis „bejelentve"
    // státuszt hordozna, minden későbbi olvasó — admin, riport — valódinak
    // látná.
    invoicer_that(fn () => new FiscalDocumentResult(
        externalId: 'NULL-1',
        number: 'NULL-INV-1',
        kind: FiscalDocumentKind::Invoice,
        isFiscal: false,
        pdf: null,
        navStatus: 'reported',
    ));

    expect(fn () => $this->issuance->issueFor($this->createBillingDocument($this->tenant->id, withTaxDetermination: true)))
        ->toThrow(QueryException::class);
});

it('a sor megmondja, hogy a bizonylat FISKÁLIS-E', function () {
    invoicer_that(fn () => issued_result());

    $id = $this->issuance->issueFor($this->createBillingDocument($this->tenant->id, withTaxDetermination: true));

    expect((bool) DB::table('fiscal_documents')->where('id', $id)->value('is_fiscal'))->toBeTrue();
});

it('a kiállítás AUDITBA kerül, a saját nevén', function () {
    invoicer_that(fn () => issued_result('2026-A-77'));

    $id = $this->issuance->issueFor($this->createBillingDocument($this->tenant->id, withTaxDetermination: true));

    expect(DB::table('audit_logs')->where('resource_id', $id)->value('action'))
        ->toBe('fiscal_document.issued');
});

it('a KIMARADÁS kísérlete nem „elutasítva" — a kettő mást jelent', function () {
    // „Nem tudjuk, kiállította-e" ≠ „nemet mondott". Pont ezért van a tábla.
    invoicer_that(fn () => throw InvoicerUnavailable::because('teszt'));

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    try {
        $this->issuance->issueFor($documentId);
    } catch (InvoicerUnavailable) {
    }

    expect(DB::table('fiscal_document_attempts')->value('outcome'))->toBe('unknown');
});

it('a DIGEST a kérés TARTALMÁRÓL szól — nem a bizonylat azonosítójáról', function () {
    // Két KÜLÖNBÖZŐ bizonylattal mérve ez tautológia: a hivatkozás és a kulcs
    // is a bizonylat azonosítójából jön, tehát a két digest akkor is eltér, ha
    // a vevő neve és az összeg egyáltalán nincs benne. Ugyanaz a bizonylat
    // kell, két kísérlet között megváltozott tartalommal.
    invoicer_that(fn () => throw InvoicerUnavailable::because('teszt'));

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $customerId = DB::table('billing_documents')->where('id', $documentId)->value('customer_id');

    try {
        $this->issuance->issueFor($documentId);
    } catch (InvoicerUnavailable) {
    }

    DB::table('customers')->where('id', $customerId)->update(['name' => 'Másik Név Kft.']);

    try {
        $this->issuance->issueFor($documentId);
    } catch (InvoicerUnavailable) {
    }

    $digests = DB::table('fiscal_document_attempts')->orderBy('attempt')->pluck('payload_digest')->all();

    expect($digests)->toHaveCount(2)
        ->and($digests[0])->not->toBe($digests[1]);
});

it('a szolgáltató üzenete RÖVIDÍTVE kerül a kísérletsorba', function () {
    // Az oszlop 200 karakter, és egy hosszú szolgáltatói szöveg különben az
    // insertet buktatná — a kísérlet nyoma veszne el, pont amikor kell.
    invoicer_that(fn () => throw new InvoicerRejected('54', str_repeat('hosszú indoklás ', 60)));

    $this->issuance->issueFor($this->createBillingDocument($this->tenant->id, withTaxDetermination: true));

    // Karakterben mérve, mert az oszlop is abban van — és mert a rövidítés
    // többbájtos szövegen a bájtszámot nem tartja.
    expect(mb_strlen((string) DB::table('fiscal_document_attempts')->value('error_message')))
        ->toBeLessThanOrEqual(200);
});

it('a kiállításból `invoice.issued` esemény lesz az outboxban, a bizonylat számával (#120)', function () {
    invoicer_that(fn () => issued_result('2026-A-120'));
    $document = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    $id = $this->issuance->issueFor($document);

    $events = DB::table('outbox_events')->where('name', 'invoice.issued')->get();
    expect($events)->toHaveCount(1);

    $payload = json_decode((string) $events[0]->payload, true);
    expect($payload['fiscal_document_id'])->toBe($id)
        ->and($payload['billing_document_id'])->toBe($document)
        ->and($payload['number'])->toBe('2026-A-120')
        ->and($payload['kind'])->toBe('invoice')
        ->and($payload['is_fiscal'])->toBeTrue()
        ->and($payload)->toHaveKeys(['customer_id', 'total_minor', 'currency', 'issued_at', 'customer_ref'])
        ->and($payload['total_minor'])->toBeInt();
});

it('a megismételt kiállítás nem küld második `invoice.issued`-ot', function () {
    invoicer_that(fn () => issued_result('2026-A-121'));
    $document = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    $this->issuance->issueFor($document);
    $this->issuance->issueFor($document);

    expect(DB::table('outbox_events')->where('name', 'invoice.issued')->count())->toBe(1);
});

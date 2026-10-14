<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Infrastructure\DatabaseCustomers;
use App\Modules\Invoicing\Application\IssueFiscalDocument;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Domain\IssuanceInFlight;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\CustomersWithHook;
use Tests\Doubles\ScriptedInvoicer;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Egy teljesítésre EGY számla — akkor is, ha a vonal megszakadt.
 *
 * A negyedik tiltás azt mondja ki a fizetésre, ami itt a számlázásra igaz: a
 * szolgáltató válaszának hiánya nem információ. Egy harminc másodperces
 * időtúllépés után a számla lehet, hogy kiállt, és a rendszer nem tudja. Aki
 * ilyenkor egyszerűen újraküldi a kérést, az a szolgáltató jóindulatára bízza,
 * hogy nem lesz belőle két valódi, NAV-hoz bejelentett számla.
 *
 * Az idempotencia-kulcs kimegy — de hogy ez a szolgáltató deduplikál-e rá,
 * nyitott kérdés (#3). Amit a ventPay a SAJÁT kezében tart: VISSZAKÉRDEZ,
 * mielőtt újra kérne.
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

function reissue_result(string $number): FiscalDocumentResult
{
    return new FiscalDocumentResult(
        externalId: $number,
        number: $number,
        kind: FiscalDocumentKind::Invoice,
        isFiscal: true,
        pdf: null,
        navStatus: 'reported',
    );
}

function reissue_invoicer(ScriptedInvoicer $invoicer): ScriptedInvoicer
{
    app()->instance(Invoicer::class, $invoicer);
    app()->forgetInstance(FiscalIssuance::class);

    return $invoicer;
}

it('a kimaradás UTÁN visszakérdez, és nem kér második számlát', function () {
    // Az első kérés időtúllépéssel halt meg — de a szolgáltatónál kiállt.
    $invoicer = reissue_invoicer(new ScriptedInvoicer(
        fn () => throw InvoicerUnavailable::because('időtúllépés'),
        fn () => new PdfResult('%PDF-1.4'),
        fn (string $reference): ?FiscalDocumentResult => reissue_result('2026-A-100'),
    ));

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    try {
        app(FiscalIssuance::class)->issueFor($documentId);
    } catch (InvoicerUnavailable) {
        // Az első kör kimaradással zár, és ezt a sorra bízza.
    }

    app(FiscalIssuance::class)->issueFor($documentId);

    /** @var object{state: string, number: string} $row */
    $row = DB::table('fiscal_documents')->where('billing_document_id', $documentId)->first();

    expect($row->state)->toBe('issued')
        ->and($row->number)->toBe('2026-A-100')
        // A lényeg: a MÁSODIK körben nem kértünk új számlát. Ha kértünk volna,
        // két valódi bizonylat állna egy teljesítésre.
        ->and($invoicer->issueCalls)->toBe(1)
        ->and($invoicer->lookups)->toBe(1);
});

it('ha a szolgáltatónál sincs, akkor kér — a visszakérdezés nem bénítja meg', function () {
    $issued = false;

    $invoicer = reissue_invoicer(new ScriptedInvoicer(
        function () use (&$issued) {
            if (! $issued) {
                $issued = true;
                throw InvoicerUnavailable::because('időtúllépés');
            }

            return reissue_result('2026-A-101');
        },
        fn () => new PdfResult('%PDF-1.4'),
        fn (): ?FiscalDocumentResult => null,
    ));

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    try {
        app(FiscalIssuance::class)->issueFor($documentId);
    } catch (InvoicerUnavailable) {
    }

    app(FiscalIssuance::class)->issueFor($documentId);

    expect(DB::table('fiscal_documents')->where('billing_document_id', $documentId)->value('state'))
        ->toBe('issued')
        ->and($invoicer->issueCalls)->toBe(2)
        ->and($invoicer->lookups)->toBe(1);
});

it('az ELSŐ kérés előtt nem kérdez vissza — nincs mit keresni', function () {
    // A visszakérdezés egy hívás a szolgáltatóhoz. Az első kísérlet előtt
    // biztosan nincs mit találni, és minden számla dupla hívása felesleges
    // terhelés a szolgáltatón.
    $invoicer = reissue_invoicer(new ScriptedInvoicer(
        fn () => reissue_result('2026-A-102'),
        fn () => new PdfResult('%PDF-1.4'),
        fn (): ?FiscalDocumentResult => null,
    ));

    app(FiscalIssuance::class)->issueFor($this->createBillingDocument($this->tenant->id, withTaxDetermination: true));

    expect($invoicer->lookups)->toBe(0)
        ->and($invoicer->issueCalls)->toBe(1);
});

it('két EGYIDEJŰ belépés ugyanarra a bizonylatra EGY számlát kér', function () {
    // A valódi eset: a véglegesítés eseménye kétszer jut el a sorra, vagy egy
    // kézi újraindítás fut bele egy már futó jobba. A szolgáltatói hívás
    // UTÁNI unique index nem véd — az már a második számla után robban.
    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $reentered = false;

    $invoicer = reissue_invoicer(new ScriptedInvoicer(
        function () use (&$reentered, $documentId) {
            if (! $reentered) {
                $reentered = true;

                // Amíg az első hívás a szolgáltatónál jár, belép a második —
                // és megáll, ahelyett hogy egy második számlát kérne.
                try {
                    app(FiscalIssuance::class)->issueFor($documentId);
                } catch (IssuanceInFlight) {
                }
            }

            return reissue_result('2026-A-'.random_int(1000, 9999));
        },
        fn () => new PdfResult('%PDF-1.4'),
        fn (): ?FiscalDocumentResult => null,
    ));

    app(FiscalIssuance::class)->issueFor($documentId);

    expect($invoicer->issueCalls)->toBe(1)
        ->and(DB::table('fiscal_documents')->where('billing_document_id', $documentId)->count())->toBe(1);
});

it('a kimaradás a SORRA száll vissza — különben nincs újrapróbálás', function () {
    // A job az egyetlen hívó élesben. Ha az issueFor lenyeli a kimaradást és
    // normálisan visszatér, a job sikerrel zár, a queue nem próbálja újra, és
    // a bizonylat örökre pending marad — miközben a tries, a backoff és a
    // RetrySchedule mind halott kód.
    reissue_invoicer(new ScriptedInvoicer(
        fn () => throw InvoicerUnavailable::because('a szolgáltató hallgat'),
        fn () => new PdfResult('%PDF'),
        fn (): ?FiscalDocumentResult => null,
    ));

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $job = new IssueFiscalDocument($this->tenant->id, $documentId, Mode::Test);

    expect(fn () => app()->call([$job, 'handle']))->toThrow(InvoicerUnavailable::class);

    expect(DB::table('fiscal_documents')->where('billing_document_id', $documentId)->value('state'))
        ->toBe('pending');
});

it('a FELADOTT dokumentum viszont nem száll vissza a sorra', function () {
    // A küszöb fölött nincs mit újrapróbálni: a queue-nak sikerrel kell
    // zárnia, különben a feladott sor a failed_jobs táblát tölti.
    reissue_invoicer(new ScriptedInvoicer(
        fn () => throw InvoicerUnavailable::because('a szolgáltató hallgat'),
        fn () => new PdfResult('%PDF'),
        fn (): ?FiscalDocumentResult => null,
    ));

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $max = (int) config('ventpay.invoicing.max_attempts');
    $job = new IssueFiscalDocument($this->tenant->id, $documentId, Mode::Test);

    for ($i = 1; $i < $max; $i++) {
        try {
            app()->call([$job, 'handle']);
        } catch (InvoicerUnavailable) {
        }
    }

    // Az utolsó kísérlet feladja, és NEM dob.
    app()->call([$job, 'handle']);

    expect(DB::table('fiscal_documents')->where('billing_document_id', $documentId)->value('state'))
        ->toBe('abandoned');
});

it('ugyanarra a bizonylatra egyszerre egy job áll sorban', function () {
    $job = new IssueFiscalDocument('t-1', 'bd-1', Mode::Test);

    expect($job)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($job->uniqueId())->toContain('bd-1')
        // A bérlő is benne: két bérlő azonos azonosítójú bizonylata két munka.
        ->and($job->uniqueId())->toContain('t-1');
});

it('a bérlet nem ragadhat be egy váratlan hibán', function () {
    // A javítás visszahozhatja azt, amit megszüntetett: ha a bérlet bent marad
    // egy nem várt kivétel után, a következő kör nem tudja megszerezni, és a
    // bizonylat ÖRÖKRE pending lesz — nulla kísérletsorral, üres hibakóddal,
    // egyetlen logsor nélkül. Ez a legrosszabb elérhető kudarc.
    $failing = true;

    reissue_invoicer(new ScriptedInvoicer(
        function () use (&$failing) {
            if ($failing) {
                throw new InvalidArgumentException('a deviza kitevője nem egyezik');
            }

            return reissue_result('2026-A-200');
        },
        fn () => new PdfResult('%PDF-1.4'),
        fn (): ?FiscalDocumentResult => null,
    ));

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    try {
        app(FiscalIssuance::class)->issueFor($documentId);
    } catch (InvalidArgumentException) {
        // A hiba a hívóra száll — a bérletnek viszont fel kell szabadulnia.
    }

    expect(DB::table('fiscal_documents')->where('billing_document_id', $documentId)->value('claimed_at'))
        ->toBeNull();

    // És a következő kör tényleg tud dolgozni.
    $failing = false;
    app(FiscalIssuance::class)->issueFor($documentId);

    expect(DB::table('fiscal_documents')->where('billing_document_id', $documentId)->value('state'))
        ->toBe('issued');
});

it('az elvesztett igénylés NEM csendes siker', function () {
    // Ha a vesztes belépő normálisan tér vissza, a queue elvégzettnek könyveli
    // a munkát. A bizonylat ilyenkor senki dolga: az egyik hívó feladta, a
    // másik meghalt.
    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $inner = null;

    reissue_invoicer(new ScriptedInvoicer(
        function () use (&$inner, $documentId) {
            if ($inner === null) {
                $inner = false;
                try {
                    app(FiscalIssuance::class)->issueFor($documentId);
                    $inner = 'visszatért';
                } catch (IssuanceInFlight) {
                    $inner = 'dobott';
                }
            }

            return reissue_result('2026-A-201');
        },
        fn () => new PdfResult('%PDF-1.4'),
        fn (): ?FiscalDocumentResult => null,
    ));

    app(FiscalIssuance::class)->issueFor($documentId);

    expect($inner)->toBe('dobott');
});

it('a bérlet rövidebb, mint az újrapróbálás alapideje', function () {
    // Két független env-változó, semmi nem köti őket. Ha a bérlet hosszabb, az
    // első újrapróbálás rendszerszerűen a bérleten belülre esik, és minden
    // kimaradás egy körrel többe kerül.
    $lease = (int) config('ventpay.invoicing.claim_lease_seconds');
    $base = (int) config('ventpay.invoicing.retry_base_seconds');

    // Egy kísérlet legfeljebb ennyi ideig tarthat: az adapter időkorlátja plus
    // a kapcsolódásé. A bérletnek ezt túl kell élnie, különben két hívó
    // dolgozhat egyszerre.
    expect($lease)->toBeGreaterThan(40)
        ->and($lease)->toBeLessThanOrEqual($base);
});

it('a MÁR KIÁLLÍTOTT soron nem szerez bérletet senki', function () {
    // A sor olvasása és az igénylés között a másik hívó kiállíthatta a
    // számlát. Az igénylésnek ezt észre kell vennie, különben a második hívó
    // egy már kiállított bizonylatra kér másodikat.
    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $issuedInside = false;

    reissue_invoicer(new ScriptedInvoicer(
        function () use (&$issuedInside, $documentId) {
            if (! $issuedInside) {
                $issuedInside = true;

                // A „másik hívó" végigviszi a kiállítást, mielőtt ez a hívás
                // befejeződne.
                DB::table('fiscal_documents')
                    ->where('billing_document_id', $documentId)
                    ->update([
                        'state' => 'issued',
                        'external_id' => 'MÁSIK-1',
                        'number' => 'MÁSIK-1',
                        'is_fiscal' => true,
                        'issued_at' => now(),
                        'claimed_at' => null,
                    ]);
            }

            return reissue_result('2026-A-202');
        },
        fn () => new PdfResult('%PDF-1.4'),
        fn (): ?FiscalDocumentResult => null,
    ));

    $invoicer = app(Invoicer::class);

    try {
        app(FiscalIssuance::class)->issueFor($documentId);
    } catch (IssuanceInFlight) {
    }

    // A második hívás egy kiállított sort talál: nem kér semmit.
    try {
        app(FiscalIssuance::class)->issueFor($documentId);
    } catch (IssuanceInFlight) {
    }

    expect($invoicer->issueCalls)->toBe(1)
        ->and(DB::table('fiscal_documents')->where('billing_document_id', $documentId)->value('number'))
        ->toBe('MÁSIK-1');
});

it('a sorban álló munka zárja LEJÁR — egy kilőtt worker nem zárja ki a bizonylatot örökre', function () {
    // ShouldBeUnique lejárat nélkül: a Laravel nulla élettartamú zárat vesz,
    // amit csak a job vége old fel. Egy SIGKILL után minden további dispatch
    // csendben eldobódik ugyanarra a bizonylatra.
    $job = new IssueFiscalDocument('t-1', 'bd-1', Mode::Test);

    expect($job->uniqueFor)->toBeGreaterThan(0);
});

it('a MÁSODIK sorszám sorba kerül, nem csak a naplóba', function () {
    // Ha két valódi szám létezik egy teljesítésre, a sztornózandó a második —
    // és a kísérlettábla az, amivel egy adóhatósági vitában védekezni lehet.
    // Egy Log::error kilencven nap múlva nincs meg.
    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    reissue_invoicer(new ScriptedInvoicer(
        function () use ($documentId) {
            DB::table('fiscal_documents')
                ->where('billing_document_id', $documentId)
                ->update([
                    'state' => 'issued', 'external_id' => 'ELSŐ', 'number' => 'ELSŐ',
                    'is_fiscal' => true, 'issued_at' => now(), 'claimed_at' => null,
                ]);

            return reissue_result('MÁSODIK');
        },
        fn () => new PdfResult('%PDF-1.4'),
        fn (): ?FiscalDocumentResult => null,
    ));

    try {
        app(FiscalIssuance::class)->issueFor($documentId);
    } catch (IssuanceInFlight) {
    }

    $attempt = DB::table('fiscal_document_attempts')->orderByDesc('attempt')->first();

    expect($attempt)->not->toBeNull()
        ->and((string) $attempt->error_code)->toBe('duplicate_number')
        ->and((string) $attempt->error_message)->toContain('MÁSODIK');

    // És az első szám a soron marad: a második nem írja felül.
    expect(DB::table('fiscal_documents')->where('billing_document_id', $documentId)->value('number'))
        ->toBe('ELSŐ');
});

it('a LEZÁRT sorra érkezett valódi sorszám sem vész el', function () {
    // A másik ág: a párhuzamos hívó elutasítást kapott, a sor `failed`. A mi
    // kérésünk viszont SIKERES volt — létezik egy valódi, NAV-hoz bejelentett
    // számla, amiről a sor szerint semmi nem tud. Ez a hatodik tiltás inverze:
    // nem kitalált szám, hanem elveszített.
    Log::spy();

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    reissue_invoicer(new ScriptedInvoicer(
        function () use ($documentId) {
            DB::table('fiscal_documents')
                ->where('billing_document_id', $documentId)
                ->update(['state' => 'failed', 'last_error_code' => '54', 'claimed_at' => null]);

            return reissue_result('VALÓDI-SZÁMLA');
        },
        fn () => new PdfResult('%PDF-1.4'),
        fn (): ?FiscalDocumentResult => null,
    ));

    try {
        app(FiscalIssuance::class)->issueFor($documentId);
    } catch (IssuanceInFlight) {
    }

    $attempt = DB::table('fiscal_document_attempts')->orderByDesc('attempt')->first();

    expect((string) $attempt->error_message)->toContain('VALÓDI-SZÁMLA')
        ->and((string) $attempt->error_message)->toContain('failed');

    // És a napló sem ugyanazt mondja, mint a két-szám esetre: ez másik baj.
    Log::shouldHaveReceived('error')->withArgs(
        fn (string $message): bool => str_contains($message, 'closed')
    );
});

it('a bérlet a worker kilövése ELŐTT nem járhat le', function () {
    // A helyesség hármas relációja: a supervisor a workert a bérlet lejárta
    // előtt lövi ki, tehát sosem lehet két élő hívó. A Horizon-időkorlát külön
    // fájlban él, és aki egyszer 90-re emeli — teljesen ésszerű reakció arra,
    // hogy „lassú a szolgáltató" —, az visszahozza a két párhuzamos hívást.
    $workerTimeout = (int) config('horizon.defaults.ventpay-invoicing.timeout');
    $lease = (int) config('ventpay.invoicing.claim_lease_seconds');
    $base = (int) config('ventpay.invoicing.retry_base_seconds');

    expect($workerTimeout)->toBeGreaterThan(40)
        ->and($workerTimeout)->toBeLessThan($lease)
        ->and($lease)->toBeLessThanOrEqual($base);
});

it('a KIÁLLÍTOTTÁ vált sorra nem szerez bérletet — az igénylés is nézi az állapotot', function () {
    // Az ablak a sor olvasása és az igénylés között van, és az U1-javítás
    // SZÉLESEBBRE tette: a kérés összeállítása két további adatbázis-körút.
    // Ha az igénylés nem nézné az állapotot, a második hívó egy közben
    // kiállított bizonylatra küldene kérést — és az a második valódi számla,
    // amit a recordIssued őre már csak JELENTENI tud, megelőzni nem.
    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    // A kérés összeállítása közben billen a sor: pontosan az az interleaving,
    // amit két külön kapcsolat állítana elő.
    hook_customers(function () use ($documentId): void {
        DB::table('fiscal_documents')
            ->where('billing_document_id', $documentId)
            ->update([
                'state' => 'issued', 'external_id' => 'KÖZBEN', 'number' => 'KÖZBEN',
                'is_fiscal' => true, 'issued_at' => now(), 'claimed_at' => null,
            ]);
    });

    $invoicer = reissue_invoicer(new ScriptedInvoicer(
        fn () => reissue_result('MÁSODIK'),
        fn () => new PdfResult('%PDF-1.4'),
        fn (): ?FiscalDocumentResult => null,
    ));

    app()->forgetInstance(FiscalIssuance::class);

    try {
        app(FiscalIssuance::class)->issueFor($documentId);
    } catch (IssuanceInFlight) {
    }

    // A szolgáltatót meg sem kérdeztük: a kiállított soron nincs mit igényelni.
    expect($invoicer->issueCalls)->toBe(0)
        ->and(DB::table('fiscal_documents')->where('billing_document_id', $documentId)->value('number'))
        ->toBe('KÖZBEN');
});

/**
 * A valódi Customers, egy beakasztott lépéssel — a kérés összeállítása közben.
 */
function hook_customers(Closure $during): void
{
    $inner = app(DatabaseCustomers::class);

    app()->instance(Customers::class, new CustomersWithHook($inner, $during));
    app()->forgetInstance(FiscalIssuance::class);
}

it('egy kísérletszám egyszer íródik — az igénylés a SZÁMLÁLÓRA is feltétel', function () {
    // A bérlet a párhuzamosságot sorosítja; a számláló-feltétel mást garantál:
    // hogy a beírt érték tényleg az olvasott+1. Enélkül elavult kísérletszám
    // íródna, és az ütközés a kísérlettábla unique indexén robbanna — a
    // szolgáltatói hívás UTÁN, pont amikor a nyomot rögzíteni kellene.
    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    $invoicer = reissue_invoicer(new ScriptedInvoicer(
        fn () => reissue_result('NEM-SZABADNA'),
        fn () => new PdfResult('%PDF'),
        fn (): ?FiscalDocumentResult => null,
    ));

    // Az első kör megnyitja a sort; a másodikban a számláló a kérés
    // összeállítása közben lép tovább — ahogy egy másik hívó léptetné.
    DB::table('fiscal_documents')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'billing_document_id' => $documentId,
        'invoicer_account_id' => DB::table('invoicer_accounts')->value('id'),
        'kind' => 'invoice',
        'state' => 'pending',
        'idempotency_key' => 'fiscal:invoice:'.$documentId,
        'attempts' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    hook_customers(function () use ($documentId): void {
        DB::table('fiscal_documents')
            ->where('billing_document_id', $documentId)
            ->update(['attempts' => 5]);
    });

    try {
        app(FiscalIssuance::class)->issueFor($documentId);
    } catch (IssuanceInFlight) {
    }

    // A szolgáltatót nem kérdeztük meg egy elavult kísérletszámmal.
    expect($invoicer->issueCalls)->toBe(0)
        ->and((int) DB::table('fiscal_documents')->where('billing_document_id', $documentId)->value('attempts'))
        ->toBe(5);
});

it('EGYMÁS UTÁNI kísérletek számozása folytonos', function () {
    reissue_invoicer(new ScriptedInvoicer(
        fn () => throw InvoicerUnavailable::because('teszt'),
        fn () => new PdfResult('%PDF'),
        fn (): ?FiscalDocumentResult => null,
    ));

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    foreach ([1, 2, 3] as $ignored) {
        try {
            app(FiscalIssuance::class)->issueFor($documentId);
        } catch (InvoicerUnavailable) {
        }
    }

    expect(DB::table('fiscal_document_attempts')->orderBy('attempt')->pluck('attempt')->all())
        ->toBe([1, 2, 3]);
});

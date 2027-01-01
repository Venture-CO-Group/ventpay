<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * What ventPay asked for, beside what Számlázz.hu answered
 * (HUMAN-QUEUE #62 (c)).
 *
 * A real `SzamlazzHuInvoicer`, faked at the HTTP boundary — not the
 * `ScriptedInvoicer` double the other issuance tests use, because the point
 * here is exactly the parsing this class added: `szamlanetto`/`szamlabrutto`
 * on the wire, turned into minor units on the row.
 */
beforeEach(function () {
    config()->set('ventpay.invoicing.driver', 'szamlazz');
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://szamlazz.example/szamla/');
    config()->set('ventpay.invoicing.szamlazz.allowed_hosts', ['szamlazz.example']);
    config()->set('ventpay.invoicing.szamlazz.agent_key', 'teszt-agent-kulcs');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Live);

    DB::table('invoicer_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'szamlazz',
        // The live world's account: these tests issue through the live key.
        'active' => true, 'livemode' => true, 'display_name' => 'Teszt', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->documents = app(BillingDocuments::class);
});

function szamlazz_success(string $number, ?string $netto, ?string $brutto): string
{
    $body = '<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz><sikeres>true</sikeres>'
        ."<szamlaszam>{$number}</szamlaszam>";

    if ($netto !== null) {
        $body .= "<szamlanetto>{$netto}</szamlanetto>";
    }

    if ($brutto !== null) {
        $body .= "<szamlabrutto>{$brutto}</szamlabrutto>";
    }

    return $body.'</xmlszamlavalasz>';
}

/**
 * Egy sikeres kiállítás vagy helyesbítés a PDF-letöltést IS elindítja
 * (`DatabaseFiscalIssuance::archivePdf()`) — egy második HTTP hívást minden
 * sikeres küldés után. Egy sima `Http::sequence()` ezt nem tudja: annyi
 * választ kellene push-olni, ahány küldés ÉS ahány letöltés történik, egy
 * olyan sorrendben, ami ennek a fájlnak nem a tárgya.
 *
 * Ehelyett a törzs `action-…` mezőneve mondja meg, melyik hívásról van szó: a
 * PDF-letöltésre egy `pdf` elem nélküli — tehát olvasható, de fájl nélküli —
 * válasz megy, amit `archivePdf()` figyelmeztetésként nyel el; minden más
 * hívás a megadott listából a SORÁN KÖVETKEZŐ választ kapja.
 *
 * @param  list<string>  $sendResponses  egy-egy válasz minden ÉLES küldésre,
 *                                       sorrendben — a PDF-letöltések nem
 *                                       számítanak bele
 */
function szamlazz_send_fake(array $sendResponses): void
{
    $seen = 0;

    Http::fake(['szamlazz.example/*' => function ($request) use (&$seen, $sendResponses) {
        if (str_contains((string) $request->body(), 'action-szamla_agent_pdf')) {
            return Http::response(szamlazz_success('PDF-IGNORED', null, null));
        }

        $body = $sendResponses[$seen] ?? $sendResponses[array_key_last($sendResponses)];
        $seen++;

        return Http::response($body);
    }]);
}

it('a KIÁLLÍTÁS sora az ELVÁRT összeget a bizonylatból írja, EUR-ban', function () {
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_success('2026-A-1', '100.00', '127.50'))]);

    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);
    DB::table('fx_rates')->insert([
        'id' => (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => '400.000000',
        'quote_date' => now('Europe/Budapest')->toDateString(), 'source' => config('ventpay.fx.provider'),
        'fetched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $documentId = $this->createFinalizableDocument($this->tenant->id, 12_700, 2_700, 'EUR');
    $this->documents->finalize($documentId);

    $id = app(FiscalIssuance::class)->issueFor($documentId);

    /** @var object $row */
    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect((int) $row->expected_net_minor)->toBe(10_000)
        ->and((int) $row->expected_vat_minor)->toBe(2_700)
        ->and((int) $row->expected_gross_minor)->toBe(12_700)
        ->and($row->amount_currency)->toBe('EUR')
        // A SZOLGÁLTATÓ válasza — "127.50" — 12750 fillérként.
        ->and((int) $row->reported_net_minor)->toBe(10_000)
        ->and((int) $row->reported_gross_minor)->toBe(12_750);
});

it('a KIÁLLÍTÁS sora forintban EGÉSZBEN tárolja a visszajelentett összeget', function () {
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_success('2026-A-2', '10000', '12700'))]);

    $documentId = $this->createFinalizableDocument($this->tenant->id, 12_700, 2_700, 'HUF');
    $this->documents->finalize($documentId);

    $id = app(FiscalIssuance::class)->issueFor($documentId);

    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->amount_currency)->toBe('HUF')
        ->and((int) $row->expected_gross_minor)->toBe(12_700)
        ->and((int) $row->reported_gross_minor)->toBe(12_700);
});

it('a MEGHIBÁSODOTT visszajelentett összeg null-ként kerül a sorra — a kiállítás attól még sikeres', function () {
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_success('2026-A-3', '10000', '12,7x'))]);

    $documentId = $this->createFinalizableDocument($this->tenant->id, 12_700, 2_700, 'HUF');
    $this->documents->finalize($documentId);

    $id = app(FiscalIssuance::class)->issueFor($documentId);

    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->state)->toBe('issued')
        ->and((int) $row->expected_gross_minor)->toBe(12_700)
        ->and($row->reported_gross_minor)->toBeNull()
        // A nettó olvasható maradt — az egyik mező hibája nem viszi el a
        // másikat.
        ->and((int) $row->reported_net_minor)->toBe(10_000);
});

it('a HIÁNYZÓ visszajelentett összeg is null a soron — nincs kiállítási hiba', function () {
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_success('2026-A-4', null, null))]);

    $documentId = $this->createFinalizableDocument($this->tenant->id, 12_700, 2_700, 'HUF');
    $this->documents->finalize($documentId);

    $id = app(FiscalIssuance::class)->issueFor($documentId);

    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->state)->toBe('issued')
        ->and((int) $row->expected_gross_minor)->toBe(12_700)
        ->and($row->reported_net_minor)->toBeNull()
        ->and($row->reported_gross_minor)->toBeNull();
});

it('a kérés ÉPÍTÉSE közbeni elutasítás nem ír elvárt összeget — a kérés maga sem született meg', function () {
    // A vevő nevének hiánya `request()` SAJÁT hívásában dől el — mielőtt a
    // `FiscalAmounts` egyáltalán létrejönne —, tehát ez a sor sosem jut el a
    // `recordExpectedAmounts()`-ig. Ez a NULA kontraszt ahhoz a másik
    // hasaláshoz képest, amit a szolgáltató saját nyelv-ellenőrzése okoz —
    // az a `perform()` claim UTÁN, az adapterben derül ki, amikorra az elvárt
    // összeg már a soron van (lásd a következő tesztet).
    Http::preventStrayRequests();

    $documentId = $this->createFinalizableDocument($this->tenant->id, 12_700, 2_700, 'HUF');
    $this->documents->finalize($documentId);
    $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
    DB::table('customers')->where('id', $customerId)->update(['name' => '  ']);

    expect(fn () => app(FiscalIssuance::class)->issueFor($documentId))->toThrow(RuntimeException::class);

    $row = DB::table('fiscal_documents')->where('billing_document_id', $documentId)->first();

    expect($row->state)->toBe('pending')
        ->and($row->expected_gross_minor)->toBeNull()
        ->and($row->amount_currency)->toBeNull();
});

it('a szolgáltató saját nyelv-ellenőrzésén elhasaló kísérlet MÁR viszi az elvárt összeget', function () {
    // Itt a `FiscalAmounts` már megvan — `recordExpectedAmounts()` a claim
    // ELŐTT fut —, és csak ez UTÁN derül ki a hívás közben, hogy a nyelv
    // kódja érvénytelen. Az elvárt összeg tehát a soron marad, jóváhagyás
    // nélkül is: pont ez teszi a #62 (c) ellenőrzést helyessé egy olyan
    // dokumentumra is, ami sosem jutott el a szolgáltatóig.
    config()->set('ventpay.invoicing.szamlazz.language', 'cs');

    $documentId = $this->createFinalizableDocument($this->tenant->id, 12_700, 2_700, 'HUF');
    $this->documents->finalize($documentId);

    expect(fn () => app(FiscalIssuance::class)->issueFor($documentId))->toThrow(RuntimeException::class);

    $row = DB::table('fiscal_documents')->where('billing_document_id', $documentId)->first();

    expect($row->state)->toBe('pending')
        ->and((int) $row->expected_gross_minor)->toBe(12_700)
        ->and($row->amount_currency)->toBe('HUF')
        ->and($row->reported_gross_minor)->toBeNull();
});

it('a HELYESBÍTŐ sora a JÓVÁÍRÁS összegét írja elvártként, és a szolgáltató válaszát jelentettként', function () {
    szamlazz_send_fake([
        szamlazz_success('2026-A-5', '10000', '12700'),
        szamlazz_success('2026-A-6', '3937', '5000'),
    ]);

    $documentId = $this->createFinalizableDocument($this->tenant->id, 12_700, 2_700, 'HUF');
    $this->documents->finalize($documentId);
    app(FiscalIssuance::class)->issueFor($documentId);

    $huf = new Currency('HUF', 0);
    $this->documents->credit($documentId, Money::of(5_000, $huf), 'Részleges visszatérítés', 'credit-1');
    $creditId = (string) DB::table('billing_document_credits')
        ->where('billing_document_id', $documentId)
        ->where('idempotency_key', 'credit-1')
        ->value('id');

    $id = app(FiscalIssuance::class)->correctFor($creditId);

    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->kind)->toBe('correction')
        // A helyesbítő a jóváírás (5000, 1063 áfa) összegét viszi elvártként —
        // nem az eredeti számla összegét.
        ->and((int) $row->expected_gross_minor)->toBe(5_000)
        ->and((int) $row->expected_vat_minor)->toBe(1_063)
        ->and($row->amount_currency)->toBe('HUF')
        ->and((int) $row->reported_gross_minor)->toBe(5_000);
});

it('a SZTORNÓ sora sem elvárt, sem jelentett összeget nem visz — nincs mit vinnie', function () {
    // Teljes visszatérítés → sztornó (spec 13.3): a sztornó nem állít
    // összeget, tehát a soron mindkét oszlop üres marad.
    szamlazz_send_fake([
        szamlazz_success('2026-A-7', '10000', '12700'),
        szamlazz_success('2026-A-8', null, null),
    ]);

    $documentId = $this->createFinalizableDocument($this->tenant->id, 12_700, 2_700, 'HUF');
    $this->documents->finalize($documentId);
    app(FiscalIssuance::class)->issueFor($documentId);

    $huf = new Currency('HUF', 0);
    $this->documents->credit($documentId, Money::of(12_700, $huf), 'Teljes visszatérítés', 'credit-full');
    $creditId = (string) DB::table('billing_document_credits')
        ->where('billing_document_id', $documentId)
        ->where('idempotency_key', 'credit-full')
        ->value('id');

    $id = app(FiscalIssuance::class)->correctFor($creditId);

    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->kind)->toBe('storno')
        ->and($row->expected_gross_minor)->toBeNull()
        ->and($row->reported_gross_minor)->toBeNull()
        ->and($row->amount_currency)->toBeNull();
});

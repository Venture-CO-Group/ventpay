<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\MerchantBillingDetails;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicers;
use App\Modules\Invoicing\Domain\InvoicerRejected;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantBuyer;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantInvoicerSettings;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantVatStatus;
use App\Modules\Invoicing\Infrastructure\MerchantInvoicerAdapters;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;
use App\Modules\Payments\Domain\MerchantPayment\PlatformFeeSchedule;
use App\Modules\Payments\Domain\MerchantPayment\RefundOrigin;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;
use Tests\Doubles\ScriptedInvoicer;
use Tests\Doubles\ScriptedMerchantAdapters;

uses(RebuildsSchemaWithoutTransaction::class, LoadsTaxRates::class);

/*
 * v1.36.0 (BACKLOG V7b-utó „megőrzés lejárta", HUMAN-QUEUE #152; tulajdonosi
 * döntés: a merchant-bizonylat életciklusa 10 év). A `retain_until` után a
 * bizonylat személyes adata megy: a vevő-pillanatkép (`buyer`) és a PDF; a
 * nem személyes váz (sorszám, fajta, összegek, kulcs) marad — a platform
 * `ventpay:prune-fiscal` mintája. A vendég vevőadat-sora (`merchant_fiscal_buyers`)
 * akkor megy, ha tíz éve nem frissült és egyetlen bizonylatának sem kell már.
 *
 * Owner-kapcsolaton fut (az alkalmazás-szerepnek nincs DELETE joga), bérlőnként
 * és világonként, a bérlő session-változójával: élesben a tulajdonos NEM
 * superuser, a FORCE RLS rá is vonatkozik. Tranzakció nélkül, mert az owner
 * kapcsolat a teszt tranzakcióját nem látná.
 */
const RP_KEY = 'merchant-agent-kulcs-0123456789-abcdefghij';
const RP_PROBE = 'ventpay_owner_probe';

beforeEach(function () {
    Http::preventStrayRequests();
    // M7.8b (ADR 0014): a merchant's agent key is sealed by the KMS; the double stands in for the ring.
    bind_in_memory_sealer();
    Storage::fake('local');
    config()->set('ventpay.invoicing.merchant.secrets_key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('ventpay.invoicing.merchant.driver', 'null');
    config()->set('ventpay.retention.merchant_fiscal_years', 10);
    $this->loadTaxRate('HU', 'standard', 2700, '2010-01-01');

    $this->seq = 0;
    $this->reject = false;
    app()->instance(MerchantInvoicerAdapters::class, new ScriptedMerchantAdapters(new ScriptedInvoicer(
        onIssue: fn (): FiscalDocumentResult => $this->reject
            ? throw new InvoicerRejected('57', 'teszt-elutasítás')
            : new FiscalDocumentResult('ext-'.++$this->seq, 'ANNA-'.$this->seq, FiscalDocumentKind::Invoice, true, new PdfResult('%PDF-1.4'), 'reported'),
        onFetchPdf: fn (string $id): PdfResult => new PdfResult("%PDF-1.4 {$id}"),
    )));

    $this->context = app(TenantContext::class);
    $this->tenant = rp_tenant('rp-alpha');
});

afterEach(function () {
    Carbon::setTestNow();
    DB::connection('pgsql_owner')->statement('reset role');
    DB::connection('pgsql_owner')->statement("do \$\$ begin if exists (select 1 from pg_roles where rolname = '".RP_PROBE."') then
        execute 'drop owned by ".RP_PROBE."'; execute 'drop role ".RP_PROBE."'; end if; end \$\$");
});

/** A tenant with one merchant (invoicer configured) and one guest whose billing details are on file. */
function rp_tenant(string $slug, ?Tenant $tenant = null, Mode $mode = Mode::Test): Tenant
{
    $context = app(TenantContext::class);
    $tenant ??= Tenant::create(['slug' => $slug, 'name' => $slug, 'timezone' => 'Europe/Budapest']);
    $context->bind($tenant->id, $mode);
    $merchant = (string) Str::uuid();
    DB::table('merchants')->insert([
        'id' => $merchant, 'tenant_id' => $tenant->id, 'external_ref' => 'vemoa:m-'.$slug.'-'.$mode->value, 'display_name' => 'Szalon', 'country' => 'HU',
        'currency' => 'HUF', 'business_category' => 'hair_salon', 'status' => 'active', 'charges_enabled' => true, 'payouts_enabled' => true,
        'requirements' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(MerchantInvoicers::class)->configure($merchant, 'HU', new MerchantInvoicerSettings('hu', false, null, null, MerchantVatStatus::VatRegistered, 'standard'), RP_KEY);
    $context->forget();
    $tenant->setAttribute($mode === Mode::Test ? 'rp_merchant' : 'rp_merchant_live', $merchant);

    return $tenant;
}

/** A guest of the tenant's merchant, their billing details remembered at `$at`. */
function rp_guest(Tenant $tenant, string $at, Mode $mode = Mode::Test): string
{
    $context = app(TenantContext::class);
    Carbon::setTestNow(Carbon::parse($at));
    $context->bind($tenant->id, $mode);
    $customer = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $customer, 'tenant_id' => $tenant->id, 'name' => 'Titkos Vendég', 'external_ref' => 'vemoa:g-'.Str::random(6), 'created_at' => now(), 'updated_at' => now()]);
    app(MerchantBillingDetails::class)->remember(rp_merchant($tenant, $mode), $customer, new MerchantBuyer('Titkos Vendég', 'HU', '1114', 'Budapest', 'Bartók Béla út 1.'));
    $context->forget();
    Carbon::setTestNow();

    return $customer;
}

/** A full payment issued at `$at` (retain_until = $at + 10 years), its PDF archived. @return array{0: string, 1: string} payment, document */
function rp_merchant(Tenant $tenant, Mode $mode): string
{
    return (string) $tenant->getAttribute($mode === Mode::Test ? 'rp_merchant' : 'rp_merchant_live');
}

function rp_issued(Tenant $tenant, string $customer, string $at, Mode $mode = Mode::Test): array
{
    $context = app(TenantContext::class);
    Carbon::setTestNow(Carbon::parse($at));
    $context->bind($tenant->id, $mode);
    $payments = app(MerchantPayments::class);
    $payment = $payments->record(new MerchantPaymentDraft(
        merchantId: rp_merchant($tenant, $mode), customerId: $customer, purpose: MerchantPaymentPurpose::Full,
        amount: Money::of(12_700, new Currency('HUF', 0)), feeSchedule: PlatformFeeSchedule::none(new Currency('HUF', 0)),
        provider: 'null', externalRef: 'vemoa:b-'.Str::random(6), intentReference: 'null_pi_'.Str::random(10),
    ));
    $payments->moveTo($payment, MerchantPaymentStatus::Succeeded);
    $issuance = app(MerchantFiscalIssuance::class);
    $document = (string) $issuance->openForPayment($payment);
    $issuance->issue($document);
    $context->forget();
    Carbon::setTestNow();

    return [$payment, $document];
}

/** A partial refund of `$payment` at `$at`, its correction issued. */
function rp_corrected(Tenant $tenant, string $payment, string $at): string
{
    $context = app(TenantContext::class);
    Carbon::setTestNow(Carbon::parse($at));
    $context->bind($tenant->id, Mode::Test);
    $refund = app(MerchantPayments::class)->recordRefund($payment, new MerchantRefundDraft(
        amount: Money::of(1_000, new Currency('HUF', 0)), origin: RefundOrigin::Api, status: MerchantRefundStatus::Succeeded,
        providerReference: 'null_re_'.Str::random(10),
    ));
    $issuance = app(MerchantFiscalIssuance::class);
    $document = (string) $issuance->openForRefund($refund);
    $issuance->issue($document);
    $context->forget();
    Carbon::setTestNow();

    return $document;
}

function rp_doc(string $id): object
{
    return DB::connection('pgsql_owner')->table('merchant_fiscal_documents')->where('id', $id)->first();
}

function rp_buyer_exists(string $customer): bool
{
    return DB::connection('pgsql_owner')->table('merchant_fiscal_buyers')->where('customer_id', $customer)->exists();
}

it('alapból próbafuttatás: megszámolja, mi menne, és semmihez nem nyúl', function () {
    $guest = rp_guest($this->tenant, '2015-03-01T10:00:00Z');
    [, $old] = rp_issued($this->tenant, $guest, '2015-06-01T10:00:00Z');
    $path = (string) rp_doc($old)->pdf_reference;
    Storage::disk('local')->assertExists($path);

    // One line says it all (one expectation per written line).
    $this->artisan('ventpay:prune-merchant-fiscal')
        ->expectsOutputToContain('1 document(s) (1 PDF(s)), 0 unissued snapshot(s) and 1 buyer record(s) would be purged')
        ->assertSuccessful();

    expect(rp_doc($old)->buyer)->not->toBeNull()
        ->and(rp_doc($old)->pdf_reference)->toBe($path)
        ->and(rp_buyer_exists($guest))->toBeTrue()
        ->and(DB::connection('pgsql_owner')->table('maintenance_runs')->count())->toBe(0);
    Storage::disk('local')->assertExists($path);
});

it('--force: a lejárt bizonylat vevő-pillanatképe és PDF-je megy, a váz marad; a megőrzésen belüli érintetlen', function () {
    $guest = rp_guest($this->tenant, '2015-03-01T10:00:00Z');
    [, $old] = rp_issued($this->tenant, $guest, '2015-06-01T10:00:00Z');
    $other = rp_guest($this->tenant, '2017-03-01T10:00:00Z');
    [, $kept] = rp_issued($this->tenant, $other, '2017-06-01T10:00:00Z');
    $oldPath = (string) rp_doc($old)->pdf_reference;
    $keptPath = (string) rp_doc($kept)->pdf_reference;

    $this->artisan('ventpay:prune-merchant-fiscal', ['--force' => true])->assertSuccessful();

    $row = rp_doc($old);
    expect($row->buyer)->toBeNull()
        ->and($row->pdf_reference)->toBe('[retention]')
        // The register stays: number, kind, state, figures, rate.
        ->and([$row->state, $row->kind, $row->number, (int) $row->gross_minor, (int) $row->net_minor, (int) $row->vat_minor, (int) $row->rate_bps])
        ->toBe(['issued', 'invoice', 'ANNA-1', 12_700, 10_000, 2_700, 2_700])
        ->and(rp_doc($kept)->buyer)->not->toBeNull()
        ->and(rp_doc($kept)->pdf_reference)->toBe($keptPath);
    Storage::disk('local')->assertMissing($oldPath);
    Storage::disk('local')->assertExists($keptPath);

    // The guest whose every document is past retention and whose details are ten years old goes;
    // the guest with a document still kept stays.
    expect(rp_buyer_exists($guest))->toBeFalse()->and(rp_buyer_exists($other))->toBeTrue();
});

it('nyomot hagy — csak számokkal: maintenance_runs célonként és egy bérlői audit, vevő és bizonylat-azonosító nélkül', function () {
    $guest = rp_guest($this->tenant, '2015-03-01T10:00:00Z');
    [, $old] = rp_issued($this->tenant, $guest, '2015-06-01T10:00:00Z');

    $this->artisan('ventpay:prune-merchant-fiscal', ['--force' => true])->assertSuccessful();

    $runs = DB::connection('pgsql_owner')->table('maintenance_runs')->where('command', 'ventpay:prune-merchant-fiscal')
        ->orderBy('target')->get(['target', 'affected'])->map(fn (object $r): array => [$r->target, (int) $r->affected])->all();
    expect($runs)->toBe([['merchant_fiscal_buyers', 1], ['merchant_fiscal_documents', 1], ['merchant_invoice_pdfs', 1]]);

    $audit = app(TenantContext::class)->runFor($this->tenant->id, fn () => DB::table('audit_logs')
        ->where('action', 'merchant_fiscal_document.retention_purged')->first(), Mode::Test);
    expect($audit)->not->toBeNull();
    $changes = json_decode((string) $audit->changes, true);
    expect($changes)->toMatchArray(['documents' => 1, 'pdfs' => 1, 'buyers' => 1, 'failed' => 0])
        ->and(json_encode($changes))->not->toContain($old)->not->toContain('Titkos')->not->toContain('Bartók');
});

it('a lejárt eredeti vevője és PDF-je marad, amíg egy újabb, megőrzendő helyesbítő hivatkozik rá', function () {
    $guest = rp_guest($this->tenant, '2015-03-01T10:00:00Z');
    [$payment, $original] = rp_issued($this->tenant, $guest, '2015-06-01T10:00:00Z');
    $correction = rp_corrected($this->tenant, $payment, '2017-02-01T10:00:00Z');

    $this->artisan('ventpay:prune-merchant-fiscal', ['--force' => true])->assertSuccessful();

    expect(rp_doc($original)->buyer)->not->toBeNull()
        ->and(rp_doc($original)->pdf_reference)->not->toBe('[retention]')
        ->and(rp_doc($correction)->pdf_reference)->not->toBe('[retention]')
        // The guest's details stay while a document of theirs is still kept.
        ->and(rp_buyer_exists($guest))->toBeTrue();
});

it('a tíz éven belül frissített vevőadat marad, akkor is, ha a vendég minden bizonylata lejárt', function () {
    $guest = rp_guest($this->tenant, '2015-03-01T10:00:00Z');
    [, $old] = rp_issued($this->tenant, $guest, '2015-06-01T10:00:00Z');
    // The consumer app gave the details again last year: the guest is a current one.
    $this->context->runFor($this->tenant->id, fn () => app(MerchantBillingDetails::class)->remember(
        $this->tenant->getAttribute('rp_merchant'), $guest, new MerchantBuyer('Titkos Vendég', 'HU', '1114', 'Budapest', 'Bartók Béla út 2.'),
    ), Mode::Test);

    $this->artisan('ventpay:prune-merchant-fiscal', ['--force' => true])->assertSuccessful();

    expect(rp_doc($old)->buyer)->toBeNull()->and(rp_buyer_exists($guest))->toBeTrue();
});

it('korlátos kötegekben halad, és mindet elvégzi; másodszor futva nincs mit tenni', function () {
    $docs = [];
    foreach (range(1, 3) as $i) {
        $guest = rp_guest($this->tenant, '2015-03-01T10:00:00Z');
        $docs[] = rp_issued($this->tenant, $guest, '2015-06-0'.$i.'T10:00:00Z')[1];
    }

    $this->artisan('ventpay:prune-merchant-fiscal', ['--force' => true, '--batch' => 1])->assertSuccessful();

    foreach ($docs as $id) {
        expect(rp_doc($id)->buyer)->toBeNull()->and(rp_doc($id)->pdf_reference)->toBe('[retention]');
    }

    $this->artisan('ventpay:prune-merchant-fiscal', ['--force' => true])
        ->expectsOutputToContain('0 document(s)')
        ->assertSuccessful();
});

it('bérlőnként a saját session-változója alatt: két bérlő lejárt bizonylatai a saját menetükben mennek', function () {
    $beta = rp_tenant('rp-beta');
    $mine = rp_issued($this->tenant, rp_guest($this->tenant, '2015-03-01T10:00:00Z'), '2015-06-01T10:00:00Z')[1];
    $theirs = rp_issued($beta, rp_guest($beta, '2015-03-01T10:00:00Z'), '2015-06-01T10:00:00Z')[1];

    $this->artisan('ventpay:prune-merchant-fiscal', ['--force' => true])->assertSuccessful();

    expect(rp_doc($mine)->buyer)->toBeNull()->and(rp_doc($theirs)->buyer)->toBeNull();
    // Each PDF went through its own tenant's archive (the archive refuses another tenant's path).
    expect(rp_doc($mine)->pdf_reference)->toBe('[retention]')->and(rp_doc($theirs)->pdf_reference)->toBe('[retention]');
});

it('ÉLESBEN így fut: nem superuser, nem BYPASSRLS tulajdonos alatt is elvégzi — a FORCE RLS-t a bérlő-kötés nyitja', function () {
    $guest = rp_guest($this->tenant, '2015-03-01T10:00:00Z');
    [, $old] = rp_issued($this->tenant, $guest, '2015-06-01T10:00:00Z');
    $owner = DB::connection('pgsql_owner');

    // A role shaped like the production owner: no superuser, no BYPASSRLS — the tenant policy binds it.
    $owner->statement('create role '.RP_PROBE.' nologin nosuperuser nobypassrls');
    $owner->statement('grant select on tenants to '.RP_PROBE);
    $owner->statement('grant select, update on merchant_fiscal_documents to '.RP_PROBE);
    $owner->statement('grant select, delete on merchant_fiscal_buyers to '.RP_PROBE);
    $owner->statement('grant insert on maintenance_runs to '.RP_PROBE);
    $owner->statement('grant usage on all sequences in schema public to '.RP_PROBE);
    $owner->statement('set role '.RP_PROBE);

    try {
        // The simulation is real: with no tenant bound this role sees nothing at all.
        expect($owner->table('merchant_fiscal_documents')->count())->toBe(0);

        $this->artisan('ventpay:prune-merchant-fiscal', ['--force' => true])
            ->expectsOutputToContain('1 document(s)')
            ->assertSuccessful();
    } finally {
        $owner->statement('reset role');
    }

    expect(rp_doc($old)->buyer)->toBeNull()
        ->and(rp_doc($old)->pdf_reference)->toBe('[retention]')
        ->and(rp_buyer_exists($guest))->toBeFalse();
});

it('a nem törölhető PDF hibának számít: a sor érintetlen marad a következő futásra, a futás bukik, a többi megy', function () {
    $broken = rp_issued($this->tenant, rp_guest($this->tenant, '2015-03-01T10:00:00Z'), '2015-06-01T10:00:00Z')[1];
    $healthy = rp_issued($this->tenant, rp_guest($this->tenant, '2015-03-01T10:00:00Z'), '2015-06-02T10:00:00Z')[1];
    // A reference this tenant's archive did not hand out: the archive refuses to touch it.
    $owner = DB::connection('pgsql_owner');
    $owner->table('merchant_fiscal_documents')->where('id', $broken)->update(['pdf_reference' => 'ventvault-pending/'.Str::uuid().'/idegen.pdf']);

    $this->artisan('ventpay:prune-merchant-fiscal', ['--force' => true])->assertFailed();

    expect(rp_doc($broken)->buyer)->not->toBeNull()
        ->and(rp_doc($broken)->pdf_reference)->toStartWith('ventvault-pending/')
        ->and(rp_doc($healthy)->buyer)->toBeNull();
});

it('a séma őrzi: a megőrzésen BELÜL a kiállított bizonylat vevője nem törölhető, és a retain_until nem mozdítható', function () {
    [, $kept] = rp_issued($this->tenant, rp_guest($this->tenant, '2020-03-01T10:00:00Z'), '2020-06-01T10:00:00Z');

    $this->context->bind($this->tenant->id, Mode::Test);

    expect(fn () => DB::table('merchant_fiscal_documents')->where('id', $kept)->update(['buyer' => null]))
        ->toThrow(QueryException::class, 'cannot change')
        ->and(fn () => DB::table('merchant_fiscal_documents')->where('id', $kept)->update(['retain_until' => '2016-01-01']))
        ->toThrow(QueryException::class, 'cannot change');
    $this->context->forget();
});

it('NINCS ütemezve: az ütemező konténerben nincs owner-jelszó — kézi ops-futás (HUMAN-QUEUE #174 (a))', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'ventpay:prune-merchant-fiscal'));

    expect($event)->toBeNull();
});

it('a két világ (teszt/élő) nem ér egymáshoz: mindegyik a saját lejárt sorát, a saját auditjába — a másik megőrzött sorához nem', function () {
    config()->set('ventpay.live.connect', true);
    rp_tenant('rp-alpha', $this->tenant, Mode::Live);
    $testExpired = rp_issued($this->tenant, rp_guest($this->tenant, '2015-03-01T10:00:00Z'), '2015-06-01T10:00:00Z')[1];
    $liveKept = rp_issued($this->tenant, rp_guest($this->tenant, '2020-03-01T10:00:00Z', Mode::Live), '2020-06-01T10:00:00Z', Mode::Live)[1];
    $liveExpired = rp_issued($this->tenant, rp_guest($this->tenant, '2015-03-01T10:00:00Z', Mode::Live), '2015-06-02T10:00:00Z', Mode::Live)[1];

    $this->artisan('ventpay:prune-merchant-fiscal', ['--force' => true])->assertSuccessful();

    expect((bool) rp_doc($liveKept)->livemode)->toBeTrue()
        ->and(rp_doc($testExpired)->buyer)->toBeNull()
        ->and(rp_doc($liveExpired)->buyer)->toBeNull()
        ->and(rp_doc($liveKept)->buyer)->not->toBeNull()
        ->and(rp_doc($liveKept)->pdf_reference)->not->toBe('[retention]');

    $audit = fn (Mode $mode) => DB::connection('pgsql_owner')->table('audit_logs')->where('tenant_id', $this->tenant->id)
        ->where('livemode', $mode->isLive())->where('action', 'merchant_fiscal_document.retention_purged')->get()
        ->map(fn (object $r): int => (int) json_decode((string) $r->changes, true)['documents'])->all();
    expect($audit(Mode::Test))->toBe([1])->and($audit(Mode::Live))->toBe([1]);
});

it('a hiányzó PDF-fájl nem hiba: a törlés idempotens, a sor megjelölődik', function () {
    [, $old] = rp_issued($this->tenant, rp_guest($this->tenant, '2015-03-01T10:00:00Z'), '2015-06-01T10:00:00Z');
    Storage::disk('local')->delete((string) rp_doc($old)->pdf_reference);

    $this->artisan('ventpay:prune-merchant-fiscal', ['--force' => true])->assertSuccessful();

    expect(rp_doc($old)->pdf_reference)->toBe('[retention]')->and(rp_doc($old)->buyer)->toBeNull();
});

it('a soha ki nem állt (failed/abandoned) bizonylat vevő-pillanatképe tíz év után megy, és nem tartja tovább a vendég vevőadat-sorát; a fiatalabb marad', function () {
    $this->reject = true;
    $guest = rp_guest($this->tenant, '2015-03-01T10:00:00Z');
    [, $oldFailed] = rp_issued($this->tenant, $guest, '2015-06-01T10:00:00Z');
    $young = rp_guest($this->tenant, '2015-03-01T10:00:00Z');
    [, $youngFailed] = rp_issued($this->tenant, $young, '2020-06-01T10:00:00Z');

    expect(rp_doc($oldFailed)->state)->toBe('failed')->and(rp_doc($oldFailed)->buyer)->not->toBeNull();

    $this->artisan('ventpay:prune-merchant-fiscal')
        ->expectsOutputToContain('0 document(s) (0 PDF(s)), 1 unissued snapshot(s) and 1 buyer record(s) would be purged')
        ->assertSuccessful();

    $this->artisan('ventpay:prune-merchant-fiscal', ['--force' => true])->assertSuccessful();

    expect(rp_doc($oldFailed)->buyer)->toBeNull()
        ->and(rp_doc($oldFailed)->state)->toBe('failed')
        ->and(rp_buyer_exists($guest))->toBeFalse()
        // Five years old: inside the bound — the snapshot and the guest's details stay.
        ->and(rp_doc($youngFailed)->buyer)->not->toBeNull()
        ->and(rp_buyer_exists($young))->toBeTrue();

    $runs = DB::connection('pgsql_owner')->table('maintenance_runs')->where('target', 'merchant_fiscal_unissued_snapshots')->sum('affected');
    expect((int) $runs)->toBe(1);
});

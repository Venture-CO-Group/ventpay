<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Contracts\MerchantBillingDetails;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicers;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedDocumentArchive;
use Tests\Doubles\ScriptedInvoicer;
use Tests\Doubles\ScriptedMerchantAdapters;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/*
 * Connect V7b: a `/v1` olvasó- és vevőadat-oldala. A bizonylat sorszámát a
 * számlázó adta; a /v1 nem mutat szolgáltatói azonosítót, nevet vagy kódot. A
 * vevő (a vendég) neve és címe a fogyasztó appé: ő adja át, a ventPay nem
 * logolja, nem auditálja, eseménybe nem teszi.
 */
const FD_KEY = 'merchant-agent-kulcs-0123456789-abcdefghij';
const FD_SCOPES = 'merchants.read merchants.write merchants.invoicer.write merchant_payments.read merchant_payments.write';

beforeEach(function () {
    Http::preventStrayRequests();
    // M7.8b (ADR 0014): a merchant's agent key is sealed by the KMS; the double stands in for the ring.
    bind_in_memory_sealer();
    config()->set('ventpay.invoicing.merchant.secrets_key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('ventpay.invoicing.merchant.driver', 'null');
    $this->loadTaxRate('HU', 'standard', 2700);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'fd-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'fd-beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    foreach ([$this->tenant, $this->beta] as $tenant) {
        $this->context->bind($tenant->id, Mode::Test);
        active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => explode(' ', FD_SCOPES), 'customer_ref_prefix' => 'vemoa']);
        active_service_client(['client_id' => 'other', 'name' => 'Other', 'scopes' => explode(' ', FD_SCOPES), 'customer_ref_prefix' => 'other']);
        active_service_client(['client_id' => 'ro', 'name' => 'Read', 'scopes' => ['merchant_payments.read'], 'customer_ref_prefix' => 'ro']);
    }

    $this->invoicer = new ScriptedInvoicer(
        onIssue: fn () => new FiscalDocumentResult('ext-'.Str::random(6), 'ANNA-2026-'.random_int(1, 9999), FiscalDocumentKind::Invoice, true, new PdfResult('%PDF-1.4'), 'reported'),
        onFetchPdf: fn (string $id) => new PdfResult("%PDF-1.4 {$id}"),
    );
    app()->instance(MerchantInvoicerAdapters::class, new ScriptedMerchantAdapters($this->invoicer));
    $this->archive = new ScriptedDocumentArchive;
    app()->instance(DocumentArchive::class, $this->archive);

    $this->merchant = fd_merchant($this->tenant->id);
    $this->context->bind($this->tenant->id, Mode::Test);
    $customers = app(Customers::class);
    $this->customer = $customers->create('vemoa:guest-1', null, 'vemoa:guest-1')->id;
    app(MerchantInvoicers::class)->configure($this->merchant, 'HU', new MerchantInvoicerSettings('hu', false, 'ANNA', null, MerchantVatStatus::VatRegistered, 'standard'), FD_KEY);
    $this->context->forget();
});

function fd_headers(string $tenantId, string $client = 'vemoa', ?string $key = null): array
{
    return ['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => $tenantId, 'scope' => $client === 'ro' ? 'merchant_payments.read' : FD_SCOPES,
    ])), 'Accept' => 'application/json', 'Idempotency-Key' => $key ?? 'fd-'.Str::random(12)];
}

function fd_merchant(string $tenantId): string
{
    return (string) test()->withHeaders(fd_headers($tenantId))->postJson('/v1/merchants', [
        'external_ref' => 'vemoa:salon_1', 'legal_form' => 'sole_proprietor', 'legal_name' => 'Kiss Anna e.v.', 'display_name' => 'Anna Szalon',
        'tax_number' => '12345678-1-12', 'email' => 'anna@example.test', 'business_category' => 'hair_salon', 'country' => 'HU', 'currency' => 'HUF',
    ])->assertCreated()->json('data.id');
}

/** A succeeded full payment, its document opened and (optionally) issued. @return array{0: string, 1: string} */
function fd_invoiced(bool $issue = true, int $amount = 12_700): array
{
    $context = app(TenantContext::class);
    $context->bind(test()->tenant->id, Mode::Test);
    $payments = app(MerchantPayments::class);
    $payment = $payments->record(new MerchantPaymentDraft(
        merchantId: test()->merchant, customerId: test()->customer, purpose: MerchantPaymentPurpose::Full,
        amount: Money::of($amount, new Currency('HUF', 0)), feeSchedule: PlatformFeeSchedule::none(new Currency('HUF', 0)),
        provider: 'null', externalRef: 'vemoa:booking-'.Str::random(4), intentReference: 'null_pi_'.Str::random(8),
    ));
    $payments->moveTo($payment, MerchantPaymentStatus::Succeeded);
    $issuance = app(MerchantFiscalIssuance::class);
    $document = $issuance->openForPayment($payment);
    $issue ? $issuance->issue($document) : null;
    $context->forget();

    return [$payment, $document];
}

function fd_billing(): array
{
    return ['name' => 'Vendég Vera', 'address' => ['country' => 'HU', 'postal_code' => '1114', 'city' => 'Budapest', 'line1' => 'Bartók Béla út 1.'], 'email' => 'vera@example.test'];
}

it('a fizetés bizonylatai: a számlázó sorszáma, a kiállítás ideje, a bruttó — szolgáltatói azonosító nélkül', function () {
    // Buyer first, so the document can issue.
    $this->context->bind($this->tenant->id, Mode::Test);
    app(MerchantBillingDetails::class)->remember($this->merchant, $this->customer, new MerchantBuyer('Vera', 'HU', '1114', 'Budapest', 'Bartók 1.'));
    $this->context->forget();
    [$payment, $document] = fd_invoiced();

    $response = $this->withHeaders(fd_headers($this->tenant->id))->getJson("/v1/merchant-payments/{$payment}/fiscal-documents")->assertOk();
    $row = $response->json('data.0');

    expect($response->json('data'))->toHaveCount(1)
        ->and($row)->toMatchArray(['id' => $document, 'merchant_payment_id' => $payment, 'kind' => 'invoice', 'status' => 'issued', 'error_code' => null])
        ->and($row['number'])->toStartWith('ANNA-2026-')
        ->and($row['total'])->toMatchArray(['amount_minor' => 12_700, 'currency' => 'HUF'])
        ->and($row['issued_at'])->not->toBeNull()
        ->and(array_keys($row))->not->toContain('external_id', 'provider', 'buyer');
    expect($response->getContent())->not->toContain('ext-')->not->toContain('szamlazz');
});

it('a kiállítatlan bizonylat failed és a teendő kódját mondja; a vevőadat megadása kiállítja', function () {
    [$payment, $document] = fd_invoiced();

    $this->withHeaders(fd_headers($this->tenant->id))->getJson("/v1/merchant-payments/{$payment}/fiscal-documents")->assertOk()
        ->assertJsonPath('data.0.status', 'failed')
        ->assertJsonPath('data.0.error_code', 'buyer_data_missing')
        ->assertJsonPath('data.0.number', null);

    $this->withHeaders(fd_headers($this->tenant->id))
        ->putJson("/v1/merchants/{$this->merchant}/customers/{$this->customer}/billing", fd_billing())
        ->assertOk()->assertJsonPath('data.customer_id', $this->customer);

    $this->withHeaders(fd_headers($this->tenant->id))->getJson("/v1/merchant-payments/{$payment}/fiscal-documents")->assertOk()
        ->assertJsonPath('data.0.status', 'issued')->assertJsonPath('data.0.error_code', null);
});

it('idegen előtagú, másik bérlőé és nem létező fizetésre 404; olvasó scope kell', function () {
    [$payment] = fd_invoiced(issue: false);

    $this->withHeaders(fd_headers($this->tenant->id, 'other'))->getJson("/v1/merchant-payments/{$payment}/fiscal-documents")->assertNotFound();
    $this->withHeaders(fd_headers($this->beta->id))->getJson("/v1/merchant-payments/{$payment}/fiscal-documents")->assertNotFound();
    $this->withHeaders(fd_headers($this->tenant->id))->getJson('/v1/merchant-payments/'.Str::uuid().'/fiscal-documents')->assertNotFound();
    $this->withHeaders(fd_headers($this->tenant->id))->getJson('/v1/merchant-payments/nem-uuid/fiscal-documents')->assertNotFound();

    $noScope = ['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'vemoa', 'tenant_id' => $this->tenant->id, 'scope' => 'merchants.read',
    ])), 'Accept' => 'application/json'];
    $this->withHeaders($noScope)->getJson("/v1/merchant-payments/{$payment}/fiscal-documents")->assertForbidden();
});

it('a lista lekérdezésszáma nem nő a bizonylatok számával (nincs N+1)', function () {
    [$payment] = fd_invoiced(issue: false);
    $call = function () use ($payment): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->withHeaders(fd_headers($this->tenant->id))->getJson("/v1/merchant-payments/{$payment}/fiscal-documents")->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $one = $call();

    $this->context->bind($this->tenant->id, Mode::Test);
    foreach (range(1, 4) as $i) {
        $refund = app(MerchantPayments::class)->recordRefund($payment, new MerchantRefundDraft(
            Money::of(1_000, new Currency('HUF', 0)), RefundOrigin::Api, MerchantRefundStatus::Succeeded, 'null_re_'.$i.Str::random(6),
        ));
        app(MerchantFiscalIssuance::class)->openForRefund($refund);
    }
    $this->context->forget();

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('merchant_fiscal_documents')->count())->toBe(5);
    $this->context->forget();
    expect($call())->toBe($one);
});

it('a PDF a DocumentArchive-ból jön, letöltésként, gyorsítótár nélkül; amíg nincs archiválva: 409 invoice-pdf-not-ready', function () {
    $this->context->bind($this->tenant->id, Mode::Test);
    app(MerchantBillingDetails::class)->remember($this->merchant, $this->customer, new MerchantBuyer('Vera', 'HU', '1114', 'Budapest', 'Bartók 1.'));
    $this->context->forget();
    [, $document] = fd_invoiced();

    $response = $this->withHeaders(fd_headers($this->tenant->id))->get("/v1/merchant-fiscal-documents/{$document}/pdf", ['Accept' => 'application/pdf']);
    $response->assertOk()->assertHeader('Content-Type', 'application/pdf');

    expect($response->getContent())->toStartWith('%PDF')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment');

    $this->context->bind($this->tenant->id, Mode::Test);
    DB::table('merchant_fiscal_documents')->where('id', $document)->update(['pdf_reference' => null]);
    $this->context->forget();

    $this->withHeaders(fd_headers($this->tenant->id))->getJson("/v1/merchant-fiscal-documents/{$document}/pdf")->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/invoice-pdf-not-ready');
});

it('v1.36.0: a megőrzés után törölt PDF ([retention]) nem elérhető: pdf_available false, a letöltés 409 — az archívumot meg sem kérdezi', function () {
    $this->context->bind($this->tenant->id, Mode::Test);
    app(MerchantBillingDetails::class)->remember($this->merchant, $this->customer, new MerchantBuyer('Vera', 'HU', '1114', 'Budapest', 'Bartók 1.'));
    $this->context->forget();
    [$payment, $document] = fd_invoiced();
    $retrieves = 0;
    app()->instance(DocumentArchive::class, new ScriptedDocumentArchive(onRetrieve: function () use (&$retrieves): never {
        $retrieves++;

        throw new RuntimeException('nem kellett volna kérdezni');
    }));

    $this->context->bind($this->tenant->id, Mode::Test);
    DB::table('merchant_fiscal_documents')->where('id', $document)->update(['pdf_reference' => '[retention]']);
    $this->context->forget();

    $this->withHeaders(fd_headers($this->tenant->id))->getJson("/v1/merchant-payments/{$payment}/fiscal-documents")
        ->assertOk()->assertJsonPath('data.0.pdf_available', false);
    $this->withHeaders(fd_headers($this->tenant->id))->getJson("/v1/merchant-fiscal-documents/{$document}/pdf")->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/invoice-pdf-not-ready');

    expect($retrieves)->toBe(0);
});

it('a PDF idegen előtagú és másik bérlős hívónak 404', function () {
    [, $document] = fd_invoiced(issue: false);

    $this->withHeaders(fd_headers($this->tenant->id, 'other'))->getJson("/v1/merchant-fiscal-documents/{$document}/pdf")->assertNotFound();
    $this->withHeaders(fd_headers($this->beta->id))->getJson("/v1/merchant-fiscal-documents/{$document}/pdf")->assertNotFound();
    $this->withHeaders(fd_headers($this->tenant->id))->getJson('/v1/merchant-fiscal-documents/'.Str::uuid().'/pdf')->assertNotFound();
});

it('a vevőadat: név és teljes cím kötelező (a számlázó ezt kéri); a törzs alakja ellenőrzött', function (array $change, string $field) {
    $body = array_replace_recursive(fd_billing(), $change);
    foreach ($change as $key => $value) {
        if ($value === null) {
            unset($body[$key]);
        }
    }

    $this->withHeaders(fd_headers($this->tenant->id))
        ->putJson("/v1/merchants/{$this->merchant}/customers/{$this->customer}/billing", $body)
        ->assertStatus(422)->assertJsonValidationErrors([$field]);
})->with([
    'név nélkül' => [['name' => null], 'name'],
    'irányítószám nélkül' => [['address' => ['postal_code' => '']], 'address.postal_code'],
    'település nélkül' => [['address' => ['city' => '']], 'address.city'],
    'utca nélkül' => [['address' => ['line1' => '']], 'address.line1'],
    'országkód nélkül' => [['address' => ['country' => 'Magyarország']], 'address.country'],
    'rossz e-mail' => [['email' => 'nem-email'], 'email'],
    'adószám markuppal' => [['tax_number' => '<b>12345678</b>'], 'tax_number'],
    'közösségi adószám országkód nélkül' => [['eu_vat_number' => '12345678'], 'eu_vat_number'],
]);

it('a vevőadat PUT: Idempotency-Key kell, a válasz nem tükrözi a személyes adatot, az audit és a kérésnapló sem tárolja', function () {
    $headers = fd_headers($this->tenant->id, key: 'billing-1');
    $path = "/v1/merchants/{$this->merchant}/customers/{$this->customer}/billing";

    $first = $this->withHeaders($headers)->putJson($path, fd_billing())->assertOk();
    $again = $this->withHeaders($headers)->putJson($path, fd_billing())->assertOk();

    $this->withHeaders(['Idempotency-Key' => ''] + $headers)->putJson($path, fd_billing())->assertStatus(400);

    expect($first->getContent())->not->toContain('Vera')->not->toContain('Bartók')
        ->and($again->getContent())->toBe($first->getContent());

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(json_encode(DB::table('audit_logs')->get()))->not->toContain('Vera')->not->toContain('Bartók')->not->toContain('vera@example.test')
        ->and(json_encode(DB::table('api_request_logs')->get()))->not->toContain('Vera')->not->toContain('Bartók')->not->toContain('vera@example.test')
        ->and(DB::table('merchant_fiscal_buyers')->where('customer_id', $this->customer)->count())->toBe(1);
});

it('a vevőadat idegen előtagú merchantra és vendégre, másik bérlőre és olvasó scope-pal elutasított', function () {
    $path = "/v1/merchants/{$this->merchant}/customers/{$this->customer}/billing";

    $this->withHeaders(fd_headers($this->tenant->id, 'other'))->putJson($path, fd_billing())->assertNotFound();
    $this->withHeaders(fd_headers($this->beta->id))->putJson($path, fd_billing())->assertNotFound();
    $this->withHeaders(fd_headers($this->tenant->id, 'ro'))->putJson($path, fd_billing())->assertForbidden();
    $this->withHeaders(fd_headers($this->tenant->id))->putJson("/v1/merchants/{$this->merchant}/customers/".Str::uuid().'/billing', fd_billing())->assertNotFound();
});

it('a számlázó-kapcsolat javítása (új kulcs, sikeres teszt) a failed bizonylatokat újrasorba állítja és kiállítja', function () {
    $this->context->bind($this->tenant->id, Mode::Test);
    app(MerchantBillingDetails::class)->remember($this->merchant, $this->customer, new MerchantBuyer('Vera', 'HU', '1114', 'Budapest', 'Bartók 1.'));
    app(MerchantInvoicers::class)->remove($this->merchant);
    $this->context->forget();
    [$payment, $document] = fd_invoiced();

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('merchant_fiscal_documents')->where('id', $document)->value('last_error_code'))->toBe('invoicer_not_configured');
    $this->context->forget();

    $this->withHeaders(fd_headers($this->tenant->id))->putJson("/v1/merchants/{$this->merchant}/invoicer", [
        'api_key' => FD_KEY,
        'settings' => ['language' => 'hu', 'send_email' => false, 'invoice_prefix' => 'ANNA', 'block_name' => null],
        'tax_profile' => ['vat_status' => 'vat_registered', 'default_vat_rate_code' => 'standard'],
    ])->assertOk();

    $this->withHeaders(fd_headers($this->tenant->id))->getJson("/v1/merchant-payments/{$payment}/fiscal-documents")->assertOk()
        ->assertJsonPath('data.0.status', 'issued');
});

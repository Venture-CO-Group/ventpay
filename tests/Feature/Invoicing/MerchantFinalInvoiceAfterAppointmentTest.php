<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Contracts\MerchantBillingDetails;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicers;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\InvoiceRole;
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
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedDocumentArchive;
use Tests\Doubles\ScriptedInvoicer;
use Tests\Doubles\ScriptedMerchantAdapters;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/*
 * v1.35.0 (BACKLOG V7b-utó (1), HUMAN-QUEUE #152 (a)): „az időpont után"
 * végszámla. A foglalást csak előleggel fizették (előlegszámla kiállt), a
 * maradékot a ventPay soha nem terheli: a fogyasztó app kéri a végszámlát, ami
 * az előleget levonja. Ugyanaz a kiállító út (a sor a postaláda, újrapróbálás,
 * DocumentArchive, `merchant_invoice.*`), nem egy második.
 */
const FA_KEY = 'merchant-agent-kulcs-0123456789-abcdefghij';
const FA_SCOPES = 'merchants.read merchants.write merchants.invoicer.write merchant_payments.read merchant_payments.write';

beforeEach(function () {
    Http::preventStrayRequests();
    // M7.8b (ADR 0014): a merchant's agent key is sealed by the KMS; the double stands in for the ring.
    bind_in_memory_sealer();
    config()->set('ventpay.invoicing.merchant.secrets_key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('ventpay.invoicing.merchant.driver', 'null');
    $this->loadTaxRate('HU', 'standard', 2700);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'fa-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => explode(' ', FA_SCOPES), 'customer_ref_prefix' => 'vemoa']);
    active_service_client(['client_id' => 'other', 'name' => 'Other', 'scopes' => explode(' ', FA_SCOPES), 'customer_ref_prefix' => 'other']);
    active_service_client(['client_id' => 'ro', 'name' => 'Read', 'scopes' => ['merchant_payments.read'], 'customer_ref_prefix' => 'ro']);

    $this->seq = 0;
    $this->invoicer = new ScriptedInvoicer(
        onIssue: fn () => new FiscalDocumentResult('ext-'.(++$this->seq), 'ANNA-2026-'.$this->seq, FiscalDocumentKind::Invoice, true, new PdfResult('%PDF-1.4'), 'reported'),
        onFetchPdf: fn (string $id) => new PdfResult("%PDF-1.4 {$id}"),
    );
    app()->instance(MerchantInvoicerAdapters::class, new ScriptedMerchantAdapters($this->invoicer));
    $this->archive = new ScriptedDocumentArchive;
    app()->instance(DocumentArchive::class, $this->archive);

    $this->merchant = (string) $this->withHeaders(fa_headers())->postJson('/v1/merchants', [
        'external_ref' => 'vemoa:salon_1', 'legal_form' => 'sole_proprietor', 'legal_name' => 'Kiss Anna e.v.', 'display_name' => 'Anna Szalon',
        'tax_number' => '12345678-1-12', 'email' => 'anna@example.test', 'business_category' => 'hair_salon', 'country' => 'HU', 'currency' => 'HUF',
    ])->assertCreated()->json('data.id');

    $this->context->bind($this->tenant->id, Mode::Test);
    $this->customer = app(Customers::class)->create('vemoa:guest-1', null, 'vemoa:guest-1')->id;
    app(MerchantInvoicers::class)->configure($this->merchant, 'HU', new MerchantInvoicerSettings('hu', false, 'ANNA', null, MerchantVatStatus::VatRegistered, 'standard'), FA_KEY);
    app(MerchantBillingDetails::class)->remember($this->merchant, $this->customer, new MerchantBuyer('Vendég Vera', 'HU', '1114', 'Budapest', 'Bartók Béla út 1.'));
    $this->context->forget();
});

function fa_headers(string $client = 'vemoa', ?string $key = null): array
{
    $scope = $client === 'ro' ? 'merchant_payments.read' : FA_SCOPES;

    return ['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => test()->tenant->id, 'scope' => $scope,
    ])), 'Accept' => 'application/json', 'Idempotency-Key' => $key ?? 'fa-'.Str::random(12)];
}

/** A succeeded merchant payment, in the bound world. */
function fa_payment(MerchantPaymentPurpose $purpose, int $amount, string $externalRef = 'vemoa:booking-1', string $currency = 'HUF'): string
{
    $context = app(TenantContext::class);
    $context->bind(test()->tenant->id, Mode::Test);
    $minor = $currency === 'HUF' ? 0 : 2;
    $payments = app(MerchantPayments::class);
    $id = $payments->record(new MerchantPaymentDraft(
        merchantId: test()->merchant, customerId: test()->customer, purpose: $purpose,
        amount: Money::of($amount, new Currency($currency, $minor)), feeSchedule: PlatformFeeSchedule::none(new Currency($currency, $minor)),
        provider: 'null', externalRef: $externalRef, intentReference: 'null_pi_'.Str::random(10),
    ));
    $payments->moveTo($id, MerchantPaymentStatus::Succeeded);
    $context->forget();

    return $id;
}

/** A paid deposit with its advance invoice opened (and issued, unless told otherwise). @return array{0: string, 1: string} */
function fa_deposit(int $amount = 12_700, bool $issue = true, string $externalRef = 'vemoa:booking-1', string $currency = 'HUF'): array
{
    $deposit = fa_payment(MerchantPaymentPurpose::Deposit, $amount, $externalRef, $currency);
    $context = app(TenantContext::class);
    $context->bind(test()->tenant->id, Mode::Test);
    $issuance = app(MerchantFiscalIssuance::class);
    $advance = $issuance->openForPayment($deposit);
    $issue ? $issuance->issue($advance) : null;
    $context->forget();

    return [$deposit, $advance];
}

function fa_final(string $payment, array $body = [], string $client = 'vemoa', ?string $key = null): TestResponse
{
    return test()->withHeaders(fa_headers($client, $key))->postJson("/v1/merchant-payments/{$payment}/final-invoice", $body);
}

function fa_doc(string $id): object
{
    return app(TenantContext::class)->runFor(test()->tenant->id, fn () => DB::table('merchant_fiscal_documents')->where('id', $id)->first(), Mode::Test);
}

function fa_count(string $kind = 'final_invoice'): int
{
    return app(TenantContext::class)->runFor(test()->tenant->id, fn () => DB::table('merchant_fiscal_documents')->where('kind', $kind)->count(), Mode::Test);
}

function fa_problem(TestResponse $response, int $status, string $type): void
{
    $response->assertStatus($status)->assertJsonPath('type', 'https://ventpay.app/problems/'.$type);
}

it('az időpont után: végszámla az előleg levonásával — a teljes ár az előleg, ugyanazon a kiállító úton, a számlázó sorszámával', function () {
    Carbon::setTestNow('2026-12-18 10:00:00');
    [$deposit, $advance] = fa_deposit(12_700);
    Carbon::setTestNow('2026-12-24 10:00:00');

    $response = fa_final($deposit, ['service_date' => '2026-12-20'])->assertCreated();
    $id = $response->json('data.id');
    $row = fa_doc($id);
    $request = $this->invoicer->lastInvoice;

    expect($response->json('data'))->toMatchArray(['merchant_payment_id' => $deposit, 'kind' => 'final_invoice', 'status' => 'issued', 'number' => 'ANNA-2026-2'])
        ->and($response->json('data.total'))->toMatchArray(['amount_minor' => 12_700, 'currency' => 'HUF'])
        ->and($row->advance_document_id)->toBe($advance)
        ->and((bool) $row->settles_deposit)->toBeTrue()
        ->and((int) $row->gross_minor)->toBe(12_700)
        ->and((int) $row->net_minor + (int) $row->vat_minor)->toBe(12_700)
        ->and((string) $row->fulfilment_date)->toStartWith('2026-12-20')
        ->and($request->role)->toBe(InvoiceRole::Final)
        ->and($request->advanceNumber)->toBe('ANNA-2026-1')
        ->and($request->fulfilmentDate)->toBe('2026-12-20')
        ->and($request->idempotencyKey)->toBe($id)
        ->and($row->pdf_reference)->not->toBeNull();

    $issued = $this->context->runFor($this->tenant->id, fn () => DB::table('outbox_events')->where('name', 'merchant_invoice.issued')->orderBy('created_at')->get()
        ->map(fn (object $e): array => (array) json_decode((string) $e->payload, true))->all(), Mode::Test);
    expect(collect($issued)->firstWhere('merchant_fiscal_document_id', $id))->toMatchArray(['kind' => 'final_invoice', 'merchant_payment_id' => $deposit, 'number' => 'ANNA-2026-2']);

    $list = $this->withHeaders(fa_headers())->getJson("/v1/merchant-payments/{$deposit}/fiscal-documents")->assertOk()->json('data');
    expect(array_column($list, 'kind'))->toEqualCanonicalizing(['advance_invoice', 'final_invoice']);

    $this->context->bind($this->tenant->id, Mode::Test);
    // The deposit's own document is still the advance: the final invoice is not "the payment's" invoice.
    expect(app(MerchantFiscalIssuance::class)->openForPayment($deposit))->toBe($advance)
        ->and(DB::table('audit_logs')->where('action', 'merchant_fiscal_document.opened')->where('resource_id', $id)->exists())->toBeTrue();
    Carbon::setTestNow();
});

it('a szolgáltatás napja nélkül a teljesítés napja a tenant mai napja; a remaining_amount 0 ugyanazt jelenti', function () {
    Carbon::setTestNow('2026-12-23 23:30:00'); // UTC — Budapest is already on the 24th
    [$deposit] = fa_deposit(5_000);

    $id = fa_final($deposit, ['remaining_amount' => ['amount_minor' => 0, 'currency' => 'HUF']])->assertCreated()->json('data.id');

    expect((string) fa_doc($id)->fulfilment_date)->toStartWith('2026-12-24')
        ->and((int) fa_doc($id)->gross_minor)->toBe(5_000);
    Carbon::setTestNow();
});

it('idempotens: ugyanazzal a kulccsal ugyanaz a válasz és egy bizonylat; más kulccsal 409 final-invoice-exists', function () {
    [$deposit] = fa_deposit();

    $first = fa_final($deposit, [], 'vemoa', 'fa-same-key')->assertCreated();
    $again = fa_final($deposit, [], 'vemoa', 'fa-same-key')->assertCreated();

    expect($again->json('data.id'))->toBe($first->json('data.id'));
    fa_problem(fa_final($deposit), 409, 'final-invoice-exists');
    expect(fa_count())->toBe(1)
        ->and($this->invoicer->issueCalls)->toBe(2);
});

it('409: nem foglaló — a teljes előre fizetésnek egy számlája van, nincs mit levonni', function () {
    $full = fa_payment(MerchantPaymentPurpose::Full, 12_700, 'vemoa:full');

    fa_problem(fa_final($full), 409, 'payment-not-deposit');
});

it('409: a foglaló nem sikeres (vagy részben/teljesen visszatérített) — nincs mit lezárni', function () {
    [$deposit] = fa_deposit(10_000);
    $this->context->bind($this->tenant->id, Mode::Test);
    app(MerchantPayments::class)->recordRefund($deposit, new MerchantRefundDraft(
        amount: Money::of(1_000, new Currency('HUF', 0)), origin: RefundOrigin::Api, status: MerchantRefundStatus::Succeeded, providerReference: 'null_re_'.Str::random(8),
    ));
    $this->context->forget();

    // A refund is the more specific reason: what the final invoice would deduct is the accountant's question.
    fa_problem(fa_final($deposit), 409, 'deposit-refund-exists');

    $this->context->bind($this->tenant->id, Mode::Test);
    $payments = app(MerchantPayments::class);
    $pending = $payments->record(new MerchantPaymentDraft(
        merchantId: $this->merchant, customerId: $this->customer, purpose: MerchantPaymentPurpose::Deposit,
        amount: Money::of(1_000, new Currency('HUF', 0)), feeSchedule: PlatformFeeSchedule::none(new Currency('HUF', 0)),
        provider: 'null', externalRef: 'vemoa:open', intentReference: 'null_pi_'.Str::random(10),
    ));
    $this->context->forget();

    fa_problem(fa_final($pending), 409, 'payment-not-succeeded');
});

it('409: nincs előlegszámla (az esemény még nem jött meg), vagy az előlegszámla elbukott', function () {
    $deposit = fa_payment(MerchantPaymentPurpose::Deposit, 3_000, 'vemoa:no-doc');

    fa_problem(fa_final($deposit), 409, 'advance-invoice-missing');

    [$failed, $advance] = fa_deposit(3_000, false, 'vemoa:failed');
    $this->context->runFor($this->tenant->id, fn () => DB::table('merchant_fiscal_documents')->where('id', $advance)->update(['state' => 'failed', 'last_error_code' => 'invoicer_rejected']), Mode::Test);

    fa_problem(fa_final($failed), 409, 'advance-invoice-failed');
});

it('409: a foglaláshoz már van hátralék-fizetés — annak a számlája vonja le az előleget', function () {
    [$deposit] = fa_deposit(3_000, true, 'vemoa:booking-b');
    fa_payment(MerchantPaymentPurpose::Balance, 9_700, 'vemoa:booking-b');

    fa_problem(fa_final($deposit), 409, 'balance-payment-exists');
});

it('409: a merchant számlázója nincs bekötve', function () {
    [$deposit] = fa_deposit(3_000, false, 'vemoa:booking-c');
    $this->context->bind($this->tenant->id, Mode::Test);
    app(MerchantInvoicers::class)->remove($this->merchant);
    $this->context->forget();

    fa_problem(fa_final($deposit), 409, 'merchant-invoicer-not-configured');
});

it('422: a szolgáltatás napja a jövőben, rossz alakban, vagy a remaining_amount nem nulla / más pénznemben', function () {
    Carbon::setTestNow('2026-12-24 10:00:00');
    [$deposit] = fa_deposit();

    fa_problem(fa_final($deposit, ['service_date' => '2026-12-25']), 422, 'service-date-in-future');
    fa_final($deposit, ['service_date' => '24/12/2026'])->assertStatus(422)->assertJsonValidationErrors('service_date');
    fa_problem(fa_final($deposit, ['remaining_amount' => ['amount_minor' => 500, 'currency' => 'HUF']]), 422, 'remaining-amount-not-supported');
    fa_final($deposit, ['remaining_amount' => ['amount_minor' => 0, 'currency' => 'EUR']])->assertStatus(422)->assertJsonValidationErrors('remaining_amount.currency');
    fa_final($deposit, ['remaining_amount' => ['amount_minor' => 0.5, 'currency' => 'HUF']])->assertStatus(422);
    // `0.0` is not an integer on the wire, even if it is zero (1st prohibition).
    $this->withHeaders(fa_headers())->postJson("/v1/merchant-payments/{$deposit}/final-invoice", ['remaining_amount' => ['amount_minor' => 0.0, 'currency' => 'HUF']], [], JSON_PRESERVE_ZERO_FRACTION)
        ->assertStatus(422)->assertJsonValidationErrors('remaining_amount.amount_minor');
    fa_final($deposit, ['remaining_amount' => ['amount_minor' => -1, 'currency' => 'HUF']])->assertStatus(422);

    expect(fa_count())->toBe(0);
    Carbon::setTestNow();
});

it('404 egy másik app foglalójára és nem létező azonosítóra; 403 írási jog nélkül; kulcs nélkül nem fut', function () {
    [$deposit] = fa_deposit();

    fa_problem(fa_final($deposit, [], 'other'), 404, 'not-found');
    fa_problem(fa_final((string) Str::uuid()), 404, 'not-found');
    fa_problem(fa_final('nem-uuid'), 404, 'not-found');
    fa_final($deposit, [], 'ro')->assertStatus(403);

    $headers = fa_headers();
    unset($headers['Idempotency-Key']);
    $this->flushHeaders()->withHeaders($headers)->postJson("/v1/merchant-payments/{$deposit}/final-invoice")
        ->assertStatus(400)->assertJsonPath('type', 'https://ventpay.app/problems/idempotency-key-required');

    expect(fa_count())->toBe(0);
});

it('a még ki nem állt előlegre vár (kísérlet nélkül), és az előleg kiállása után kiáll', function () {
    [$deposit, $advance] = fa_deposit(4_000, false, 'vemoa:wait');

    $id = fa_final($deposit)->assertCreated()->json('data.id');

    expect(fa_doc($id)->state)->toBe('pending')->and((int) fa_doc($id)->attempts)->toBe(0)
        ->and($this->invoicer->issueCalls)->toBe(0);

    $this->context->bind($this->tenant->id, Mode::Test);
    $issuance = app(MerchantFiscalIssuance::class);
    $issuance->issue($advance);
    DB::table('merchant_fiscal_documents')->where('id', $id)->update(['next_attempt_at' => null]);
    $issuance->issue($id);

    expect(fa_doc($id)->state)->toBe('issued')->and($this->invoicer->lastInvoice->advanceNumber)->toBe(fa_doc($advance)->number);
});

it('a teszt világ őre áll: deklarálatlan kulccsal a valódi számlázó nem hívódik, a végszámla invoicer_key_not_test_account', function () {
    [$deposit] = fa_deposit(3_000, true, 'vemoa:guard');
    app()->forgetInstance(MerchantInvoicerAdapters::class);
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://szamlazz.example/szamla/');
    config()->set('ventpay.invoicing.szamlazz.allowed_hosts', ['szamlazz.example']);
    config()->set('ventpay.invoicing.merchant.driver', 'szamlazz');
    config()->set('ventpay.invoicing.merchant.test_key_fingerprints', []);
    Http::fake();

    $response = fa_final($deposit)->assertCreated();
    $row = fa_doc($response->json('data.id'));

    expect($row->state)->toBe('failed')->and($row->last_error_code)->toBe('invoicer_key_not_test_account')
        ->and($response->json('data.error_code'))->toBe('invoicer_key_not_test_account');
    Http::assertNothingSent();
});

it('a lezárt foglalás későbbi hátralék-fizetése a végszámla helyesbítője (v1.38.1, #155 (6)) — második végszámla nem lesz', function () {
    [$deposit] = fa_deposit(3_000, true, 'vemoa:late');
    $final = fa_final($deposit)->assertCreated()->json('data.id');

    $balance = fa_payment(MerchantPaymentPurpose::Balance, 2_000, 'vemoa:late');
    $this->context->bind($this->tenant->id, Mode::Test);
    $doc = app(MerchantFiscalIssuance::class)->openForPayment($balance);

    expect(fa_doc($doc)->kind)->toBe('correction')->and(fa_doc($doc)->parent_document_id)->toBe($final)->and(fa_count())->toBe(1);
});

it('az adatbázis is őrzi: egy foglalóhoz egy lezáró végszámla (settlement_unique) — egy MÁSIK előleggel sem', function () {
    [$deposit, $advance] = fa_deposit(3_000, true, 'vemoa:schema');
    [, $otherAdvance] = fa_deposit(3_000, true, 'vemoa:schema-other');
    $this->context->bind($this->tenant->id, Mode::Test);
    $row = (array) fa_doc($advance);

    $insert = fn (array $over) => DB::table('merchant_fiscal_documents')->insert(array_merge([
        'id' => (string) Str::uuid(), 'tenant_id' => $row['tenant_id'], 'livemode' => false, 'merchant_id' => $row['merchant_id'],
        'merchant_payment_id' => $deposit, 'customer_id' => $row['customer_id'], 'kind' => 'final_invoice', 'state' => 'pending',
        'advance_document_id' => $advance, 'currency' => 'HUF', 'gross_minor' => 3_000, 'line_description' => 'x', 'fulfilment_date' => '2026-12-20',
        'settles_deposit' => true, 'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
    ], $over));

    $insert([]);

    // A different advance passes the one-final-per-advance index: only settlement_unique stops it.
    expect(fn () => $insert(['advance_document_id' => $otherAdvance]))
        ->toThrow(UniqueConstraintViolationException::class, 'merchant_fiscal_documents_settlement_unique');
});

it('az adatbázis is őrzi: a lezáró jelző előleg nélkül nem állhat (CHECK)', function () {
    [$deposit, $advance] = fa_deposit(3_000, true, 'vemoa:schema-check');
    $this->context->bind($this->tenant->id, Mode::Test);
    $row = (array) fa_doc($advance);

    expect(fn () => DB::table('merchant_fiscal_documents')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $row['tenant_id'], 'livemode' => false, 'merchant_id' => $row['merchant_id'],
        'merchant_payment_id' => $deposit, 'customer_id' => $row['customer_id'], 'kind' => 'final_invoice', 'state' => 'failed',
        'last_error_code' => 'invoicer_rejected', 'currency' => 'HUF', 'gross_minor' => 3_000, 'line_description' => 'x',
        'fulfilment_date' => '2026-12-20', 'settles_deposit' => true, 'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class, 'merchant_fiscal_documents_settles_deposit_check');
});

it('422: a szolgáltatás napja nem lehet korábbi az előlegszámla teljesítési napjánál', function () {
    Carbon::setTestNow('2026-12-20 10:00:00');
    [$deposit] = fa_deposit(3_000, true, 'vemoa:early');
    Carbon::setTestNow('2026-12-24 10:00:00');

    fa_problem(fa_final($deposit, ['service_date' => '2026-12-19']), 422, 'service-date-before-advance');
    expect(fa_count())->toBe(0);

    fa_final($deposit, ['service_date' => '2026-12-20'])->assertCreated();
    Carbon::setTestNow();
});

it('409: a foglalónak van visszatérítése (folyamatban is) — a levonandó előleg könyvelői kérdés', function () {
    [$deposit] = fa_deposit(3_000, true, 'vemoa:refund-pending');
    $this->context->bind($this->tenant->id, Mode::Test);
    app(MerchantPayments::class)->recordRefund($deposit, new MerchantRefundDraft(
        amount: Money::of(500, new Currency('HUF', 0)), origin: RefundOrigin::Api, status: MerchantRefundStatus::Pending, providerReference: 'null_re_'.Str::random(8),
    ));
    $this->context->forget();

    fa_problem(fa_final($deposit), 409, 'deposit-refund-exists');
    expect(fa_count())->toBe(0);
});

it('a verseny: ha az ellenőrzés és a beszúrás között egy lezáró végszámla megszületett (egyedi index), 409 final-invoice-exists', function () {
    [$deposit, $advance] = fa_deposit(3_000, true, 'vemoa:race');
    [, $otherAdvance] = fa_deposit(3_000, true, 'vemoa:race-other');
    $this->context->bind($this->tenant->id, Mode::Test);
    $row = (array) fa_doc($advance);
    // The competing settlement names ANOTHER advance: the "already deducted" check on this advance
    // passes, and only the insert's unique index (settlement_unique) catches it.
    DB::table('merchant_fiscal_documents')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $row['tenant_id'], 'livemode' => false, 'merchant_id' => $row['merchant_id'],
        'merchant_payment_id' => $deposit, 'customer_id' => $row['customer_id'], 'kind' => 'final_invoice', 'state' => 'pending',
        'advance_document_id' => $otherAdvance, 'currency' => 'HUF', 'gross_minor' => 3_000, 'line_description' => 'x', 'fulfilment_date' => '2026-12-20',
        'settles_deposit' => true, 'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->context->forget();

    fa_problem(fa_final($deposit), 409, 'final-invoice-exists');
    expect(fa_count())->toBe(1);
});

it('az adatbázis is őrzi: a jelző csak végszámlán állhat, és beszúrás után nem mozdul', function () {
    [$deposit, $advance] = fa_deposit(3_000, true, 'vemoa:schema2');
    $this->context->bind($this->tenant->id, Mode::Test);

    expect(fn () => DB::table('merchant_fiscal_documents')->where('id', $advance)->update(['settles_deposit' => true]))
        ->toThrow(QueryException::class);
});

it('tulajdonság: tetszőleges foglalóra (HUF, EUR) a végszámla bruttója bitre az előleg bruttója, a nettó + áfa bitre a bruttó', function () {
    mt_srand(20261224);

    foreach (range(1, 12) as $case) {
        $currency = $case % 2 === 0 ? 'EUR' : 'HUF';
        $amount = mt_rand(1, 5_000_000);
        [$deposit, $advance] = fa_deposit($amount, true, 'vemoa:prop-'.$case, $currency);

        $id = fa_final($deposit)->assertCreated()->json('data.id');
        $row = fa_doc($id);

        expect((int) $row->gross_minor)->toBe((int) fa_doc($advance)->gross_minor)
            ->and((int) $row->gross_minor)->toBe($amount)
            ->and($row->currency)->toBe($currency)
            ->and((int) $row->net_minor + (int) $row->vat_minor)->toBe($amount)
            ->and((int) $row->vat_minor)->toBeGreaterThanOrEqual(0);
    }
});

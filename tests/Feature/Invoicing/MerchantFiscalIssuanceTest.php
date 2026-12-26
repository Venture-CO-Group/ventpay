<?php

declare(strict_types=1);

use App\Modules\Customers\Application\ForgetCustomer;
use App\Modules\Customers\Domain\CustomerNotForgettable;
use App\Modules\Invoicing\Application\IssueMerchantFiscalDocuments;
use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Contracts\MerchantBillingDetails;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalDocuments;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicers;
use App\Modules\Invoicing\Domain\InvoicePdfNotReady;
use App\Modules\Invoicing\Domain\InvoicerRejected;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\InvoiceRole;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantBuyer;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantFiscalDocumentPastRetention;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantInvoicerSettings;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantVatStatus;
use App\Modules\Invoicing\Infrastructure\MerchantInvoicerAdapters;
use App\Modules\Invoicing\Infrastructure\MerchantSecretBox;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedDocumentArchive;
use Tests\Doubles\ScriptedInvoicer;
use Tests\Doubles\ScriptedMerchantAdapters;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/*
 * Connect V7b (ADR 0012 8., HUMAN-QUEUE #152, tulajdonosi döntések 2026-12-12):
 * a merchant-bizonylatok kiállítása a merchant-eseményekből — a merchant SAJÁT
 * számlázó-fiókjából, a ventPay sorszámot nem oszt és NAV-ot nem hív. Az
 * életciklus: előlegszámla a foglaló befizetésekor, végszámla a hátralékkor
 * (az előleg levonásával), egy számla a teljes előre fizetésre és a le nem
 * mondott időpont díjára; teljes visszatérítés → sztornó, részleges →
 * helyesbítő, az előlegszámlára is. A főkönyv érintetlen: nulla tétel.
 */
const MF_KEY = 'merchant-agent-kulcs-0123456789-abcdefghij';

beforeEach(function () {
    Http::preventStrayRequests();
    // M7.8b (ADR 0014): a merchant's agent key is sealed by the KMS; the double stands in for the ring.
    bind_in_memory_sealer();
    config()->set('ventpay.invoicing.merchant.secrets_key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('ventpay.invoicing.merchant.previous_secrets_keys', '');
    config()->set('ventpay.invoicing.merchant.driver', 'null');
    config()->set('ventpay.invoicing.merchant.subject_exempt_note', 'Alanyi adómentes — Áfa tv. XIII. fejezet (teszt)');
    config()->set('ventpay.invoicing.max_attempts', 3);
    $this->loadTaxRate('HU', 'standard', 2700);
    $this->loadTaxRate('HU', 'reduced', 500);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'salon', 'name' => 'Salon', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
    $this->huf = new Currency('HUF', 0);

    $this->invoicer = new ScriptedInvoicer(
        onIssue: fn (object $request): FiscalDocumentResult => mf_result(++$this->seq),
        onFetchPdf: fn (string $id): PdfResult => new PdfResult("%PDF-1.4 {$id}"),
    );
    $this->seq = 0;
    $this->adapters = new ScriptedMerchantAdapters($this->invoicer);
    app()->instance(MerchantInvoicerAdapters::class, $this->adapters);
    $this->archive = new ScriptedDocumentArchive;
    app()->instance(DocumentArchive::class, $this->archive);

    [$this->merchant, $this->customer] = mf_parents();
    mf_configure($this->merchant, MerchantVatStatus::VatRegistered, 'standard');
    mf_buyer($this->merchant, $this->customer);
    $this->issuance = app(MerchantFiscalIssuance::class);
});

function mf_result(int $n): FiscalDocumentResult
{
    return new FiscalDocumentResult(
        externalId: 'ext-'.$n,
        number: 'ANNA-2026-'.$n,
        kind: FiscalDocumentKind::Invoice,
        isFiscal: true,
        pdf: new PdfResult('%PDF-1.4 inline'),
        navStatus: 'reported',
    );
}

/** @return array{0: string, 1: string} */
function mf_parents(): array
{
    $tenantId = app(TenantContext::class)->id();
    $merchant = (string) Str::uuid();
    $customer = (string) Str::uuid();

    DB::table('merchants')->insert([
        'id' => $merchant, 'tenant_id' => $tenantId, 'external_ref' => 'vemoa:m-'.Str::random(6), 'display_name' => 'Anna Szalon',
        'country' => 'HU', 'currency' => 'HUF', 'business_category' => 'hair_salon', 'status' => 'active',
        'charges_enabled' => true, 'payouts_enabled' => true, 'requirements' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('customers')->insert(['id' => $customer, 'tenant_id' => $tenantId, 'name' => 'Vendég Vera', 'external_ref' => 'vemoa:guest-'.Str::random(6), 'created_at' => now(), 'updated_at' => now()]);

    return [$merchant, $customer];
}

function mf_configure(string $merchant, MerchantVatStatus $status, ?string $code, string $prefix = 'ANNA', bool $sendEmail = false): void
{
    app(MerchantInvoicers::class)->configure(
        $merchant,
        'HU',
        new MerchantInvoicerSettings('hu', $sendEmail, $prefix, null, $status, $code),
        MF_KEY,
    );
}

function mf_buyer(string $merchant, string $customer, ?string $email = null): void
{
    app(MerchantBillingDetails::class)->remember($merchant, $customer, new MerchantBuyer(
        name: 'Vendég Vera', country: 'HU', postalCode: '1114', city: 'Budapest', street: 'Bartók Béla út 1.', email: $email,
    ));
}

function mf_payment(MerchantPaymentPurpose $purpose, int $amount, ?string $externalRef = 'vemoa:booking-1', ?string $merchant = null, ?string $customer = null): string
{
    $id = app(MerchantPayments::class)->record(new MerchantPaymentDraft(
        merchantId: $merchant ?? test()->merchant,
        customerId: $customer ?? test()->customer,
        purpose: $purpose,
        amount: Money::of($amount, new Currency('HUF', 0)),
        feeSchedule: PlatformFeeSchedule::none(new Currency('HUF', 0)),
        provider: 'null',
        externalRef: $externalRef,
        intentReference: 'null_pi_'.Str::random(10),
    ));
    app(MerchantPayments::class)->moveTo($id, MerchantPaymentStatus::Succeeded);

    return $id;
}

function mf_refund(string $payment, int $amount): string
{
    return app(MerchantPayments::class)->recordRefund($payment, new MerchantRefundDraft(
        amount: Money::of($amount, new Currency('HUF', 0)),
        origin: RefundOrigin::Api,
        status: MerchantRefundStatus::Succeeded,
        providerReference: 'null_re_'.Str::random(10),
    ));
}

/** Opens and issues what a payment calls for. */
function mf_issue_payment(string $payment): string
{
    $id = test()->issuance->openForPayment($payment);
    test()->issuance->issue($id);

    return $id;
}

function mf_issue_refund(string $refund): string
{
    $id = test()->issuance->openForRefund($refund);
    test()->issuance->issue($id);

    return $id;
}

function mf_doc(string $id): object
{
    return DB::table('merchant_fiscal_documents')->where('id', $id)->first();
}

function mf_events(string $name): array
{
    return DB::table('outbox_events')->where('name', $name)->orderBy('created_at')->get()
        ->map(fn (object $row): array => (array) json_decode((string) $row->payload, true))->all();
}

it('a foglaló: előlegszámla, a merchant fiókjából — a sorszám a számlázóé, a tétel a bruttóból osztva, fizetve, az előtaggal', function () {
    $payment = mf_payment(MerchantPaymentPurpose::Deposit, 12_700);

    $id = mf_issue_payment($payment);
    $row = mf_doc($id);
    $request = $this->invoicer->lastInvoice;

    expect($row->kind)->toBe('advance_invoice')
        ->and($row->state)->toBe('issued')
        ->and($row->number)->toBe('ANNA-2026-1')
        ->and([(int) $row->net_minor, (int) $row->vat_minor, (int) $row->gross_minor, (int) $row->rate_bps])->toBe([10_000, 2_700, 12_700, 2_700])
        ->and($row->tax_rate_id)->not->toBeNull()
        ->and($request->role)->toBe(InvoiceRole::Advance)
        ->and($request->amounts->rate)->toBe('27')
        ->and($request->paid)->toBeTrue()
        ->and($request->numberPrefix)->toBe('ANNA')
        ->and($request->buyer->name)->toBe('Vendég Vera')
        ->and($request->documentReference)->toBe($id)
        ->and($this->adapters->keys)->toBe([MF_KEY]);
});

it('a kiállítás a PDF-et a DocumentArchive-ba teszi, tíz év megőrzéssel, és kimegy a merchant_invoice.issued', function () {
    $payment = mf_payment(MerchantPaymentPurpose::Full, 12_700);

    $id = mf_issue_payment($payment);
    $row = mf_doc($id);

    expect($row->pdf_reference)->toBe("ventvault/{$id}.pdf")
        ->and($this->archive->stored)->toHaveCount(1)
        ->and(substr((string) $row->retain_until, 0, 4))->toBe((string) ((int) now()->format('Y') + 10));

    $events = mf_events('merchant_invoice.issued');
    expect($events)->toHaveCount(1)
        ->and($events[0])->toMatchArray([
            'merchant_fiscal_document_id' => $id, 'merchant_payment_id' => $payment, 'merchant_id' => $this->merchant,
            'kind' => 'invoice', 'number' => 'ANNA-2026-1', 'external_ref' => 'vemoa:booking-1', 'customer_ref' => DB::table('customers')->where('id', $this->customer)->value('external_ref'),
        ])
        ->and(json_encode($events[0]))->not->toContain('Vera')->not->toContain('Bartók');
    expect(DB::table('audit_logs')->where('action', 'merchant_fiscal_document.issued')->where('resource_id', $id)->count())->toBe(1);
});

it('a teljes előre fizetés EGY számla; a le nem mondott időpont díja szolgáltatási ellenérték áfával, nem kötbér', function () {
    $full = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Full, 12_700, 'vemoa:b-full'));
    $pass = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Pass, 6_350, 'vemoa:b-pass'));

    expect(mf_doc($full)->kind)->toBe('invoice')
        ->and(mf_doc($pass)->kind)->toBe('invoice')
        ->and([(int) mf_doc($pass)->net_minor, (int) mf_doc($pass)->vat_minor])->toBe([5_000, 1_350])
        ->and($this->invoicer->lastInvoice->amounts->rate)->toBe('27')
        ->and($this->invoicer->lastInvoice->lineDescription)->toBe('Szolgáltatás díja (le nem mondott időpont)');
});

it('a hátralék végszámla: az ugyanahhoz a foglaláshoz tartozó előleg számlaszámát hivatkozza, a teljes ár állításával', function () {
    $deposit = mf_payment(MerchantPaymentPurpose::Deposit, 12_700);
    $advance = mf_issue_payment($deposit);

    $balance = mf_payment(MerchantPaymentPurpose::Balance, 12_700);
    $final = mf_issue_payment($balance);
    $row = mf_doc($final);
    $request = $this->invoicer->lastInvoice;

    expect($row->kind)->toBe('final_invoice')
        ->and($row->advance_document_id)->toBe($advance)
        ->and((int) $row->gross_minor)->toBe(25_400)
        ->and([(int) $row->net_minor, (int) $row->vat_minor])->toBe([20_000, 5_400])
        ->and($request->role)->toBe(InvoiceRole::Final)
        ->and($request->advanceNumber)->toBe('ANNA-2026-1');
});

it('előleg nélküli hátralék egyszerű számla; másik foglalás előlege nem vonódik le; egy előleget csak egy végszámla von le', function () {
    mf_issue_payment(mf_payment(MerchantPaymentPurpose::Deposit, 10_000, 'vemoa:other-booking'));

    $lonely = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Balance, 5_000, 'vemoa:lonely'));
    expect(mf_doc($lonely)->kind)->toBe('invoice');

    mf_issue_payment(mf_payment(MerchantPaymentPurpose::Deposit, 10_000, 'vemoa:b2'));
    $first = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Balance, 5_000, 'vemoa:b2'));
    $second = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Balance, 5_000, 'vemoa:b2'));

    expect(mf_doc($first)->kind)->toBe('final_invoice')->and(mf_doc($second)->kind)->toBe('invoice');
});

it('a teljes visszatérítés sztornó — az előlegszámlára is; a sztornó a visszakérdezhető külső azonosítót viszi', function () {
    $payment = mf_payment(MerchantPaymentPurpose::Deposit, 12_700);
    $advance = mf_issue_payment($payment);

    $storno = mf_issue_refund(mf_refund($payment, 12_700));
    $row = mf_doc($storno);

    expect($row->kind)->toBe('storno')
        ->and($row->parent_document_id)->toBe($advance)
        ->and($row->state)->toBe('issued')
        ->and($this->invoicer->stornoCalls)->toBe(1)
        ->and($this->invoicer->lastStorno->number)->toBe('ANNA-2026-1')
        ->and($this->invoicer->lastStorno->idempotencyKey)->toBe($storno)
        ->and($this->invoicer->correctCalls)->toBe(0);
});

it('a részleges visszatérítés helyesbítő a bruttó-visszatérítés áfa-felbontásával; a maradék már nem sztornó', function () {
    $payment = mf_payment(MerchantPaymentPurpose::Full, 12_700);
    $invoice = mf_issue_payment($payment);

    $first = mf_issue_refund(mf_refund($payment, 5_000));
    $correction = $this->invoicer->lastCorrection;

    expect(mf_doc($first)->kind)->toBe('correction')
        ->and($correction->number)->toBe('ANNA-2026-1')
        ->and([$correction->amounts->net->amountMinor, $correction->amounts->vat->amountMinor, $correction->amounts->gross->amountMinor])->toBe([3_937, 1_063, 5_000])
        ->and($correction->numberPrefix)->toBe('ANNA')
        ->and(mf_doc($first)->parent_document_id)->toBe($invoice);

    $rest = mf_issue_refund(mf_refund($payment, 7_700));

    expect(mf_doc($rest)->kind)->toBe('correction')->and($this->invoicer->stornoCalls)->toBe(0);
});

it('a visszatérítés dokumentuma vár, amíg az eredeti ki nem állt; kiállítatlan eredetihez (failed) nem nyílik', function () {
    $payment = mf_payment(MerchantPaymentPurpose::Full, 12_700);
    $invoice = $this->issuance->openForPayment($payment);

    $correction = $this->issuance->openForRefund(mf_refund($payment, 2_000));
    $this->issuance->issue($correction);

    // The parent has no number yet: nothing is asked of the provider, the refund waits.
    expect(mf_doc($correction)->state)->toBe('pending')->and($this->invoicer->correctCalls)->toBe(0)->and($this->invoicer->issueCalls)->toBe(0);

    $this->issuance->issue($invoice);
    DB::table('merchant_fiscal_documents')->where('id', $correction)->update(['next_attempt_at' => now()->subMinute()]);
    $this->issuance->issue($correction);

    expect(mf_doc($correction)->state)->toBe('issued');

    // A payment whose invoice FAILED has no invoice to correct — yet. The refund is not lost:
    // it waits for the invoice, and the invoice's issue opens it (B3).
    $other = mf_payment(MerchantPaymentPurpose::Full, 9_000, 'vemoa:no-buyer', customer: mf_parents()[1]);
    $failed = $this->issuance->openForPayment($other);
    $this->issuance->issue($failed);
    expect(mf_doc($failed)->state)->toBe('failed');

    $refund = mf_refund($other, 9_000);
    expect($this->issuance->openForRefund($refund))->toBeNull();

    $guest = mf_doc($failed)->customer_id;
    mf_buyer($this->merchant, $guest);
    expect($this->issuance->requeue($this->merchant, ['buyer_data_missing'], $guest))->toBe([$failed]);
    $this->issuance->issue($failed);

    $storno = DB::table('merchant_fiscal_documents')->where('merchant_refund_id', $refund)->first();
    expect($storno)->not->toBeNull()->and($storno->kind)->toBe('storno')->and($storno->state)->toBe('issued');
});

it('alanyi adómentes merchant: AAM kulcs, nulla áfa, a kötelező szöveg a konfigurációból — a szöveg nem kódban él', function () {
    [$merchant, $customer] = mf_parents();
    mf_configure($merchant, MerchantVatStatus::SubjectExempt, null);
    mf_buyer($merchant, $customer);

    $id = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Full, 10_000, 'vemoa:ex', $merchant, $customer));
    $request = $this->invoicer->lastInvoice;

    expect(mf_doc($id)->state)->toBe('issued')
        ->and([(int) mf_doc($id)->net_minor, (int) mf_doc($id)->vat_minor])->toBe([10_000, 0])
        ->and(mf_doc($id)->rate_bps)->toBeNull()
        ->and($request->amounts->rate)->toBe('AAM')
        ->and($request->taxReference)->toBe('Alanyi adómentes — Áfa tv. XIII. fejezet (teszt)');

    // No configured text: the document is not issued without the legally required one.
    config()->set('ventpay.invoicing.merchant.subject_exempt_note', '');
    $again = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Full, 10_000, 'vemoa:ex2', $merchant, $customer));

    expect(mf_doc($again)->state)->toBe('failed')->and(mf_doc($again)->last_error_code)->toBe('tax_profile_incomplete');
});

it('az adókulcs a ventPay adótáblájából jön, a számla napján: a reduced a táblabeli sor, nem kódkonstans', function () {
    [$merchant, $customer] = mf_parents();
    mf_configure($merchant, MerchantVatStatus::VatRegistered, 'reduced');
    mf_buyer($merchant, $customer);

    $id = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Full, 10_500, 'vemoa:red', $merchant, $customer));

    expect([(int) mf_doc($id)->rate_bps, (int) mf_doc($id)->vat_minor, $this->invoicer->lastInvoice->amounts->rate])->toBe([500, 500, '5']);

    // The table has no such row in force: no rate is guessed.
    DB::connection('pgsql_owner')->table('tax_rates')->where('kind', 'reduced')->delete();
    $none = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Full, 10_500, 'vemoa:red2', $merchant, $customer));
    expect(mf_doc($none)->last_error_code)->toBe('tax_profile_incomplete');
});

it('v1.36.0: a két magyar kedvezményes kulcs — a merchant kódja (reduced_5 / reduced_18) a táblabeli sort választja, a sor azonosítóját tárolja, a számlázónak "5" / "18" megy', function (string $code, int $bps, int $gross, int $vat, string $word) {
    $rowId = $this->loadTaxRate('HU', 'reduced', $bps, code: $code);
    // The other reduced code is in force too: the merchant's code decides, not the order of the rows.
    $this->loadTaxRate('HU', 'reduced', $bps === 500 ? 1_800 : 500, code: $bps === 500 ? 'reduced_18' : 'reduced_5');
    [$merchant, $customer] = mf_parents();
    mf_configure($merchant, MerchantVatStatus::VatRegistered, $code);
    mf_buyer($merchant, $customer);

    $payment = mf_payment(MerchantPaymentPurpose::Full, $gross, 'vemoa:'.$code, $merchant, $customer);
    $id = mf_issue_payment($payment);
    $doc = mf_doc($id);

    expect($doc->state)->toBe('issued')
        ->and([(int) $doc->rate_bps, (string) $doc->tax_rate_id, (int) $doc->net_minor, (int) $doc->vat_minor, (int) $doc->gross_minor])
        ->toBe([$bps, $rowId, $gross - $vat, $vat, $gross])
        ->and($this->invoicer->lastInvoice->amounts->rate)->toBe($word);

    // A partial refund's correction inherits the parent's rate row, whatever the profile says by then.
    mf_configure($merchant, MerchantVatStatus::VatRegistered, 'standard');
    $correction = mf_doc(mf_issue_refund(mf_refund($payment, 1_000)));
    expect($correction->kind)->toBe('correction')
        ->and([(int) $correction->rate_bps, (string) $correction->tax_rate_id])->toBe([$bps, $rowId])
        ->and($this->invoicer->lastCorrection?->amounts->rate)->toBe($word);
})->with([
    'szálláshely 18%' => ['reduced_18', 1_800, 11_800, 1_800, '18'],
    'vendéglátás 5%' => ['reduced_5', 500, 10_500, 500, '5'],
]);

it('fiók nélkül a bizonylat failed/invoicer_not_configured és kimegy a merchant_invoice.failed; a beállítás után újrasorba áll és kiáll', function () {
    [$merchant, $customer] = mf_parents();
    mf_buyer($merchant, $customer);

    $id = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Full, 12_700, 'vemoa:late', $merchant, $customer));

    expect(mf_doc($id)->state)->toBe('failed')->and(mf_doc($id)->last_error_code)->toBe('invoicer_not_configured')
        ->and($this->invoicer->issueCalls)->toBe(0);
    $failed = mf_events('merchant_invoice.failed');
    expect($failed)->toHaveCount(1)->and($failed[0])->toMatchArray(['kind' => 'invoice', 'error_code' => 'invoicer_not_configured', 'retryable' => true]);

    mf_configure($merchant, MerchantVatStatus::VatRegistered, 'standard');
    expect($this->issuance->requeue($merchant, ['invoicer_not_configured']))->toHaveCount(1);
    $this->issuance->issue($id);

    expect(mf_doc($id)->state)->toBe('issued')->and(mf_doc($id)->last_error_code)->toBeNull()
        ->and(mf_events('merchant_invoice.issued'))->toHaveCount(1);
});

it('vevőadat nélkül buyer_data_missing — a vevőadat megadása a vendég hiányzó bizonylatait újrasorba állítja', function () {
    [$merchant, $customer] = mf_parents();
    mf_configure($merchant, MerchantVatStatus::VatRegistered, 'standard');

    $id = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Full, 12_700, 'vemoa:nobuyer', $merchant, $customer));
    expect(mf_doc($id)->last_error_code)->toBe('buyer_data_missing')->and($this->invoicer->issueCalls)->toBe(0);

    mf_buyer($merchant, $customer);
    expect($this->issuance->requeue($merchant, ['buyer_data_missing'], $customer))->toHaveCount(1);
    $this->issuance->issue($id);

    expect(mf_doc($id)->state)->toBe('issued')
        ->and(json_decode((string) mf_doc($id)->buyer, true)['name'])->toBe('Vendég Vera');
});

it('a szolgáltató elutasítása végleges (nincs újrapróbálás), a kódja zárt listára képződik; megerősítetlen kód nem képződik le', function () {
    $this->invoicer = new ScriptedInvoicer(
        onIssue: fn () => throw InvoicerRejected::withCode('57'),
        onFetchPdf: fn () => new PdfResult('x'),
    );
    app()->instance(MerchantInvoicerAdapters::class, new ScriptedMerchantAdapters($this->invoicer));

    $generic = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Full, 12_700, 'vemoa:r1'));
    expect(mf_doc($generic)->state)->toBe('failed')->and(mf_doc($generic)->last_error_code)->toBe('invoicer_rejected')->and($this->invoicer->issueCalls)->toBe(1);

    $this->issuance->issue($generic);
    expect($this->invoicer->issueCalls)->toBe(1);

    config()->set('ventpay.invoicing.merchant.agent_api_not_in_plan_codes', ['57']);
    $plan = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Full, 12_700, 'vemoa:r2'));
    expect(mf_doc($plan)->last_error_code)->toBe('invoicer_agent_api_not_in_plan');

    config()->set('ventpay.invoicing.merchant.agent_api_not_in_plan_codes', []);
    config()->set('ventpay.invoicing.merchant.key_invalid_codes', ['57']);
    $key = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Full, 12_700, 'vemoa:r3'));
    expect(mf_doc($key)->last_error_code)->toBe('invoicer_key_invalid');

    $failed = mf_events('merchant_invoice.failed');
    expect(array_column($failed, 'retryable', 'error_code'))->toEqualCanonicalizing(['invoicer_rejected' => false, 'invoicer_agent_api_not_in_plan' => true, 'invoicer_key_invalid' => true]);
});

it('a kiesés újrapróbálható: a következő kísérlet ELŐBB visszakérdez, és ha a számla már ott van, nem állít ki másodikat', function () {
    $calls = 0;
    $this->invoicer = new ScriptedInvoicer(
        onIssue: function () use (&$calls) {
            $calls++;

            throw InvoicerUnavailable::because('timeout');
        },
        onFetchPdf: fn () => new PdfResult('%PDF-1.4'),
        onLookup: fn (string $reference) => mf_result(9),
    );
    app()->instance(MerchantInvoicerAdapters::class, new ScriptedMerchantAdapters($this->invoicer));

    $id = $this->issuance->openForPayment(mf_payment(MerchantPaymentPurpose::Full, 12_700));
    $this->issuance->issue($id);

    expect(mf_doc($id)->state)->toBe('pending')->and((int) mf_doc($id)->attempts)->toBe(1)->and(mf_doc($id)->next_attempt_at)->not->toBeNull()
        ->and($this->invoicer->lookups)->toBe(0);

    DB::table('merchant_fiscal_documents')->where('id', $id)->update(['next_attempt_at' => now()->subMinute(), 'claimed_at' => null]);
    $this->issuance->issue($id);

    expect($this->invoicer->lookedUpFor)->toBe([$id])
        ->and($calls)->toBe(1)
        ->and(mf_doc($id)->state)->toBe('issued')->and(mf_doc($id)->number)->toBe('ANNA-2026-9');
});

it('a sztornó kiesés utáni visszakérdezése a KÜLSŐ AZONOSÍTÓRA megy, nem a rendelésszámra', function () {
    $payment = mf_payment(MerchantPaymentPurpose::Full, 12_700);
    mf_issue_payment($payment);

    $this->invoicer = new ScriptedInvoicer(
        onIssue: fn () => throw InvoicerUnavailable::because('timeout'),
        onFetchPdf: fn () => new PdfResult('x'),
    );
    $this->invoicer->onLookupByKey = fn () => mf_result(5);
    app()->instance(MerchantInvoicerAdapters::class, new ScriptedMerchantAdapters($this->invoicer));

    $storno = $this->issuance->openForRefund(mf_refund($payment, 12_700));
    $this->issuance->issue($storno);
    DB::table('merchant_fiscal_documents')->where('id', $storno)->update(['next_attempt_at' => now()->subMinute(), 'claimed_at' => null]);
    $this->issuance->issue($storno);

    expect($this->invoicer->lookedUpByKey)->toBe([$storno])->and($this->invoicer->lookedUpFor)->toBe([])
        ->and($this->invoicer->stornoCalls)->toBe(1)->and(mf_doc($storno)->state)->toBe('issued');
});

it('a kísérletek száma véges: a kimerített bizonylat abandoned, invoicer_unavailable kóddal és failed eseménnyel', function () {
    $this->invoicer = new ScriptedInvoicer(
        onIssue: fn () => throw InvoicerUnavailable::because('down'),
        onFetchPdf: fn () => new PdfResult('x'),
    );
    app()->instance(MerchantInvoicerAdapters::class, new ScriptedMerchantAdapters($this->invoicer));

    $id = $this->issuance->openForPayment(mf_payment(MerchantPaymentPurpose::Full, 12_700));

    foreach (range(1, 3) as $attempt) {
        DB::table('merchant_fiscal_documents')->where('id', $id)->update(['next_attempt_at' => now()->subMinute(), 'claimed_at' => null]);
        $this->issuance->issue($id);
    }

    expect(mf_doc($id)->state)->toBe('abandoned')->and(mf_doc($id)->last_error_code)->toBe('invoicer_unavailable')
        ->and(mf_events('merchant_invoice.failed'))->toHaveCount(1);

    $this->issuance->issue($id);
    expect($this->invoicer->issueCalls)->toBe(3);
});

it('idempotens: kétszer nyitva és kétszer kiállítva egy bizonylat, egy hívás a szolgáltatónál', function () {
    $payment = mf_payment(MerchantPaymentPurpose::Full, 12_700);

    $a = $this->issuance->openForPayment($payment);
    $b = $this->issuance->openForPayment($payment);
    $this->issuance->issue($a);
    $this->issuance->issue($a);

    $refund = mf_refund($payment, 3_000);
    $c = $this->issuance->openForRefund($refund);
    $d = $this->issuance->openForRefund($refund);

    expect($b)->toBe($a)->and($d)->toBe($c)
        ->and($this->invoicer->issueCalls)->toBe(1)
        ->and(DB::table('merchant_fiscal_documents')->count())->toBe(2);
});

it('a lejárt bérlet nélküli, élő kísérlet kizárja a másodikat: két egyidejű worker egy hívást ad', function () {
    $id = $this->issuance->openForPayment(mf_payment(MerchantPaymentPurpose::Full, 12_700));
    DB::table('merchant_fiscal_documents')->where('id', $id)->update(['claimed_at' => now(), 'attempts' => 1]);

    $this->issuance->issue($id);

    expect($this->invoicer->issueCalls)->toBe(0)->and((int) mf_doc($id)->attempts)->toBe(1);
});

it('a hiányzó PDF-archiválás nem teszi vissza a bizonylatot: kiállított marad, a következő futás pótolja', function () {
    $archive = new ScriptedDocumentArchive(onStore: fn () => throw new RuntimeException('vault down'));
    app()->instance(DocumentArchive::class, $archive);

    $id = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Full, 12_700));

    expect(mf_doc($id)->state)->toBe('issued')->and(mf_doc($id)->pdf_reference)->toBeNull()->and(mf_doc($id)->last_archive_error)->not->toBeNull();

    app()->instance(DocumentArchive::class, $this->archive);
    expect($this->issuance->due())->toContain($id);
    $this->issuance->issue($id);

    expect(mf_doc($id)->pdf_reference)->not->toBeNull()->and($this->invoicer->issueCalls)->toBe(1);
});

it('a főkönyv érintetlen: a merchant-számlák egyetlen főkönyvi tételt sem hoznak létre', function () {
    $payment = mf_payment(MerchantPaymentPurpose::Deposit, 12_700);
    mf_issue_payment($payment);
    mf_issue_refund(mf_refund($payment, 4_000));

    expect(DB::table('journal_entries')->count())->toBe(0)->and(DB::table('journal_lines')->count())->toBe(0);
});

it('az adat a bérlőhöz és a világhoz kötött: másik bérlő és az élő világ nem látja', function () {
    $id = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Full, 12_700));

    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($beta->id, Mode::Test);
    expect(DB::table('merchant_fiscal_documents')->count())->toBe(0);

    $this->context->bind($this->tenant->id, Mode::Live);
    expect(DB::table('merchant_fiscal_documents')->count())->toBe(0);

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('merchant_fiscal_documents')->where('id', $id)->count())->toBe(1);
});

it('a kiállított bizonylat számát és számait a séma védi: módosítás és törlés nem megy', function () {
    $id = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Full, 12_700));

    $tamper = fn (array $change) => fn () => DB::transaction(fn () => DB::table('merchant_fiscal_documents')->where('id', $id)->update($change));

    expect($tamper(['gross_minor' => 1]))->toThrow(QueryException::class)
        ->and($tamper(['number' => 'MASIK-1']))->toThrow(QueryException::class)
        ->and($tamper(['net_minor' => 1, 'vat_minor' => 12_699]))->toThrow(QueryException::class);
    // Retention is ten years: the application role holds no DELETE on it at all.
    expect(fn () => DB::transaction(fn () => DB::table('merchant_fiscal_documents')->where('id', $id)->delete()))->toThrow(QueryException::class);
});

it('két nyitott előleg ugyanahhoz a foglaláshoz: a végszámla nem találgat, advance_invoice_ambiguous', function () {
    mf_issue_payment(mf_payment(MerchantPaymentPurpose::Deposit, 10_000, 'vemoa:dup'));
    mf_issue_payment(mf_payment(MerchantPaymentPurpose::Deposit, 10_000, 'vemoa:dup'));

    $final = $this->issuance->openForPayment(mf_payment(MerchantPaymentPurpose::Balance, 5_000, 'vemoa:dup'));
    $row = mf_doc($final);

    expect($row->state)->toBe('failed')->and($row->last_error_code)->toBe('advance_invoice_ambiguous')
        ->and(collect(mf_events('merchant_invoice.failed'))->pluck('error_code')->all())->toContain('advance_invoice_ambiguous');
});

it('nem rendezett fizetéshez és ismeretlen visszatérítéshez nincs bizonylat; az ismeretlen azonosító sem hiba', function () {
    $payments = app(MerchantPayments::class);
    $pending = $payments->record(new MerchantPaymentDraft(
        merchantId: $this->merchant, customerId: $this->customer, purpose: MerchantPaymentPurpose::Full, amount: Money::of(1_000, $this->huf),
        feeSchedule: PlatformFeeSchedule::none($this->huf), provider: 'null', intentReference: 'null_pi_pending',
    ));

    expect($this->issuance->openForPayment($pending))->toBeNull()
        ->and($this->issuance->openForPayment((string) Str::uuid()))->toBeNull()
        ->and($this->issuance->openForRefund((string) Str::uuid()))->toBeNull()
        ->and($this->issuance->requeue($this->merchant, []))->toBe([]);

    $this->issuance->issue((string) Str::uuid());
    expect(DB::table('merchant_fiscal_documents')->count())->toBe(0);
});

it('a nem a szolgáltatótól jövő hiba kísérletként számít, a feladat újra próbálkozhat — a hiba nem nyelődik el', function () {
    $this->invoicer = new ScriptedInvoicer(
        onIssue: fn () => throw new RuntimeException('a mi hibánk'),
        onFetchPdf: fn (string $id): PdfResult => new PdfResult('%PDF'),
    );
    app()->instance(MerchantInvoicerAdapters::class, new ScriptedMerchantAdapters($this->invoicer));

    $id = $this->issuance->openForPayment(mf_payment(MerchantPaymentPurpose::Full, 12_700));

    expect(fn () => $this->issuance->issue($id))->toThrow(RuntimeException::class);

    $row = mf_doc($id);
    expect($row->state)->toBe('pending')->and((int) $row->attempts)->toBe(1)->and($row->claimed_at)->toBeNull();
});

it('a nem nyitható kulcs (más kötésű rejtjelszöveg) olyan, mintha nem lenne fiók: invoicer_not_configured', function () {
    // The old form that cannot open (the one release the reader keeps it) and a KMS form that cannot open both read as "no account".
    DB::table('merchant_invoicer_accounts')->where('merchant_id', $this->merchant)->update(['key_sealed' => null, 'key_kid' => null, 'key_ciphertext' => 'vpms1.nincs.nem-nyithato', 'key_id' => MerchantSecretBox::fromConfig()?->keyId() ?? 'v0']);

    $key = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Full, 12_700));

    expect(mf_doc($key)->last_error_code)->toBe('invoicer_not_configured');
});

it('az alanyi adómentes szülő sztornója is az adómentes alakot viszi, és a szülő kulcsát örökli a helyesbítő', function () {
    mf_configure($this->merchant, MerchantVatStatus::SubjectExempt, null);
    $payment = mf_payment(MerchantPaymentPurpose::Full, 10_000);
    mf_issue_payment($payment);

    $correction = mf_issue_refund(mf_refund($payment, 2_000));

    expect(mf_doc($correction)->kind)->toBe('correction')->and(mf_doc($correction)->rate_bps)->toBeNull()
        ->and($this->invoicer->lastCorrection->amounts->rate)->toBe('AAM');
});

it('a szülő hibakódját örökli a gyerek, ha a szülő elbukott után mégis pending bizonylata van', function () {
    $payment = mf_payment(MerchantPaymentPurpose::Full, 10_000);
    $parent = $this->issuance->openForPayment($payment);
    $refund = mf_refund($payment, 2_000);
    $child = $this->issuance->openForRefund($refund);

    DB::table('merchant_fiscal_documents')->where('id', $parent)->update(['state' => 'failed', 'last_error_code' => 'invoicer_rejected']);
    $this->issuance->issue($child);

    $row = mf_doc($child);
    expect($row->state)->toBe('failed')->and($row->last_error_code)->toBe('invoicer_rejected');
});

it('a olvasó oldal: ismeretlen/nem-uuid azonosító üres, a kiállítatlan bizonylatnak nincs PDF-je, az olvashatatlan archívum „még nincs kész"', function () {
    $documents = app(MerchantFiscalDocuments::class);
    $payment = mf_payment(MerchantPaymentPurpose::Full, 12_700);
    $id = mf_issue_payment($payment);

    expect($documents->forPayment('nem-uuid'))->toBe([])->and($documents->find('nem-uuid'))->toBeNull()
        ->and($documents->find((string) Str::uuid()))->toBeNull()
        ->and($documents->find($id)->status->value)->toBe('issued')
        ->and($documents->pdf($id)->bytes)->toStartWith('%PDF');

    app()->instance(DocumentArchive::class, new ScriptedDocumentArchive(onRetrieve: fn () => throw new RuntimeException('archívum hiba')));
    expect(fn () => $documents->pdf($id))->toThrow(InvoicePdfNotReady::class)
        ->and(fn () => $documents->pdf((string) Str::uuid()))->toThrow(InvoicePdfNotReady::class);
});

it('a feladat újrapróbálási rendje a belső ütemezést követi, a végső bukás naplózott', function () {
    $job = new IssueMerchantFiscalDocuments($this->tenant->id, Mode::Test, 'document', (string) Str::uuid());

    expect($job->backoff())->toHaveCount($job->tries - 1)->and($job->uniqueId())->toContain('document');

    Log::spy();
    $job->failed(new RuntimeException('x'));
    Log::shouldHaveReceived('error')->once();
});

it('B3: a visszatérítés a fizetés bizonylata ELŐTT érkezik: előbb az eredeti, aztán a sztornó — semmi nem vész el', function () {
    $payment = mf_payment(MerchantPaymentPurpose::Full, 12_700);
    $refund = mf_refund($payment, 12_700);
    app(MerchantPayments::class)->moveTo($payment, MerchantPaymentStatus::Refunded);

    // The refund job runs first: no primary exists.
    $child = $this->issuance->openForRefund($refund);
    expect($child)->not->toBeNull()
        ->and(DB::table('merchant_fiscal_documents')->where('merchant_payment_id', $payment)->count())->toBe(2);

    $this->issuance->issue($child);
    expect(mf_doc($child)->state)->toBe('pending');

    $primary = DB::table('merchant_fiscal_documents')->where('merchant_payment_id', $payment)->whereIn('kind', ['invoice'])->value('id');
    $this->issuance->issue($primary);
    DB::table('merchant_fiscal_documents')->where('id', $child)->update(['next_attempt_at' => now()->subMinute()]);
    $this->issuance->issue($child);

    expect(mf_doc($primary)->state)->toBe('issued')->and(mf_doc($child)->state)->toBe('issued')->and(mf_doc($child)->kind)->toBe('storno');
});

it('B3: a már visszatérített fizetés bizonylata: kiállítás, utána a sztornó/helyesbítő minden visszatérítéshez', function () {
    $payment = mf_payment(MerchantPaymentPurpose::Full, 12_700);
    $r1 = mf_refund($payment, 2_000);
    $r2 = mf_refund($payment, 3_000);
    app(MerchantPayments::class)->moveTo($payment, MerchantPaymentStatus::PartiallyRefunded);

    $primary = $this->issuance->openForPayment($payment);
    $this->issuance->issue($primary);

    $children = DB::table('merchant_fiscal_documents')->whereNotNull('merchant_refund_id')->orderBy('created_at')->get();
    expect(mf_doc($primary)->state)->toBe('issued')->and($children)->toHaveCount(2)
        ->and($children->pluck('merchant_refund_id')->sort()->values()->all())->toBe(collect([$r1, $r2])->sort()->values()->all())
        ->and($children->pluck('kind')->unique()->all())->toBe(['correction'])
        ->and($children->pluck('state')->unique()->all())->toBe(['issued']);
});

it('B1: a lejárt bérletű, lassú visszakérdezés után a másik worker a tulajdonos — az első már nem küld', function () {
    $id = $this->issuance->openForPayment(mf_payment(MerchantPaymentPurpose::Full, 12_700));
    DB::table('merchant_fiscal_documents')->where('id', $id)->update(['attempts' => 1]);

    $nested = false;
    $second = new ScriptedInvoicer(
        onIssue: fn () => mf_result(++$this->seq),
        onFetchPdf: fn (string $i): PdfResult => new PdfResult('%PDF'),
        onLookup: function () use (&$nested, $id) {
            if (! $nested) {
                $nested = true;
                // The first worker's lookup is so slow that its lease lapsed and another worker took over.
                DB::table('merchant_fiscal_documents')->where('id', $id)->update(['claimed_at' => now()->subHour()]);
                $this->issuance->issue($id);
            }

            return null;
        },
    );
    app()->instance(MerchantInvoicerAdapters::class, new ScriptedMerchantAdapters($second));

    $this->issuance->issue($id);

    expect($second->issueCalls)->toBe(1)->and(mf_doc($id)->state)->toBe('issued');
});

it('B1: a merchant-bérlet hosszabb, mint a legrosszabb kísérlet (két hívás időtúllépéssel és kapcsolódással)', function () {
    expect((int) config('ventpay.invoicing.merchant.claim_lease_seconds'))->toBeGreaterThan(2 * (30 + 10));
});

it('B2: a vendég elfelejtése törli a vevőadat-sort, a bizonylat pillanatképe marad; élő bizonylat mellett megtagadja', function () {
    $payment = mf_payment(MerchantPaymentPurpose::Full, 12_700);
    $open = $this->issuance->openForPayment($payment);

    expect(fn () => app(ForgetCustomer::class)->handle($this->customer))
        ->toThrow(CustomerNotForgettable::class);
    expect(DB::table('merchant_fiscal_buyers')->where('customer_id', $this->customer)->count())->toBe(1);

    $this->issuance->issue($open);
    app(ForgetCustomer::class)->handle($this->customer);

    expect(DB::table('merchant_fiscal_buyers')->where('customer_id', $this->customer)->count())->toBe(0)
        ->and(mf_doc($open)->state)->toBe('issued')
        ->and(json_decode((string) mf_doc($open)->buyer, true)['name'])->toBe('Vendég Vera');

    // A failed (not issued) document blocks too.
    [, $other] = mf_parents();
    $failed = $this->issuance->openForPayment(mf_payment(MerchantPaymentPurpose::Full, 5_000, 'vemoa:x', customer: $other));
    $this->issuance->issue($failed);
    expect(mf_doc($failed)->state)->toBe('failed')
        ->and(fn () => app(ForgetCustomer::class)->handle($other))
        ->toThrow(CustomerNotForgettable::class);
});

it('a második hátralék ugyanahhoz a foglaláshoz sima számla (az előleget az első vonta le) — soha nem null', function () {
    mf_issue_payment(mf_payment(MerchantPaymentPurpose::Deposit, 10_000, 'vemoa:race'));
    $first = $this->issuance->openForPayment(mf_payment(MerchantPaymentPurpose::Balance, 5_000, 'vemoa:race'));
    // The first balance took the advance; a second, racing balance saw it open a moment earlier.
    $second = $this->issuance->openForPayment(mf_payment(MerchantPaymentPurpose::Balance, 5_000, 'vemoa:race'));

    expect(mf_doc($first)->kind)->toBe('final_invoice')->and($second)->not->toBeNull()->and(mf_doc($second)->kind)->toBe('invoice');
});

it('SHOULD: részben visszatérített előleg mellett a végszámla emberre vár (a levonás módja könyvelői kérdés)', function () {
    $deposit = mf_payment(MerchantPaymentPurpose::Deposit, 10_000, 'vemoa:part');
    mf_issue_payment($deposit);
    mf_refund($deposit, 1_000);
    app(MerchantPayments::class)->moveTo($deposit, MerchantPaymentStatus::PartiallyRefunded);

    $final = $this->issuance->openForPayment(mf_payment(MerchantPaymentPurpose::Balance, 5_000, 'vemoa:part'));

    expect(mf_doc($final)->state)->toBe('failed')->and(mf_doc($final)->last_error_code)->toBe('advance_invoice_ambiguous');
});

it('SHOULD: az advance_invoice_ambiguous nem nyitható újra — világos hibával', function () {
    mf_issue_payment(mf_payment(MerchantPaymentPurpose::Deposit, 10_000, 'vemoa:amb'));
    mf_issue_payment(mf_payment(MerchantPaymentPurpose::Deposit, 10_000, 'vemoa:amb'));
    $final = $this->issuance->openForPayment(mf_payment(MerchantPaymentPurpose::Balance, 5_000, 'vemoa:amb'));

    expect(fn () => $this->issuance->reopen($final, 'javítva', 'anna'))->toThrow(InvalidArgumentException::class, 'advance_invoice_ambiguous')
        ->and(mf_doc($final)->state)->toBe('failed');
});

it('SHOULD: kiállítás után a vevő és a sor szövege is fagyott', function () {
    $id = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Full, 12_700));
    $tamper = fn (array $change) => fn () => DB::transaction(fn () => DB::table('merchant_fiscal_documents')->where('id', $id)->update($change));

    expect($tamper(['buyer' => json_encode(['name' => 'Más'])]))->toThrow(QueryException::class)
        ->and($tamper(['line_description' => 'Más']))->toThrow(QueryException::class);
});

it('egy már kiállított eredeti mellett a bizonylat nélküli visszatérítés a következő issue()-ra megnyílik (összeomlás a két lépés között)', function () {
    $payment = mf_payment(MerchantPaymentPurpose::Full, 12_700);
    $primary = mf_issue_payment($payment);
    $refund = mf_refund($payment, 12_700);

    expect(DB::table('merchant_fiscal_documents')->where('merchant_refund_id', $refund)->count())->toBe(0);

    $this->issuance->issue($primary);

    $storno = DB::table('merchant_fiscal_documents')->where('merchant_refund_id', $refund)->first();
    expect($storno)->not->toBeNull()->and($storno->state)->toBe('issued')->and($storno->kind)->toBe('storno');
});

it('az eredeti hibáját örökölt gyerek újranyílik, ha az eredeti (újranyitás után) kiállt; a saját hibás gyerek nem', function () {
    $payment = mf_payment(MerchantPaymentPurpose::Full, 12_700);
    $primary = $this->issuance->openForPayment($payment);
    $refund = mf_refund($payment, 2_000);
    $child = $this->issuance->openForRefund($refund);

    // The provider refuses the invoice; the child inherits the refusal.
    $this->invoicer = new ScriptedInvoicer(
        onIssue: fn () => throw new InvoicerRejected('E1', 'x'),
        onFetchPdf: fn (string $i): PdfResult => new PdfResult('%PDF'),
    );
    app()->instance(MerchantInvoicerAdapters::class, new ScriptedMerchantAdapters($this->invoicer));
    $this->issuance->issue($primary);
    $this->issuance->issue($child);
    expect(mf_doc($primary)->state)->toBe('failed')->and(mf_doc($child)->state)->toBe('failed')
        ->and(mf_doc($child)->last_error_code)->toBe('invoicer_rejected')->and((bool) mf_doc($child)->inherited_failure)->toBeTrue();

    // A person fixes it and reopens the parent: it issues, and the child follows.
    $good = new ScriptedInvoicer(
        onIssue: fn () => mf_result(++$this->seq),
        onFetchPdf: fn (string $i): PdfResult => new PdfResult('%PDF'),
    );
    app()->instance(MerchantInvoicerAdapters::class, new ScriptedMerchantAdapters($good));
    $this->issuance->reopen($primary, 'javítva', 'anna');
    $this->issuance->issue($primary);

    expect(mf_doc($primary)->state)->toBe('issued')->and(mf_doc($child)->state)->toBe('issued')->and((bool) mf_doc($child)->inherited_failure)->toBeFalse();
});

it('v1.36.0: a tíz évnél régebbi, soha ki nem állt bizonylat nem kerül vissza a sorba — a megőrzés után a pillanatkép már nincs, a mai vevőadattal nem állhat ki', function () {
    config()->set('ventpay.retention.merchant_fiscal_years', 10);
    [$merchant, $customer] = mf_parents();
    mf_configure($merchant, MerchantVatStatus::VatRegistered, 'standard');
    $old = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Full, 12_700, 'vemoa:regi', $merchant, $customer));
    $fresh = mf_issue_payment(mf_payment(MerchantPaymentPurpose::Full, 12_700, 'vemoa:friss', $merchant, $customer));
    expect([mf_doc($old)->state, mf_doc($old)->last_error_code])->toBe(['failed', 'buyer_data_missing']);
    // Created eleven years ago (the retention purge has nulled — or would null — its snapshot).
    DB::table('merchant_fiscal_documents')->where('id', $old)->update(['created_at' => now()->subYears(11)]);
    mf_buyer($merchant, $customer);

    // The automatic requeue (new billing details) passes it over; the young one goes back.
    expect($this->issuance->requeue($merchant, ['buyer_data_missing'], $customer))->toBe([$fresh])
        ->and(mf_doc($old)->state)->toBe('failed');

    // An operator's reopen is refused with a clear reason.
    expect(fn () => $this->issuance->reopen($old, 'javítva', 'anna'))
        ->toThrow(MerchantFiscalDocumentPastRetention::class, 'retention');
    expect(mf_doc($old)->state)->toBe('failed');
});

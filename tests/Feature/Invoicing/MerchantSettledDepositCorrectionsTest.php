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
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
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
 * v1.38.1 — TULAJDONOSI DÖNTÉS (2026-12-25, HUMAN-QUEUE #155 (6)): egy LEZÁRÓ
 * („időpont után", `settles_deposit`) végszámla után
 *   - a hátralék-fizetés a végszámla NÖVELŐ helyesbítője (nem sima számla),
 *   - a foglaló visszatérítése a végszámla CSÖKKENTŐ helyesbítője, teljes
 *     visszatérítésnél (és korábbi helyesbítő nélkül) a sztornója —
 *     nem az előlegszámla helyesbítője,
 *   - a hátralék visszatérítése szintén a végszámla csökkentő helyesbítője.
 * A meglévő V7b-gépezet: fajták, szülő-hivatkozás, idempotens nyitás, a sor a
 * postaláda, a fagyasztó trigger. Aranyminta nem változik.
 */
const SD_KEY = 'merchant-agent-kulcs-0123456789-abcdefghij';
const SD_SCOPES = 'merchants.read merchants.write merchants.invoicer.write merchant_payments.read merchant_payments.write';

beforeEach(function () {
    Http::preventStrayRequests();
    // M7.8b (ADR 0014): a merchant's agent key is sealed by the KMS; the double stands in for the ring.
    bind_in_memory_sealer();
    config()->set('ventpay.invoicing.merchant.secrets_key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('ventpay.invoicing.merchant.driver', 'null');
    $this->loadTaxRate('HU', 'standard', 2700);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'sd-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => explode(' ', SD_SCOPES), 'customer_ref_prefix' => 'vemoa']);

    $this->seq = 0;
    $this->invoicer = new ScriptedInvoicer(
        onIssue: fn () => new FiscalDocumentResult('ext-'.(++$this->seq), 'ANNA-2026-'.$this->seq, FiscalDocumentKind::Invoice, true, new PdfResult('%PDF-1.4'), 'reported'),
        onFetchPdf: fn (string $id) => new PdfResult("%PDF-1.4 {$id}"),
    );
    app()->instance(MerchantInvoicerAdapters::class, new ScriptedMerchantAdapters($this->invoicer));
    app()->instance(DocumentArchive::class, new ScriptedDocumentArchive);

    $this->merchant = (string) $this->withHeaders(sd_headers())->postJson('/v1/merchants', [
        'external_ref' => 'vemoa:salon_1', 'legal_form' => 'sole_proprietor', 'legal_name' => 'Kiss Anna e.v.', 'display_name' => 'Anna Szalon',
        'tax_number' => '12345678-1-12', 'email' => 'anna@example.test', 'business_category' => 'hair_salon', 'country' => 'HU', 'currency' => 'HUF',
    ])->assertCreated()->json('data.id');

    $this->context->bind($this->tenant->id, Mode::Test);
    $this->customer = app(Customers::class)->create('vemoa:guest-1', null, 'vemoa:guest-1')->id;
    app(MerchantInvoicers::class)->configure($this->merchant, 'HU', new MerchantInvoicerSettings('hu', false, 'ANNA', null, MerchantVatStatus::VatRegistered, 'standard'), SD_KEY);
    app(MerchantBillingDetails::class)->remember($this->merchant, $this->customer, new MerchantBuyer('Vendég Vera', 'HU', '1114', 'Budapest', 'Bartók Béla út 1.'));
    $this->context->forget();
});

function sd_headers(): array
{
    return ['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'vemoa', 'tenant_id' => test()->tenant->id, 'scope' => SD_SCOPES,
    ])), 'Accept' => 'application/json', 'Idempotency-Key' => 'sd-'.Str::random(12)];
}

function sd_issuance(): MerchantFiscalIssuance
{
    app(TenantContext::class)->bind(test()->tenant->id, Mode::Test);

    return app(MerchantFiscalIssuance::class);
}

function sd_currency(string $code): Currency
{
    return new Currency($code, $code === 'HUF' ? 0 : 2);
}

function sd_payment(MerchantPaymentPurpose $purpose, int $amount, string $booking, string $currency = 'HUF'): string
{
    $context = app(TenantContext::class);
    $context->bind(test()->tenant->id, Mode::Test);
    $payments = app(MerchantPayments::class);
    $id = $payments->record(new MerchantPaymentDraft(
        merchantId: test()->merchant, customerId: test()->customer, purpose: $purpose,
        amount: Money::of($amount, sd_currency($currency)), feeSchedule: PlatformFeeSchedule::none(sd_currency($currency)),
        provider: 'null', externalRef: $booking, intentReference: 'null_pi_'.Str::random(10),
    ));
    $payments->moveTo($id, MerchantPaymentStatus::Succeeded);
    $context->forget();

    return $id;
}

/**
 * A booking paid only as a deposit, settled "after the appointment": the advance and the
 * settling final invoice, both issued unless told otherwise.
 *
 * @return array{0: string, 1: string, 2: string} deposit payment, advance, final invoice
 */
function sd_settled(int $deposit, string $booking, string $currency = 'HUF', bool $issueFinal = true): array
{
    $payment = sd_payment(MerchantPaymentPurpose::Deposit, $deposit, $booking, $currency);
    $issuance = sd_issuance();
    $advance = $issuance->openForPayment($payment);
    $issuance->issue($advance);
    $final = $issuance->openFinalAfterAppointment($payment, null);
    $issueFinal ? $issuance->issue($final) : null;
    app(TenantContext::class)->forget();

    return [$payment, $advance, $final];
}

function sd_refund(string $payment, int $amount, string $currency = 'HUF'): string
{
    $context = app(TenantContext::class);
    $context->bind(test()->tenant->id, Mode::Test);
    $id = app(MerchantPayments::class)->recordRefund($payment, new MerchantRefundDraft(
        amount: Money::of($amount, sd_currency($currency)), origin: RefundOrigin::Api, status: MerchantRefundStatus::Succeeded, providerReference: 'null_re_'.Str::random(10),
    ));
    // Left bound: the caller hands the id straight to the issuance.

    return $id;
}

function sd_doc(string $id): object
{
    return app(TenantContext::class)->runFor(test()->tenant->id, fn () => DB::table('merchant_fiscal_documents')->where('id', $id)->first(), Mode::Test);
}

/** @return list<object> */
function sd_children(string $parent): array
{
    return app(TenantContext::class)->runFor(test()->tenant->id, fn () => DB::table('merchant_fiscal_documents')->where('parent_document_id', $parent)->orderBy('created_at')->get()->all(), Mode::Test);
}

it('hátralék a lezárt foglaláson: a végszámla NÖVELŐ helyesbítője — a hátralék bruttója, a végszámla kulcsán, pozitív tétellel', function () {
    Carbon::setTestNow('2026-12-25 10:00:00');
    [, , $final] = sd_settled(3_000, 'vemoa:late');
    $balance = sd_payment(MerchantPaymentPurpose::Balance, 2_000, 'vemoa:late');

    $issuance = sd_issuance();
    $id = $issuance->openForPayment($balance);
    $row = sd_doc($id);

    expect($row->kind)->toBe('correction')
        ->and($row->parent_document_id)->toBe($final)
        ->and($row->merchant_payment_id)->toBe($balance)
        ->and($row->merchant_refund_id)->toBeNull()
        ->and((int) $row->gross_minor)->toBe(2_000)
        ->and($row->state)->toBe('pending')
        // Idempotent: the payment's own document is this correction — asking again opens nothing.
        ->and($issuance->openForPayment($balance))->toBe($id)
        ->and(DB::table('merchant_fiscal_documents')->where('kind', 'invoice')->count())->toBe(0)
        ->and(DB::table('merchant_fiscal_documents')->where('kind', 'final_invoice')->count())->toBe(1);

    $issuance->issue($id);
    $row = sd_doc($id);
    $request = $this->invoicer->lastCorrection;

    expect($row->state)->toBe('issued')
        ->and($request->increases)->toBeTrue()
        ->and($request->number)->toBe(sd_doc($final)->number)
        ->and($request->amounts->gross->amountMinor)->toBe(2_000)
        ->and($request->amounts->net->plus($request->amounts->vat)->amountMinor)->toBe(2_000)
        ->and((int) $row->rate_bps)->toBe((int) sd_doc($final)->rate_bps)
        ->and($row->tax_rate_id)->toBe(sd_doc($final)->tax_rate_id)
        ->and((int) $row->net_minor + (int) $row->vat_minor)->toBe(2_000);

    $list = $this->withHeaders(sd_headers())->getJson("/v1/merchant-payments/{$balance}/fiscal-documents")->assertOk()->json('data');
    expect(array_column($list, 'kind'))->toBe(['correction']);
    Carbon::setTestNow();
});

it('a foglaló részleges visszatérítése a lezárás után a VÉGSZÁMLA csökkentő helyesbítője — az előlegszámlához nem nyúl', function () {
    [$deposit, $advance, $final] = sd_settled(10_000, 'vemoa:part');

    $id = sd_issuance()->openForRefund(sd_refund($deposit, 4_000));
    sd_issuance()->issue($id);
    $row = sd_doc($id);

    expect($row->kind)->toBe('correction')
        ->and($row->parent_document_id)->toBe($final)
        ->and((int) $row->gross_minor)->toBe(4_000)
        ->and($row->state)->toBe('issued')
        ->and($this->invoicer->lastCorrection->increases)->toBeFalse()
        ->and($this->invoicer->lastCorrection->number)->toBe(sd_doc($final)->number)
        ->and(sd_children($advance))->toBe([]);
});

it('a foglaló TELJES visszatérítése a lezárás után a végszámla sztornója (helyesbítő nélkül) — az előlegszámlához nem nyúl', function () {
    [$deposit, $advance, $final] = sd_settled(10_000, 'vemoa:full');

    $id = sd_issuance()->openForRefund(sd_refund($deposit, 10_000));
    sd_issuance()->issue($id);
    $row = sd_doc($id);

    expect($row->kind)->toBe('storno')
        ->and($row->parent_document_id)->toBe($final)
        ->and((int) $row->gross_minor)->toBe(10_000)
        ->and($row->state)->toBe('issued')
        ->and($this->invoicer->lastStorno->number)->toBe(sd_doc($final)->number)
        ->and(sd_children($advance))->toBe([]);
});

it('hátralék-helyesbítő után a foglaló teljes visszatérítése már helyesbítő, nem sztornó; a hátralék visszatérítése is a végszámlát csökkenti', function () {
    [$deposit, , $final] = sd_settled(3_000, 'vemoa:mix');
    $balance = sd_payment(MerchantPaymentPurpose::Balance, 2_000, 'vemoa:mix');
    $issuance = sd_issuance();
    $issuance->issue($issuance->openForPayment($balance));

    $depositRefund = $issuance->openForRefund(sd_refund($deposit, 3_000));
    $balanceRefund = sd_issuance()->openForRefund(sd_refund($balance, 500));

    expect(sd_doc($depositRefund)->kind)->toBe('correction')
        ->and(sd_doc($depositRefund)->parent_document_id)->toBe($final)
        ->and((int) sd_doc($depositRefund)->gross_minor)->toBe(3_000)
        ->and(sd_doc($balanceRefund)->kind)->toBe('correction')
        ->and(sd_doc($balanceRefund)->parent_document_id)->toBe($final)
        ->and((int) sd_doc($balanceRefund)->gross_minor)->toBe(500)
        ->and(collect(sd_children($final))->pluck('kind')->all())->toBe(['correction', 'correction', 'correction']);
});

it('sztornózott végszámla után nincs helyesbítő egy sztornózott számlán: a hátralék sima számlát kap', function () {
    [$deposit] = sd_settled(3_000, 'vemoa:stornoed');
    $issuance = sd_issuance();
    $issuance->issue($issuance->openForRefund(sd_refund($deposit, 3_000)));

    $balance = sd_payment(MerchantPaymentPurpose::Balance, 2_000, 'vemoa:stornoed');

    expect(sd_doc(sd_issuance()->openForPayment($balance))->kind)->toBe('invoice');
});

it('a még ki nem állt végszámlára vár (kísérlet nélkül); ha elbukik, a helyesbítő örökli, és a végszámla kiállása után ő is kiáll', function () {
    [$deposit, , $final] = sd_settled(3_000, 'vemoa:wait', 'HUF', false);
    $balance = sd_payment(MerchantPaymentPurpose::Balance, 2_000, 'vemoa:wait');
    $issuance = sd_issuance();
    $correction = $issuance->openForPayment($balance);

    $issuance->issue($correction);
    expect(sd_doc($correction)->state)->toBe('pending')->and((int) sd_doc($correction)->attempts)->toBe(0);

    // The final invoice fails; the correction inherits its cause, a refund meanwhile has nothing to correct.
    DB::table('merchant_fiscal_documents')->where('id', $final)->update(['state' => 'failed', 'last_error_code' => 'invoicer_rejected']);
    DB::table('merchant_fiscal_documents')->where('id', $correction)->update(['next_attempt_at' => null]);
    $issuance->issue($correction);
    $refund = sd_refund($deposit, 1_000);

    expect(sd_doc($correction)->state)->toBe('failed')
        ->and(sd_doc($correction)->last_error_code)->toBe('invoicer_rejected')
        ->and((bool) sd_doc($correction)->inherited_failure)->toBeTrue()
        ->and(sd_issuance()->openForRefund($refund))->toBeNull();

    // A person puts the final invoice back: once it issues, both follow — in order.
    sd_issuance()->reopen($final, 'a merchant fiókja rendben', 'ops');
    sd_issuance()->issue($final);

    $children = sd_children($final);

    expect(sd_doc($final)->state)->toBe('issued')
        ->and(sd_doc($correction)->state)->toBe('issued')
        ->and(collect($children)->pluck('state')->all())->toBe(['issued', 'issued'])
        ->and(collect($children)->firstWhere('merchant_refund_id', $refund)->kind)->toBe('correction');
});

it('az egyeztető söprés a helyesbítővel számlázott hátralékot nem nyitja újra (nincs második bizonylat, nincs ismételt audit)', function () {
    Carbon::setTestNow('2026-12-25 10:00:00');
    sd_settled(3_000, 'vemoa:sweep');
    $balance = sd_payment(MerchantPaymentPurpose::Balance, 2_000, 'vemoa:sweep');
    $correction = sd_issuance()->openForPayment($balance);
    Carbon::setTestNow('2026-12-25 12:00:00');

    $result = sd_issuance()->reconcileMissing(Carbon::parse('2026-12-24 00:00:00'), Carbon::parse('2026-12-25 11:30:00'), 100);

    expect($result['opened'])->toBe([])
        ->and(DB::table('merchant_fiscal_documents')->where('merchant_payment_id', $balance)->pluck('id')->all())->toBe([$correction]);
    Carbon::setTestNow();
});

it('az adatbázis is őrzi: a fizetés saját bizonylata egy — számla ÉS hátralék-helyesbítő ugyanarra a fizetésre nem', function () {
    [, , $final] = sd_settled(3_000, 'vemoa:schema');
    $balance = sd_payment(MerchantPaymentPurpose::Balance, 2_000, 'vemoa:schema');
    $own = sd_issuance()->openForPayment($balance);
    $row = (array) sd_doc($own);

    $insert = fn (array $over) => DB::transaction(fn () => DB::table('merchant_fiscal_documents')->insert(array_merge([
        'id' => (string) Str::uuid(), 'tenant_id' => $row['tenant_id'], 'livemode' => false, 'merchant_id' => $row['merchant_id'],
        'merchant_payment_id' => $balance, 'customer_id' => $row['customer_id'], 'kind' => 'invoice', 'state' => 'pending',
        'currency' => 'HUF', 'gross_minor' => 2_000, 'line_description' => 'x', 'fulfilment_date' => '2026-12-20',
        'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
    ], $over)));

    expect(fn () => $insert([]))->toThrow(UniqueConstraintViolationException::class, 'merchant_fiscal_documents_payment_own_unique')
        ->and(fn () => $insert(['kind' => 'correction', 'parent_document_id' => $final]))->toThrow(UniqueConstraintViolationException::class, 'merchant_fiscal_documents_payment_own_unique')
        // A storno always answers a refund; a correction always names what it corrects.
        ->and(fn () => $insert(['kind' => 'storno', 'parent_document_id' => $final, 'merchant_payment_id' => $row['merchant_payment_id']]))->toThrow(QueryException::class, 'merchant_fiscal_documents_reversal_check')
        ->and(fn () => $insert(['kind' => 'correction']))->toThrow(QueryException::class, 'merchant_fiscal_documents_reversal_check')
        // The kind of its own refund-less correction: frozen like the rest of the identity.
        ->and(fn () => DB::table('merchant_fiscal_documents')->where('id', $own)->update(['parent_document_id' => null]))->toThrow(QueryException::class);
});

/** What the tax authority has of the final invoice: its gross and its ISSUED corrections (a storno: zero). */
function sd_fiscal_total(string $final): int
{
    $total = (int) sd_doc($final)->gross_minor;

    foreach (sd_children($final) as $child) {
        if ($child->state !== 'issued') {
            continue;
        }

        if ($child->kind === 'storno') {
            return 0;
        }

        $total += $child->merchant_refund_id === null ? (int) $child->gross_minor : -(int) $child->gross_minor;
    }

    return $total;
}

/** How many times an outbox alarm of this name was recorded (each one: the log, the bell, the operator mail). */
function sd_alarms(string $name): int
{
    return app(TenantContext::class)->runFor(test()->tenant->id, fn () => DB::table('outbox_events')->where('name', $name)->count(), Mode::Test);
}

function sd_fail(string $id, string $state = 'abandoned', string $code = 'invoicer_unavailable'): void
{
    app(TenantContext::class)->runFor(test()->tenant->id, fn () => DB::table('merchant_fiscal_documents')->where('id', $id)
        ->update(['state' => $state, 'last_error_code' => $code, 'claimed_at' => null, 'next_attempt_at' => null]), Mode::Test);
}

it('BLOCKING (#181 review): elbukott növelő után a hátralék visszatérítésének nincs mit csökkentenie — a végszámla soha nem megy nulla alá; a növelő kiállása után a csökkentő is jön', function () {
    // The reviewer's case: deposit 10 000, final 10 000, a balance of 50 000 whose increase is abandoned.
    [$deposit, , $final] = sd_settled(10_000, 'vemoa:abandoned');
    $balance = sd_payment(MerchantPaymentPurpose::Balance, 50_000, 'vemoa:abandoned');
    $increase = sd_issuance()->openForPayment($balance);
    sd_fail($increase);

    $balanceRefund = sd_refund($balance, 50_000);

    expect(sd_issuance()->openForRefund($balanceRefund))->toBeNull()
        ->and(collect(sd_children($final))->where('merchant_refund_id', $balanceRefund)->all())->toBe([])
        ->and(json_decode((string) DB::table('audit_logs')->where('action', 'merchant_fiscal_document.refund_without_invoice')->where('resource_id', $balance)->value('changes'), true))
        ->toMatchArray(['merchant_refund_id' => $balanceRefund, 'blocked_by_document_id' => $increase])
        // Somebody is told — once, however often the refund event is redelivered.
        ->and(sd_issuance()->openForRefund($balanceRefund))->toBeNull()
        ->and(sd_alarms('merchant_invoice.refund_blocked'))->toBe(1)
        ->and(config('ventpay.outbox.alarms'))->toContain('merchant_invoice.refund_blocked')
        ->and(config('ventpay.alerts.mail_alarms'))->toContain('merchant_invoice.refund_blocked');

    // The deposit's full refund meanwhile: a correction (the final invoice has a correction row), measured on what stands.
    $depositDoc = sd_issuance()->openForRefund(sd_refund($deposit, 10_000));
    sd_issuance()->issue($depositDoc);

    expect(sd_doc($depositDoc)->kind)->toBe('correction')
        ->and(sd_doc($depositDoc)->state)->toBe('issued')
        ->and(sd_fiscal_total($final))->toBe(0);

    // A person puts the increase back: it issues, and the balance's refund follows it — never before.
    sd_issuance()->reopen($increase, 'a számlázó újra elérhető', 'ops');
    sd_issuance()->issue($increase);
    $decrease = collect(sd_children($final))->firstWhere('merchant_refund_id', $balanceRefund);

    expect(sd_doc($increase)->state)->toBe('issued')
        ->and($decrease)->not->toBeNull()
        ->and($decrease->state)->toBe('issued')
        ->and((int) $decrease->gross_minor)->toBe(50_000)
        ->and(sd_fiscal_total($final))->toBe(0);
});

it('BLOCKING (#181 review): a még függő növelőt a hátralék csökkentője nem előzheti meg — vár (kísérlet nélkül), és ha a növelő elbukik, örökli', function () {
    [, , $final] = sd_settled(10_000, 'vemoa:pending-inc');
    $balance = sd_payment(MerchantPaymentPurpose::Balance, 5_000, 'vemoa:pending-inc');
    $increase = sd_issuance()->openForPayment($balance);

    $decrease = sd_issuance()->openForRefund(sd_refund($balance, 5_000));
    sd_issuance()->issue($decrease);

    expect(sd_doc($decrease)->kind)->toBe('correction')
        ->and(sd_doc($decrease)->state)->toBe('pending')
        ->and((int) sd_doc($decrease)->attempts)->toBe(0)
        ->and($this->invoicer->correctCalls)->toBe(0)
        ->and(sd_fiscal_total($final))->toBe(10_000);

    // The increase is refused: the decrease inherits its cause (an outage would keep it waiting instead).
    sd_fail($increase, 'failed', 'invoicer_rejected');
    DB::table('merchant_fiscal_documents')->where('id', $decrease)->update(['next_attempt_at' => null]);
    sd_issuance()->issue($decrease);

    expect(sd_doc($decrease)->state)->toBe('failed')
        ->and((bool) sd_doc($decrease)->inherited_failure)->toBeTrue()
        ->and(sd_fiscal_total($final))->toBe(10_000);

    // Fixed: the increase issues first, then the decrease is put back and follows.
    sd_issuance()->reopen($increase, 'javítva', 'ops');
    sd_issuance()->issue($increase);

    expect(sd_doc($increase)->state)->toBe('issued')
        ->and(sd_doc($decrease)->state)->toBe('issued')
        ->and($this->invoicer->correctCalls)->toBe(2)
        ->and($this->invoicer->lastCorrection->increases)->toBeFalse()
        ->and(sd_fiscal_total($final))->toBe(10_000);
});

it('a csökkentő kiállításának utolsó őre: ha a végszámla kiállított összege alá menne, nem küldi (vár)', function () {
    [$deposit, , $final] = sd_settled(10_000, 'vemoa:floor');
    $decrease = sd_issuance()->openForRefund(sd_refund($deposit, 4_000));
    // An earlier decrease issued behind ventPay's back (or a row fixed by hand): only 3 000 stands.
    $row = (array) sd_doc($decrease);
    DB::transaction(fn () => DB::table('merchant_fiscal_documents')->insert(array_merge($row, [
        'id' => (string) Str::uuid(), 'merchant_refund_id' => sd_refund($deposit, 6_000), 'gross_minor' => 7_000, 'state' => 'issued',
        'number' => 'ANNA-X', 'external_id' => 'ext-x', 'issued_at' => now(), 'net_minor' => 5_512, 'vat_minor' => 1_488,
        'rate_bps' => 2700, 'tax_rate_id' => sd_doc($final)->tax_rate_id, 'created_at' => now()->subMinute(),
    ])));

    sd_issuance()->issue($decrease);
    // The next sweep: held again, alerted not again.
    DB::table('merchant_fiscal_documents')->where('id', $decrease)->update(['next_attempt_at' => null]);
    sd_issuance()->issue($decrease);

    expect(sd_doc($decrease)->state)->toBe('pending')
        ->and($this->invoicer->correctCalls)->toBe(0)
        ->and(sd_fiscal_total($final))->toBe(3_000)
        ->and(sd_alarms('merchant_invoice.correction_held_below_zero'))->toBe(1)
        ->and(config('ventpay.alerts.mail_alarms'))->toContain('merchant_invoice.correction_held_below_zero');
});

it('#181 review: egy elbukott sztornó NEM halott (requeue) — a végszámla kizárva marad, a hátralék sima számlát kap riadóval; a requeue után sztornó és helyesbítő soha nem áll ki együtt', function () {
    [$deposit, , $final] = sd_settled(3_000, 'vemoa:requeued-storno');
    $storno = sd_issuance()->openForRefund(sd_refund($deposit, 3_000));
    // The merchant's key is wrong when the storno goes out.
    sd_fail($storno, 'failed', 'invoicer_key_invalid');

    $balance = sd_payment(MerchantPaymentPurpose::Balance, 2_000, 'vemoa:requeued-storno');
    $doc = sd_issuance()->openForPayment($balance);
    sd_issuance()->openForPayment($balance);

    expect(sd_doc($storno)->kind)->toBe('storno')
        ->and(sd_doc($doc)->kind)->toBe('invoice')
        ->and(sd_doc($doc)->parent_document_id)->toBeNull()
        // A person is told that the balance went on a plain invoice behind a storno that has not issued.
        ->and(sd_alarms('merchant_invoice.balance_behind_unissued_storno'))->toBe(1)
        ->and(config('ventpay.alerts.mail_alarms'))->toContain('merchant_invoice.balance_behind_unissued_storno');

    // The merchant fixes the key: the storno is requeued and issues — alone on the final invoice.
    $issuance = sd_issuance();
    $issuance->requeue($this->merchant, ['invoicer_key_invalid']);
    $issuance->issue($storno);
    $issuance->issue($doc);
    $children = collect(sd_children($final));

    expect(sd_doc($storno)->state)->toBe('issued')
        ->and(sd_doc($doc)->state)->toBe('issued')
        ->and($children->where('state', 'issued')->where('kind', 'storno')->count())->toBe(1)
        ->and($children->where('state', 'issued')->where('kind', 'correction')->count())->toBe(0)
        ->and(sd_fiscal_total($final))->toBe(0);
});

it('#181 review, mélységi védelem: a sztornót nem küldi, ha a szülőjén függő vagy kiállt helyesbítő áll — riadóval vár', function () {
    [$deposit, , $final] = sd_settled(3_000, 'vemoa:storno-guard');
    $storno = sd_issuance()->openForRefund(sd_refund($deposit, 3_000));
    // A correction that reached the final invoice by a path this code does not take (a hand fix, an older release).
    $balance = sd_payment(MerchantPaymentPurpose::Balance, 2_000, 'vemoa:storno-guard');
    $row = (array) sd_doc($storno);
    $this->context->bind($this->tenant->id, Mode::Test);
    DB::transaction(fn () => DB::table('merchant_fiscal_documents')->insert(array_merge($row, [
        'id' => (string) Str::uuid(), 'kind' => 'correction', 'merchant_payment_id' => $balance, 'merchant_refund_id' => null,
        'gross_minor' => 2_000, 'state' => 'pending', 'created_at' => now(), 'updated_at' => now(),
    ])));

    sd_issuance()->issue($storno);
    DB::table('merchant_fiscal_documents')->where('id', $storno)->update(['next_attempt_at' => null]);
    sd_issuance()->issue($storno);

    expect(sd_doc($storno)->state)->toBe('pending')
        ->and((int) sd_doc($storno)->attempts)->toBe(0)
        ->and($this->invoicer->stornoCalls)->toBe(0)
        ->and(sd_alarms('merchant_invoice.storno_held_over_correction'))->toBe(1)
        ->and(config('ventpay.alerts.mail_alarms'))->toContain('merchant_invoice.storno_held_over_correction');
});

it('tulajdonság: tetszőleges hátralék- és visszatérítés-sorozatra, elbukó növelőkkel is, a végszámla kiállított összege soha nem negatív, és a javítások után bitre foglaló + hátralékok − visszatérítések; minden bizonylaton nettó + áfa = bruttó', function () {
    mt_srand(202612252);

    foreach (range(1, 10) as $case) {
        $currency = $case % 2 === 0 ? 'EUR' : 'HUF';
        $booking = 'vemoa:prop-'.$case;
        $depositAmount = mt_rand(1_000, 2_000_000);
        [$deposit, , $final] = sd_settled($depositAmount, $booking, $currency);
        $refundable = [$deposit => $depositAmount];
        $expected = $depositAmount;
        $failed = [];
        $stornoed = false;

        foreach (range(1, mt_rand(2, 6)) as $step) {
            $open = array_filter($refundable, fn (int $left): bool => $left > 0);

            if ($open !== [] && mt_rand(0, 1) === 1) {
                $payment = (string) array_rand($open);
                $amount = mt_rand(1, $open[$payment]);
                $doc = sd_issuance()->openForRefund(sd_refund($payment, $amount, $currency));
                $refundable[$payment] -= $amount;
                $expected -= $amount;
            } else {
                $amount = mt_rand(1, 1_000_000);
                $payment = sd_payment(MerchantPaymentPurpose::Balance, $amount, $booking, $currency);
                $doc = sd_issuance()->openForPayment($payment);
                $refundable[$payment] = $amount;
                $expected += $amount;

                if (mt_rand(0, 3) === 0) {
                    // The provider gives up on this increase: refunds of it must wait for it.
                    sd_fail($doc);
                    $failed[] = $doc;
                    $doc = null;
                }
            }

            if ($doc !== null) {
                sd_issuance()->issue($doc);
                $stornoed = $stornoed || sd_doc($doc)->kind === 'storno';
            }

            expect(sd_fiscal_total($final))->toBeGreaterThanOrEqual(0);

            foreach ($failed as $increase) {
                // A balance whose increase never issued has nothing on the final invoice to take off.
                expect(collect(sd_children($final))->where('merchant_payment_id', sd_doc($increase)->merchant_payment_id)
                    ->whereNotNull('merchant_refund_id')->where('state', 'issued')->all())->toBe([]);
            }

            if ($stornoed) {
                break;
            }
        }

        // A person fixes every abandoned increase: each issues, its refunds follow.
        foreach ($failed as $increase) {
            sd_issuance()->reopen($increase, 'javítva', 'ops');
            sd_issuance()->issue($increase);
            expect(sd_fiscal_total($final))->toBeGreaterThanOrEqual(0);
        }

        foreach (sd_children($final) as $child) {
            expect($child->state)->toBe('issued')
                ->and($child->currency)->toBe($currency)
                ->and((int) $child->net_minor + (int) $child->vat_minor)->toBe((int) $child->gross_minor)
                ->and((int) $child->vat_minor)->toBeGreaterThanOrEqual(0);
        }

        expect(sd_fiscal_total($final))->toBe($stornoed ? 0 : $expected);
    }
});

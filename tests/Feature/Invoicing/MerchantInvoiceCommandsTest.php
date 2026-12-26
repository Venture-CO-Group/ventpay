<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Contracts\MerchantBillingDetails;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicers;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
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
use App\Modules\Payments\Domain\MerchantPayment\PlatformFeeSchedule;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\LiveModeUnavailable;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Console\Scheduling\Schedule;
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
 * Connect V7b: the sweeper finishes what a provider outage interrupted, and the
 * operator's reopen is the one way out of a final state — with a reason and a name.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    // M7.8b (ADR 0014): a merchant's agent key is sealed by the KMS; the double stands in for the ring.
    bind_in_memory_sealer();
    Carbon::setTestNow(Carbon::parse('2026-12-12T12:00:00Z'));
    config()->set('ventpay.invoicing.merchant.secrets_key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('ventpay.invoicing.merchant.driver', 'null');
    $this->loadTaxRate('HU', 'standard', 2700);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'sw-inv', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
    DB::table('merchants')->insert([
        'id' => $this->merchant = (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'external_ref' => 'vemoa:m', 'display_name' => 'Szalon', 'country' => 'HU',
        'currency' => 'HUF', 'business_category' => 'hair_salon', 'status' => 'active', 'charges_enabled' => true, 'payouts_enabled' => true,
        'requirements' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('customers')->insert(['id' => $this->customer = (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'name' => 'Vera', 'external_ref' => 'vemoa:g', 'created_at' => now(), 'updated_at' => now()]);
    app(MerchantInvoicers::class)->configure($this->merchant, 'HU', new MerchantInvoicerSettings('hu', false, null, null, MerchantVatStatus::VatRegistered, 'standard'), 'sweep-agent-kulcs-0123456789-abcdef');
    app(MerchantBillingDetails::class)->remember($this->merchant, $this->customer, new MerchantBuyer('Vera', 'HU', '1114', 'Budapest', 'Bartók 1.'));

    $this->calls = 0;
    $this->down = true;
    $invoicer = new ScriptedInvoicer(
        onIssue: function () {
            $this->calls++;
            if ($this->down) {
                throw new InvoicerUnavailable('timeout');
            }

            return new FiscalDocumentResult('ext-1', 'SW-1', FiscalDocumentKind::Invoice, true, new PdfResult('%PDF'), 'reported');
        },
        onFetchPdf: fn () => new PdfResult('%PDF'),
    );
    app()->instance(MerchantInvoicerAdapters::class, new ScriptedMerchantAdapters($invoicer));
    app()->instance(DocumentArchive::class, new ScriptedDocumentArchive);

    $payments = app(MerchantPayments::class);
    $payment = $payments->record(new MerchantPaymentDraft(
        merchantId: $this->merchant, customerId: $this->customer, purpose: MerchantPaymentPurpose::Full, amount: Money::of(12_700, new Currency('HUF', 0)),
        feeSchedule: PlatformFeeSchedule::none(new Currency('HUF', 0)), provider: 'null', intentReference: 'null_pi_sw',
    ));
    $payments->moveTo($payment, MerchantPaymentStatus::Succeeded);
    $this->document = app(MerchantFiscalIssuance::class)->openForPayment($payment);
    $this->context->forget();
});

function sw_state(): object
{
    $test = test();
    $test->context->bind($test->tenant->id, Mode::Test);
    $row = DB::table('merchant_fiscal_documents')->where('id', $test->document)->first();
    $test->context->forget();

    return $row;
}

it('a söprögető a lejárt újrapróbálást kiállítja, és a nem esedékeset nem bántja', function () {
    $this->artisan('ventpay:sweep-merchant-invoices')->assertSuccessful();
    expect(sw_state()->state)->toBe('pending')->and(sw_state()->attempts)->toBe(1)->and($this->calls)->toBe(1);

    // Not yet due: the second run leaves it.
    $this->artisan('ventpay:sweep-merchant-invoices')->assertSuccessful();
    expect($this->calls)->toBe(1);

    $this->down = false;
    Carbon::setTestNow(Carbon::now()->addHour());
    $this->artisan('ventpay:sweep-merchant-invoices')->assertSuccessful();

    expect(sw_state()->state)->toBe('issued')->and(sw_state()->number)->toBe('SW-1');
});

it('a söprögető a tenantra szűkíthető; élő világot kapcsolók nélkül nem söpör', function () {
    $other = Tenant::create(['slug' => 'sw-other', 'name' => 'Other', 'timezone' => 'Europe/Budapest']);

    $this->artisan('ventpay:sweep-merchant-invoices', ['--tenant' => $other->id])->assertSuccessful();
    expect($this->calls)->toBe(0);

    expect(fn () => $this->artisan('ventpay:sweep-merchant-invoices', ['--mode' => 'live'])->run())->toThrow(LiveModeUnavailable::class);
});

it('a söprögető ütemezve van, és átfedés ellen védett', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'ventpay:sweep-merchant-invoices'));

    expect($event)->not->toBeNull()->and($event->withoutOverlapping)->toBeTrue();
});

it('az újranyitás okot és nevet kér, és csak a végleges állapotból nyit', function () {
    $this->context->bind($this->tenant->id, Mode::Test);
    DB::table('merchant_fiscal_documents')->where('id', $this->document)->update(['state' => 'failed', 'last_error_code' => 'invoicer_rejected', 'attempts' => 3]);
    $this->context->forget();

    $this->artisan('ventpay:reopen-merchant-invoice', ['tenant' => 'sw-inv', 'document' => $this->document, '--operator' => 'anna'])->assertFailed();
    $this->artisan('ventpay:reopen-merchant-invoice', ['tenant' => 'sw-inv', 'document' => $this->document, '--reason' => 'javítva'])->assertFailed();
    $this->artisan('ventpay:reopen-merchant-invoice', ['tenant' => 'nincs', 'document' => $this->document, '--reason' => 'x', '--operator' => 'y'])->assertFailed();
    expect(sw_state()->state)->toBe('failed');

    $this->artisan('ventpay:reopen-merchant-invoice', ['tenant' => 'sw-inv', 'document' => $this->document, '--reason' => 'a vevő adata javítva', '--operator' => 'anna'])->assertSuccessful();

    // Back in the queue with a fresh budget, and the memory of an earlier attempt: the next one asks first.
    expect(sw_state()->state)->toBe('pending')->and(sw_state()->attempts)->toBe(1);

    $this->context->bind($this->tenant->id, Mode::Test);
    $audit = DB::table('audit_logs')->where('action', 'merchant_fiscal_document.reopened')->first();
    expect($audit)->not->toBeNull()->and(json_decode((string) $audit->changes, true))->toMatchArray(['operator' => 'anna']);
    $this->context->forget();

    // A document that is issued is not reopened.
    $this->down = false;
    $this->artisan('ventpay:sweep-merchant-invoices')->assertSuccessful();
    expect(sw_state()->state)->toBe('issued');
    $this->artisan('ventpay:reopen-merchant-invoice', ['tenant' => 'sw-inv', 'document' => $this->document, '--reason' => 'x', '--operator' => 'y'])->assertSuccessful();
    expect(sw_state()->state)->toBe('issued');
});

it('a söprögető egy bizonylat hibáján elbukik (a riasztás), de a többit nem hagyja ki', function () {
    app()->instance(MerchantInvoicerAdapters::class, new ScriptedMerchantAdapters(new ScriptedInvoicer(
        onIssue: fn () => throw new RuntimeException('nem a szolgáltató'),
        onFetchPdf: fn () => new PdfResult('%PDF'),
    )));

    $this->artisan('ventpay:sweep-merchant-invoices')->assertFailed();

    expect(sw_state()->attempts)->toBe(1)->and(sw_state()->state)->toBe('pending');
});

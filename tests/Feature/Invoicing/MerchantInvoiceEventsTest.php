<?php

declare(strict_types=1);

use App\Modules\Invoicing\Application\IssueMerchantFiscalDocuments;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\PlatformFeeSchedule;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * Connect V7b: a merchant payment event is a TRIGGER on the `invoicing` queue
 * (4th prohibition applied inward): the job takes the id and reads the mirror's
 * own record; nothing of the payload is trusted. The published `merchant_invoice.*`
 * payloads are scalars and ids — the buyer is in no event.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'ev-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
});

it('a sikeres merchant-fizetés és a visszatérítés eseménye a számlázási sorra tesz, csak az azonosítóval', function () {
    Bus::fake();
    $this->context->bind($this->tenant->id, Mode::Test);
    $payment = (string) Str::uuid();
    $refund = (string) Str::uuid();

    Event::dispatch(new OutboxEvent('merchant_payment.succeeded', ['merchant_payment_id' => $payment, 'merchant_id' => (string) Str::uuid()], tenantId: $this->tenant->id, mode: Mode::Test));
    Event::dispatch(new OutboxEvent('merchant_payment.refunded', ['merchant_refund_id' => $refund], tenantId: $this->tenant->id, mode: Mode::Test));
    Event::dispatch(new OutboxEvent('merchant_payment.failed', ['merchant_payment_id' => (string) Str::uuid()], tenantId: $this->tenant->id, mode: Mode::Test));

    Bus::assertDispatched(IssueMerchantFiscalDocuments::class, fn (IssueMerchantFiscalDocuments $job): bool => $job->subject === 'payment' && $job->id === $payment && $job->queue === 'invoicing' && $job->mode === Mode::Test);
    Bus::assertDispatched(IssueMerchantFiscalDocuments::class, fn (IssueMerchantFiscalDocuments $job): bool => $job->subject === 'refund' && $job->id === $refund);
    Bus::assertDispatchedTimes(IssueMerchantFiscalDocuments::class, 2);
});

it('azonosító nélküli esemény nem indít semmit', function () {
    Bus::fake();
    $this->context->bind($this->tenant->id, Mode::Test);

    Event::dispatch(new OutboxEvent('merchant_payment.succeeded', ['merchant_id' => (string) Str::uuid()], tenantId: $this->tenant->id, mode: Mode::Test));

    Bus::assertNothingDispatched();
});

it('a merchant_invoice.* események kiadott mezői ids és skalárok — vevőadat nincs köztük', function () {
    foreach (['merchant_invoice.issued', 'merchant_invoice.failed'] as $name) {
        $fields = config('ventpay.webhooks.published_fields')[$name] ?? null;

        expect($fields)->toBeArray()->toContain('merchant_fiscal_document_id', 'merchant_payment_id', 'kind')
            ->and(config('ventpay.webhooks.deliverable'))->toContain($name)
            ->and(implode(',', $fields))->not->toMatch('/buyer|name|address|email|tax_number|provider|stripe|szamlazz/');
    }
});

it('az esemény nélküli tenant azonosítóval érkező jelzés nem indít semmit (nem találgat)', function () {
    Bus::fake();

    Event::dispatch(new OutboxEvent('merchant_payment.succeeded', ['merchant_payment_id' => (string) Str::uuid()]));

    Bus::assertNothingDispatched();
});

it('a feladat a tükör saját rekordjából nyit és állít ki: esemény → bizonylat, és ismétlésre sem lesz második', function () {
    config()->set('ventpay.invoicing.merchant.driver', 'null');
    config()->set('ventpay.invoicing.merchant.secrets_key', 'base64:'.base64_encode(random_bytes(32)));
    $this->context->bind($this->tenant->id, Mode::Test);
    $merchant = (string) Str::uuid();
    $customer = (string) Str::uuid();
    DB::table('merchants')->insert([
        'id' => $merchant, 'tenant_id' => $this->tenant->id, 'external_ref' => 'vemoa:m', 'display_name' => 'Szalon', 'country' => 'HU',
        'currency' => 'HUF', 'business_category' => 'hair_salon', 'status' => 'active', 'charges_enabled' => true, 'payouts_enabled' => true,
        'requirements' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('customers')->insert(['id' => $customer, 'tenant_id' => $this->tenant->id, 'name' => 'Vera', 'external_ref' => 'vemoa:g', 'created_at' => now(), 'updated_at' => now()]);
    $payments = app(MerchantPayments::class);
    $payment = $payments->record(new MerchantPaymentDraft(
        merchantId: $merchant, customerId: $customer, purpose: MerchantPaymentPurpose::Full,
        amount: Money::of(12_700, new Currency('HUF', 0)),
        feeSchedule: PlatformFeeSchedule::none(new Currency('HUF', 0)),
        provider: 'null', intentReference: 'null_pi_job',
    ));
    $payments->moveTo($payment, MerchantPaymentStatus::Succeeded);
    $this->context->forget();

    foreach ([1, 2] as $_) {
        IssueMerchantFiscalDocuments::dispatchSync($this->tenant->id, Mode::Test, 'payment', $payment);
    }

    $this->context->bind($this->tenant->id, Mode::Test);
    $rows = DB::table('merchant_fiscal_documents')->get();
    // No account configured: one document, failed with the code that says what to do — not two, not none.
    expect($rows)->toHaveCount(1)->and($rows[0]->last_error_code)->toBe('invoicer_not_configured')->and($rows[0]->state)->toBe('failed');
});

<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\MerchantBillingDetails;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicers;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantBuyer;
use App\Modules\Invoicing\Domain\MerchantInvoicer\InvoicingMerchantNotLive;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantInvoicerSettings;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantKeyNotForTestWorld;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantVatStatus;
use App\Modules\Invoicing\Infrastructure\MerchantInvoicerAdapters;
use App\Modules\Invoicing\Infrastructure\NullInvoicer;
use App\Modules\Invoicing\Infrastructure\SzamlazzHuInvoicer;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\PlatformFeeSchedule;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/*
 * Connect V7b — A TESZT VILÁG ŐRE (a V7a review blokkolója, BACKLOG): a teszt
 * világ a valódi számlázóval CSAK olyan kulccsal állít ki, amelynek SHA-256
 * ujjlenyomatát az üzemeltető teszt-fiókénak nyilvánította. A merchant által
 * megadott kulcs a fogyasztó szava; egy ÉLŐ fiók kulcsa a teszt világban valódi,
 * NAV-hoz menő számlát adna. Az ujjlenyomat nem titok, a kulcs nem kerül az
 * env-be. Az élő világ a valódi adaptert csak INVOICING_MERCHANT_LIVE mellett éri el.
 */
const ADA_KEY = 'szamlazz-agent-kulcs-ELES-fiok-0123456789-abcdef';

beforeEach(function () {
    Http::preventStrayRequests();
    // M7.8b (ADR 0014): a merchant's agent key is sealed by the KMS; the double stands in for the ring.
    bind_in_memory_sealer();
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://szamlazz.example/szamla/');
    config()->set('ventpay.invoicing.szamlazz.allowed_hosts', ['szamlazz.example']);
    config()->set('ventpay.invoicing.merchant.driver', 'szamlazz');
    config()->set('ventpay.invoicing.merchant.secrets_key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('ventpay.invoicing.merchant.test_key_fingerprints', []);
    config()->set('ventpay.live.invoicing_merchant', false);
    $this->loadTaxRate('HU', 'standard', 2700);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'salon', 'name' => 'Salon', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
});

it('a null driver minden világban a NullInvoicer — nulla hitelesítővel, a kulcsot nem is nézi', function () {
    config()->set('ventpay.invoicing.merchant.driver', 'null');

    expect(app(MerchantInvoicerAdapters::class)->for(ADA_KEY))->toBeInstanceOf(NullInvoicer::class);

    $this->context->bind($this->tenant->id, Mode::Live);
    expect(app(MerchantInvoicerAdapters::class)->for(ADA_KEY))->toBeInstanceOf(NullInvoicer::class);
});

it('a teszt világ a valódi adapterrel NEM ad ki olyan kulccsal, ami nincs teszt-fiókként deklarálva', function () {
    expect(fn () => app(MerchantInvoicerAdapters::class)->for(ADA_KEY))->toThrow(MerchantKeyNotForTestWorld::class);

    // A listában egy MÁSIK kulcs ujjlenyomata van: ettől ez még nem teszt-fiók.
    config()->set('ventpay.invoicing.merchant.test_key_fingerprints', [hash('sha256', 'masik-kulcs')]);
    expect(fn () => app(MerchantInvoicerAdapters::class)->for(ADA_KEY))->toThrow(MerchantKeyNotForTestWorld::class);
});

it('a deklarált teszt-fiók kulcsa megy; az ujjlenyomat kis-nagybetűtől független, és a lista tisztított (.env-ből jön)', function () {
    config()->set('ventpay.invoicing.merchant.test_key_fingerprints', [strtoupper(hash('sha256', ADA_KEY))]);

    expect(app(MerchantInvoicerAdapters::class)->for(ADA_KEY))->toBeInstanceOf(SzamlazzHuInvoicer::class);
});

it('az élő világ a valódi adaptert csak INVOICING_MERCHANT_LIVE mellett éri el — futásidőben, nem boot-hibával', function () {
    $this->context->bind($this->tenant->id, Mode::Live);

    expect(fn () => app(MerchantInvoicerAdapters::class)->for(ADA_KEY))->toThrow(InvoicingMerchantNotLive::class);

    config()->set('ventpay.live.invoicing_merchant', true);
    expect(app(MerchantInvoicerAdapters::class)->for(ADA_KEY))->toBeInstanceOf(SzamlazzHuInvoicer::class);
});

it('ismeretlen driver nevet nem fogad el', function () {
    config()->set('ventpay.invoicing.merchant.driver', 'bogus');

    app(MerchantInvoicerAdapters::class)->for(ADA_KEY);
})->throws(RuntimeException::class);

it('a teljes úton: élő fiók kulcsa a teszt világban invoicer_key_not_test_account — a szolgáltatót SEMMI nem éri el', function () {
    $merchant = (string) Str::uuid();
    $customer = (string) Str::uuid();
    DB::table('merchants')->insert([
        'id' => $merchant, 'tenant_id' => $this->tenant->id, 'external_ref' => 'vemoa:m-1', 'display_name' => 'Szalon', 'country' => 'HU',
        'currency' => 'HUF', 'business_category' => 'hair_salon', 'status' => 'active', 'charges_enabled' => true, 'payouts_enabled' => true,
        'requirements' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('customers')->insert(['id' => $customer, 'tenant_id' => $this->tenant->id, 'name' => 'Vera', 'external_ref' => 'vemoa:g-1', 'created_at' => now(), 'updated_at' => now()]);
    app(MerchantInvoicers::class)->configure($merchant, 'HU', new MerchantInvoicerSettings('hu', false, null, null, MerchantVatStatus::VatRegistered, 'standard'), ADA_KEY);
    app(MerchantBillingDetails::class)->remember($merchant, $customer, new MerchantBuyer('Vera', 'HU', '1114', 'Budapest', 'Bartók Béla út 1.'));

    $payments = app(MerchantPayments::class);
    $payment = $payments->record(new MerchantPaymentDraft(
        merchantId: $merchant, customerId: $customer, purpose: MerchantPaymentPurpose::Full, amount: Money::of(12_700, new Currency('HUF', 0)),
        feeSchedule: PlatformFeeSchedule::none(new Currency('HUF', 0)), provider: 'null', intentReference: 'null_pi_x',
    ));
    $payments->moveTo($payment, MerchantPaymentStatus::Succeeded);

    $issuance = app(MerchantFiscalIssuance::class);
    $id = $issuance->openForPayment($payment);
    $issuance->issue($id);

    $row = DB::table('merchant_fiscal_documents')->where('id', $id)->first();
    expect($row->state)->toBe('failed')->and($row->last_error_code)->toBe('invoicer_key_not_test_account');
    Http::assertNothingSent();
    expect(DB::table('outbox_events')->where('name', 'merchant_invoice.failed')->count())->toBe(1);

    // The operator declares the key a test account's; the merchant's fix is not needed.
    config()->set('ventpay.invoicing.merchant.test_key_fingerprints', [hash('sha256', ADA_KEY)]);
    $issued = '<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz xmlns="http://www.szamlazz.hu/xmlszamlavalasz"><sikeres>true</sikeres><szamlaszam>TEST-1</szamlaszam><szamlanetto>10000</szamlanetto><szamlabrutto>12700</szamlabrutto></xmlszamlavalasz>';
    // The second attempt asks first (the earlier one may have reached the provider): "no such document" (7), then the issue, then the PDF.
    Http::fake(['szamlazz.example/*' => Http::sequence()
        ->push('', 200, ['szlahu_error_code' => '7'])
        ->push($issued, 200, ['szlahu_szamlaszam' => 'TEST-1', 'szlahu_id' => '9'])
        ->push($issued.'', 200, ['szlahu_szamlaszam' => 'TEST-1'])]);
    expect($issuance->requeue($merchant, ['invoicer_key_not_test_account']))->toBe([$id]);
    $issuance->issue($id);

    expect(DB::table('merchant_fiscal_documents')->where('id', $id)->value('state'))->toBe('issued');
    Http::assertSent(fn (Request $request): bool => str_contains((string) $request->body(), '<szamlaszamElotag>TEST</szamlaszamElotag>')
        && str_contains((string) $request->body(), ADA_KEY));
});

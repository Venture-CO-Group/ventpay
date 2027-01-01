<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Contracts\MerchantBillingDetails;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicers;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantBuyer;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantInvoicerSettings;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantVatStatus;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedDocumentArchive;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * A merchant eurós számlája és helyesbítője is az MNB-árfolyammal megy ki
 * (M6.16) — a VALÓDI Számlázz.hu adapteren át, hogy a törzsben legyen mit nézni.
 */
const MX_KEY = 'merchant-agent-kulcs-0123456789-abcdefghij';

beforeEach(function () {
    bind_in_memory_sealer();
    config()->set('ventpay.invoicing.merchant.secrets_key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('ventpay.invoicing.merchant.driver', 'szamlazz');
    config()->set('ventpay.invoicing.merchant.test_key_fingerprints', [hash('sha256', MX_KEY)]);
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://szamlazz.example/szamla/');
    config()->set('ventpay.invoicing.szamlazz.allowed_hosts', ['szamlazz.example']);
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);
    $this->loadTaxRate('HU', 'standard', 2700);
    Carbon::setTestNow('2026-11-11 10:00:00');

    Http::preventStrayRequests();
    Http::fake(['szamlazz.example/*' => fn ($request) => str_contains((string) $request->body(), 'action-xmlagentxmlfile')
        ? Http::response('<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz><sikeres>true</sikeres><szamlaszam>ANNA-'.Str::random(5).'</szamlaszam></xmlszamlavalasz>')
        : Http::response('<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz><sikeres>false</sikeres><hibakod>7</hibakod></xmlszamlavalasz>')]);

    $tenant = Tenant::create(['slug' => 'mx', 'name' => 'Mx', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($tenant->id, Mode::Test);
    app()->instance(DocumentArchive::class, new ScriptedDocumentArchive);

    DB::table('merchants')->insert([
        'id' => $this->merchant = (string) Str::uuid(), 'tenant_id' => $tenant->id, 'external_ref' => 'vemoa:m-1', 'display_name' => 'Anna Szalon',
        'country' => 'HU', 'currency' => 'HUF', 'business_category' => 'hair_salon', 'status' => 'active',
        'charges_enabled' => true, 'payouts_enabled' => true, 'requirements' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->customer = app(Customers::class)->create('Vendég Vera', null, 'vemoa:guest-1')->id;
    app(MerchantInvoicers::class)->configure($this->merchant, 'HU', new MerchantInvoicerSettings('hu', false, 'ANNA', null, MerchantVatStatus::VatRegistered, 'standard'), MX_KEY);
    app(MerchantBillingDetails::class)->remember($this->merchant, $this->customer, new MerchantBuyer('Vendég Vera', 'HU', '1114', 'Budapest', 'Bartók Béla út 1.'));

    $this->issuance = app(MerchantFiscalIssuance::class);
    $this->eur = new Currency('EUR', 2);
    $this->quote = function (string $day, string $rate): string {
        DB::table('fx_rates')->insert([
            'id' => $id = (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => $rate, 'quote_date' => $day,
            'source' => 'mnb', 'fetched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    };
    $this->paid = function (): string {
        $id = app(MerchantPayments::class)->record(new MerchantPaymentDraft(
            merchantId: $this->merchant, customerId: $this->customer, purpose: MerchantPaymentPurpose::Full,
            amount: Money::of(12_700, $this->eur), feeSchedule: PlatformFeeSchedule::none($this->eur),
            provider: 'null', externalRef: 'vemoa:booking-1', intentReference: 'null_pi_1',
        ));
        app(MerchantPayments::class)->moveTo($id, MerchantPaymentStatus::Succeeded);

        return $id;
    };
    $this->sent = fn (): array => Http::recorded(fn ($request): bool => str_contains((string) $request->body(), 'action-xmlagentxmlfile'))
        ->map(fn (array $pair): string => (string) $pair[0]->body())->values()->all();
    $this->row = fn (string $id): object => DB::table('merchant_fiscal_documents')->where('id', $id)->first();
});

afterEach(function () {
    Carbon::setTestNow();
    app(TenantContext::class)->forget();
});

it('a merchant eurós számlája és részleges helyesbítője a saját napja árfolyamát viszi, és a sor őrzi', function () {
    $first = ($this->quote)('2026-11-11', '397.530000');
    $payment = ($this->paid)();
    $this->issuance->issue($invoice = $this->issuance->openForPayment($payment));

    Carbon::setTestNow('2026-11-20 10:00:00');
    $later = ($this->quote)('2026-11-20', '410.000000');
    $refund = app(MerchantPayments::class)->recordRefund($payment, new MerchantRefundDraft(
        amount: Money::of(2_540, $this->eur), origin: RefundOrigin::Api, status: MerchantRefundStatus::Succeeded, providerReference: 'null_re_1',
    ));
    $this->issuance->issue($correction = $this->issuance->openForRefund($refund));

    expect(($this->row)($invoice)->state)->toBe('issued')->and(($this->row)($invoice)->fx_rate_id)->toBe($first)
        ->and(($this->row)($correction)->state)->toBe('issued')->and(($this->row)($correction)->fx_rate_id)->toBe($later);

    [$a, $b] = ($this->sent)();
    expect($a)->toContain('<arfolyam>397.53</arfolyam>')->and($b)->toContain('<arfolyam>410</arfolyam>');
});

it('jegyzés nélkül semmi nem megy ki; a jegyzés után igen', function () {
    $this->issuance->issue($invoice = $this->issuance->openForPayment(($this->paid)()));

    expect(($this->sent)())->toBe([])->and(($this->row)($invoice)->state)->toBe('pending')->and(($this->row)($invoice)->fx_rate_id)->toBeNull();

    ($this->quote)('2026-11-11', '397.530000');
    Carbon::setTestNow('2026-11-11 12:00:00');
    $this->issuance->issue($invoice);

    expect(($this->row)($invoice)->state)->toBe('issued')->and(($this->sent)())->toHaveCount(1);
});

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
use Tests\Concerns\CommitsToDatabase;
use Tests\Concerns\LoadsTaxRates;
use Tests\Doubles\ScriptedDocumentArchive;
use Tests\Doubles\ScriptedInvoicer;
use Tests\Doubles\ScriptedMerchantAdapters;

uses(CommitsToDatabase::class, LoadsTaxRates::class);

/*
 * v1.38.1 (#181 review, SHOULD): a VALÓDI verseny két folyamattal, véglegesített
 * adatokon. Ugyanarra a lezáró végszámlára egyszerre érkezik a foglaló teljes
 * visszatérítése (sztornó) és egy hátralék (növelő helyesbítő). Egy kapu-kapcsolat
 * fogja a végszámla sorát, amíg mindkét folyamat odaér; elengedve versenyeznek.
 * A végszámlán soha nem lehet EGYSZERRE sztornó ÉS növelő helyesbítő, és a
 * kiállított összeg soha nem negatív.
 */
const SR_SCOPES = 'merchants.read merchants.write merchants.invoicer.write merchant_payments.read merchant_payments.write';

beforeEach(function () {
    if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('pcntl/posix is needed to race two processes.');
    }

    $this->useCommittedSchema();
    Http::preventStrayRequests();
    // M7.8b (ADR 0014): a merchant's agent key is sealed by the KMS; the double stands in for the ring.
    bind_in_memory_sealer();
    config()->set('ventpay.invoicing.merchant.secrets_key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('ventpay.invoicing.merchant.driver', 'null');
    $this->loadTaxRate('HU', 'standard', 2700);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'sr-'.Str::random(6), 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => explode(' ', SR_SCOPES), 'customer_ref_prefix' => 'vemoa']);

    $this->seq = 0;
    $this->invoicer = new ScriptedInvoicer(
        onIssue: fn () => new FiscalDocumentResult('ext-'.getmypid().'-'.(++$this->seq), 'ANNA-'.getmypid().'-'.$this->seq, FiscalDocumentKind::Invoice, true, new PdfResult('%PDF-1.4'), 'reported'),
        onFetchPdf: fn (string $id) => new PdfResult("%PDF-1.4 {$id}"),
    );
    app()->instance(MerchantInvoicerAdapters::class, new ScriptedMerchantAdapters($this->invoicer));
    app()->instance(DocumentArchive::class, new ScriptedDocumentArchive);

    $this->merchant = (string) $this->withHeaders([
        'Authorization' => 'Bearer dev.'.base64_encode((string) json_encode(['aud' => 'ventpay', 'azp' => 'vemoa', 'tenant_id' => $this->tenant->id, 'scope' => SR_SCOPES])),
        'Accept' => 'application/json', 'Idempotency-Key' => 'sr-'.Str::random(12),
    ])->postJson('/v1/merchants', [
        'external_ref' => 'vemoa:salon_1', 'legal_form' => 'sole_proprietor', 'legal_name' => 'Kiss Anna e.v.', 'display_name' => 'Anna Szalon',
        'tax_number' => '12345678-1-12', 'email' => 'anna@example.test', 'business_category' => 'hair_salon', 'country' => 'HU', 'currency' => 'HUF',
    ])->assertCreated()->json('data.id');

    $this->context->bind($this->tenant->id, Mode::Test);
    $this->customer = app(Customers::class)->create('vemoa:guest-1', null, 'vemoa:guest-1')->id;
    app(MerchantInvoicers::class)->configure($this->merchant, 'HU', new MerchantInvoicerSettings('hu', false, 'ANNA', null, MerchantVatStatus::VatRegistered, 'standard'), 'merchant-agent-kulcs-0123456789-abcdefghij');
    app(MerchantBillingDetails::class)->remember($this->merchant, $this->customer, new MerchantBuyer('Vendég Vera', 'HU', '1114', 'Budapest', 'Bartók Béla út 1.'));
});

afterEach(function () {
    DB::disconnect();
    $this->clearCommittedData();
});

function sr_payment(MerchantPaymentPurpose $purpose, int $amount, string $booking): string
{
    $payments = app(MerchantPayments::class);
    $huf = new Currency('HUF', 0);
    $id = $payments->record(new MerchantPaymentDraft(
        merchantId: test()->merchant, customerId: test()->customer, purpose: $purpose, amount: Money::of($amount, $huf),
        feeSchedule: PlatformFeeSchedule::none($huf), provider: 'null', externalRef: $booking, intentReference: 'null_pi_'.Str::random(10),
    ));
    $payments->moveTo($id, MerchantPaymentStatus::Succeeded);

    return $id;
}

/** Runs $work in a child process on its own connection; the child reports through a file and dies without shutdown handlers. */
function sr_fork(string $tenantId, string $out, Closure $work): int
{
    $pid = pcntl_fork();

    if ($pid !== 0) {
        return $pid;
    }

    try {
        app(TenantContext::class)->bind($tenantId, Mode::Test);
        file_put_contents($out, 'ok:'.(string) $work());
    } catch (Throwable $e) {
        file_put_contents($out, 'error:'.$e::class.': '.$e->getMessage());
    }

    posix_kill(getmypid(), SIGKILL);

    exit(1);
}

it('a foglaló teljes visszatérítése és egy hátralék egyszerre: soha nem sztornó ÉS növelő együtt, a kiállított összeg soha nem negatív', function () {
    foreach (range(1, 3) as $round) {
        $booking = 'vemoa:race-'.$round;
        $deposit = sr_payment(MerchantPaymentPurpose::Deposit, 10_000, $booking);
        $issuance = app(MerchantFiscalIssuance::class);
        $issuance->issue($issuance->openForPayment($deposit));
        $final = $issuance->openFinalAfterAppointment($deposit, null);
        $issuance->issue($final);
        $balance = sr_payment(MerchantPaymentPurpose::Balance, 5_000, $booking);
        $refund = app(MerchantPayments::class)->recordRefund($deposit, new MerchantRefundDraft(
            amount: Money::of(10_000, new Currency('HUF', 0)), origin: RefundOrigin::Api, status: MerchantRefundStatus::Succeeded, providerReference: 'null_re_'.Str::random(10),
        ));

        // The gate: hold the final invoice's row until both processes are queued behind it.
        $gate = DB::connection('pgsql_owner');
        $gate->beginTransaction();
        $gate->statement('select set_config(?, ?, false), set_config(?, ?, false)', [
            (string) config('ventpay.tenancy.session_variable'), $this->tenant->id, (string) config('ventpay.tenancy.mode_variable'), 'false',
        ]);
        expect($gate->table('merchant_fiscal_documents')->where('id', $final)->lockForUpdate()->value('id'))->toBe($final);

        // No application connection open across the fork: each process makes its own.
        DB::disconnect('pgsql');
        $dir = sys_get_temp_dir();
        $refundOut = $dir.'/sr-refund-'.Str::random(8);
        $balanceOut = $dir.'/sr-balance-'.Str::random(8);
        $tenant = $this->tenant->id;

        $pids = [
            sr_fork($tenant, $refundOut, fn () => app(MerchantFiscalIssuance::class)->openForRefund($refund)),
            sr_fork($tenant, $balanceOut, fn () => app(MerchantFiscalIssuance::class)->openForPayment($balance)),
        ];

        usleep(700_000);
        $gate->commit();

        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $results = [(string) @file_get_contents($refundOut), (string) @file_get_contents($balanceOut)];
        @unlink($refundOut);
        @unlink($balanceOut);

        expect($results[0])->toStartWith('ok:')->and($results[1])->toStartWith('ok:');

        $this->context->bind($tenant, Mode::Test);
        $children = DB::table('merchant_fiscal_documents')->where('parent_document_id', $final)->get();
        $storno = $children->where('kind', 'storno')->isNotEmpty();
        $increase = $children->where('kind', 'correction')->whereNull('merchant_refund_id')->isNotEmpty();

        expect($storno && $increase)->toBeFalse()
            // Exactly one of the two orders happened: the refund first (storno, then a plain invoice for
            // the balance), or the balance first (an increase, then a decreasing correction).
            ->and($storno || $increase)->toBeTrue();

        foreach (DB::table('merchant_fiscal_documents')->whereIn('merchant_payment_id', [$deposit, $balance])->orderBy('created_at')->pluck('id') as $id) {
            app(MerchantFiscalIssuance::class)->issue((string) $id);
        }

        $issued = DB::table('merchant_fiscal_documents')->where('parent_document_id', $final)->where('state', 'issued')->get();
        $total = $issued->where('kind', 'storno')->isNotEmpty() ? 0 : 10_000
            + (int) $issued->where('kind', 'correction')->whereNull('merchant_refund_id')->sum('gross_minor')
            - (int) $issued->where('kind', 'correction')->whereNotNull('merchant_refund_id')->sum('gross_minor');

        expect($total)->toBeGreaterThanOrEqual(0)
            ->and($total)->toBe($storno ? 0 : 5_000);
    }
});

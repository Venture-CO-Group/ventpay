<?php

declare(strict_types=1);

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
use App\Modules\Payments\Domain\MerchantPayment\PlatformFeeSchedule;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\LiveModeUnavailable;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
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
 * v1.35.0 (BACKLOG V7b-utó (9), HUMAN-QUEUE #155 (3)): az egyeztető söprés. Egy
 * elveszett outbox-esemény után a sikeres merchant-fizetésnek nincs bizonylata;
 * a türelmi idő után a söprés ugyanazon az idempotens úton nyitja meg és adja a
 * sorra — kettős számla nem lehet belőle (a fizetés elsődleges bizonylata
 * egyedi, a kiállítás kulcsa a bizonylat azonosítója).
 */
beforeEach(function () {
    Http::preventStrayRequests();
    // M7.8b (ADR 0014): a merchant's agent key is sealed by the KMS; the double stands in for the ring.
    bind_in_memory_sealer();
    Carbon::setTestNow(Carbon::parse('2026-12-24T12:00:00Z'));
    config()->set('ventpay.invoicing.merchant.secrets_key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('ventpay.invoicing.merchant.driver', 'null');
    config()->set('ventpay.invoicing.merchant.reconcile_grace_minutes', 30);
    config()->set('ventpay.invoicing.merchant.reconcile_lookback_days', 14);
    config()->set('ventpay.invoicing.merchant.reconcile_batch', 100);
    $this->loadTaxRate('HU', 'standard', 2700);

    $this->context = app(TenantContext::class);
    $this->calls = 0;
    $invoicer = new ScriptedInvoicer(
        onIssue: function () {
            $this->calls++;

            return new FiscalDocumentResult('ext-'.$this->calls, 'RC-'.$this->calls, FiscalDocumentKind::Invoice, true, new PdfResult('%PDF'), 'reported');
        },
        onFetchPdf: fn () => new PdfResult('%PDF'),
    );
    app()->instance(MerchantInvoicerAdapters::class, new ScriptedMerchantAdapters($invoicer));
    app()->instance(DocumentArchive::class, new ScriptedDocumentArchive);

    $this->tenant = rc_tenant('rc-alpha');
});

/** A tenant with one merchant, invoicer and guest. */
function rc_tenant(string $slug): Tenant
{
    $context = app(TenantContext::class);
    $tenant = Tenant::create(['slug' => $slug, 'name' => $slug, 'timezone' => 'Europe/Budapest']);
    $context->bind($tenant->id, Mode::Test);
    $merchant = (string) Str::uuid();
    $customer = (string) Str::uuid();
    DB::table('merchants')->insert([
        'id' => $merchant, 'tenant_id' => $tenant->id, 'external_ref' => 'vemoa:m-'.$slug, 'display_name' => 'Szalon', 'country' => 'HU',
        'currency' => 'HUF', 'business_category' => 'hair_salon', 'status' => 'active', 'charges_enabled' => true, 'payouts_enabled' => true,
        'requirements' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('customers')->insert(['id' => $customer, 'tenant_id' => $tenant->id, 'name' => 'Titkos Vendég', 'external_ref' => 'vemoa:g-'.$slug, 'created_at' => now(), 'updated_at' => now()]);
    app(MerchantInvoicers::class)->configure($merchant, 'HU', new MerchantInvoicerSettings('hu', false, null, null, MerchantVatStatus::VatRegistered, 'standard'), 'rc-agent-kulcs-0123456789-abcdef');
    app(MerchantBillingDetails::class)->remember($merchant, $customer, new MerchantBuyer('Titkos Vendég', 'HU', '1114', 'Budapest', 'Bartók 1.'));
    $context->forget();
    $tenant->setAttribute('rc_merchant', $merchant);
    $tenant->setAttribute('rc_customer', $customer);

    return $tenant;
}

/** A payment that succeeded `$minutesAgo` minutes ago — and whose event was lost (no document). */
function rc_paid(Tenant $tenant, int $minutesAgo, MerchantPaymentStatus $status = MerchantPaymentStatus::Succeeded, MerchantPaymentPurpose $purpose = MerchantPaymentPurpose::Full): string
{
    $context = app(TenantContext::class);
    $now = Carbon::now();
    Carbon::setTestNow($now->copy()->subMinutes($minutesAgo));
    $context->bind($tenant->id, Mode::Test);
    $payments = app(MerchantPayments::class);
    $id = $payments->record(new MerchantPaymentDraft(
        merchantId: $tenant->getAttribute('rc_merchant'), customerId: $tenant->getAttribute('rc_customer'), purpose: $purpose,
        amount: Money::of(12_700, new Currency('HUF', 0)), feeSchedule: PlatformFeeSchedule::none(new Currency('HUF', 0)),
        provider: 'null', externalRef: 'vemoa:b-'.Str::random(6), intentReference: 'null_pi_'.Str::random(10),
    ));
    $payments->moveTo($id, $status);
    $context->forget();
    Carbon::setTestNow($now);

    return $id;
}

function rc_docs(Tenant $tenant, string $payment): array
{
    $context = app(TenantContext::class);
    $context->bind($tenant->id, Mode::Test);
    $rows = DB::table('merchant_fiscal_documents')->where('merchant_payment_id', $payment)->get()->all();
    $context->forget();

    return $rows;
}

it('a türelmi időn túli, bizonylat nélküli sikeres fizetésnek megnyitja és kiállítja a számláját — auditálva', function () {
    $lost = rc_paid($this->tenant, 45);

    $this->artisan('ventpay:reconcile-merchant-invoices')->assertSuccessful();

    $docs = rc_docs($this->tenant, $lost);
    expect($docs)->toHaveCount(1)->and($docs[0]->kind)->toBe('invoice')->and($docs[0]->state)->toBe('issued')->and($this->calls)->toBe(1);

    $this->context->bind($this->tenant->id, Mode::Test);
    $audit = DB::table('audit_logs')->where('action', 'merchant_fiscal_document.reconciled')->where('resource_id', $lost)->first();
    expect($audit)->not->toBeNull()->and(json_decode((string) $audit->changes, true))->toMatchArray(['merchant_fiscal_document_id' => $docs[0]->id]);
});

it('idempotens: kétszer futva, és a már számlázott fizetésen sem lesz második számla', function () {
    $lost = rc_paid($this->tenant, 45);
    $invoiced = rc_paid($this->tenant, 60);
    $this->context->bind($this->tenant->id, Mode::Test);
    $existing = app(MerchantFiscalIssuance::class)->openForPayment($invoiced);
    $this->context->forget();

    $this->artisan('ventpay:reconcile-merchant-invoices')->assertSuccessful();
    $this->artisan('ventpay:reconcile-merchant-invoices')->assertSuccessful();

    expect(rc_docs($this->tenant, $lost))->toHaveCount(1)
        ->and(rc_docs($this->tenant, $invoiced))->toHaveCount(1)
        ->and(rc_docs($this->tenant, $invoiced)[0]->id)->toBe($existing)
        ->and($this->calls)->toBe(1);

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('audit_logs')->where('action', 'merchant_fiscal_document.reconciled')->count())->toBe(1);
});

it('a türelmi időn belüli, a visszatekintésen túli és a nem sikeres fizetést nem bántja', function () {
    $fresh = rc_paid($this->tenant, 10);
    $ancient = rc_paid($this->tenant, 15 * 24 * 60);
    $failed = rc_paid($this->tenant, 45, MerchantPaymentStatus::Failed);

    $this->artisan('ventpay:reconcile-merchant-invoices')->assertSuccessful();

    expect(rc_docs($this->tenant, $fresh))->toBe([])
        ->and(rc_docs($this->tenant, $ancient))->toBe([])
        ->and(rc_docs($this->tenant, $failed))->toBe([])
        ->and($this->calls)->toBe(0);
});

it('korlátos köteg: egy futás legfeljebb a köteg méretét nyitja, a maradékot a következő', function () {
    config()->set('ventpay.invoicing.merchant.reconcile_batch', 2);
    $ids = [rc_paid($this->tenant, 50), rc_paid($this->tenant, 49), rc_paid($this->tenant, 48)];

    $this->artisan('ventpay:reconcile-merchant-invoices')->assertSuccessful();
    $opened = array_filter($ids, fn (string $id): bool => rc_docs($this->tenant, $id) !== []);
    expect($opened)->toHaveCount(2)->and(rc_docs($this->tenant, $ids[2]))->toBe([]);

    $this->artisan('ventpay:reconcile-merchant-invoices')->assertSuccessful();
    expect(rc_docs($this->tenant, $ids[2]))->toHaveCount(1);
});

it('a köteg már az első lapon megtelhet: akkor is jelzi, hogy korlátba ütközött', function () {
    $ids = [rc_paid($this->tenant, 50), rc_paid($this->tenant, 49)];
    $this->context->bind($this->tenant->id, Mode::Test);

    $result = app(MerchantFiscalIssuance::class)->reconcileMissing(Carbon::now()->subDays(14), Carbon::now()->subMinutes(30), 1);

    expect($result['opened'])->toHaveCount(1)->and($result['capped'])->toBeTrue()->and($result['failed'])->toBe([]);
});

it('egy mérgezett fizetés nem állítja meg a tenantot: azonosító és kivételosztály a logban és az auditban, a többi megy', function () {
    config()->set('ventpay.invoicing.merchant.reconcile_batch', 1);
    // A row the schema refuses (a line text longer than its column) — for `pass` payments only.
    config()->set('ventpay.invoicing.merchant.line_descriptions.pass', 'MERGEZETT-'.str_repeat('x', 300));
    $poisoned = rc_paid($this->tenant, 50, MerchantPaymentStatus::Succeeded, MerchantPaymentPurpose::Pass);
    $healthy = rc_paid($this->tenant, 49);
    $lines = [];
    Log::listen(function ($message) use (&$lines): void {
        $lines[] = $message->message.' '.json_encode($message->context);
    });

    // Fails (the alarm) — but the healthy payment behind the poisoned one is opened in the same run.
    $this->artisan('ventpay:reconcile-merchant-invoices')->assertFailed();

    expect(rc_docs($this->tenant, $poisoned))->toBe([])->and(rc_docs($this->tenant, $healthy))->toHaveCount(1);

    $this->context->bind($this->tenant->id, Mode::Test);
    $audit = DB::table('audit_logs')->where('action', 'merchant_fiscal_document.reconcile_failed')->where('resource_id', $poisoned)->first();
    expect($audit)->not->toBeNull()->and(json_decode((string) $audit->changes, true))->toBe(['exception' => QueryException::class]);
    $this->context->forget();

    $all = implode("\n", $lines);
    expect($all)->toContain($poisoned)->not->toContain('MERGEZETT');

    // The next run is not stuck behind it either.
    $later = rc_paid($this->tenant, 40);
    $this->artisan('ventpay:reconcile-merchant-invoices')->assertFailed();
    expect(rc_docs($this->tenant, $later))->toHaveCount(1);
});

it('korlátos olvasás: a felső korlátnál megálló futás a kurzorát a következőre hagyja — a hosszú ablak sorra kerül, nem mindig az eleje', function () {
    config()->set('ventpay.invoicing.merchant.reconcile_batch', 1);
    config()->set('ventpay.invoicing.merchant.reconcile_scan_limit', 2);
    $this->context->bind($this->tenant->id, Mode::Test);
    $invoiced = [rc_paid($this->tenant, 60), rc_paid($this->tenant, 59)];
    $this->context->bind($this->tenant->id, Mode::Test);
    foreach ($invoiced as $id) {
        app(MerchantFiscalIssuance::class)->openForPayment($id);
    }
    $this->context->forget();
    $lost = rc_paid($this->tenant, 45);

    // First run: reads the two invoiced ones and stops at its bound.
    $this->artisan('ventpay:reconcile-merchant-invoices')->assertSuccessful();
    expect(rc_docs($this->tenant, $lost))->toBe([]);

    // Second run: goes on where the first stopped.
    $this->artisan('ventpay:reconcile-merchant-invoices')->assertSuccessful();
    expect(rc_docs($this->tenant, $lost))->toHaveCount(1);

    // A cursor this API did not issue is not trusted: the run starts over.
    Cache::put('ventpay:reconcile-merchant-invoices:'.$this->tenant->id.':test', 'nem-kurzor', 60);
    $this->artisan('ventpay:reconcile-merchant-invoices')->assertSuccessful();
});

it('egy tenant hibája riaszt (a futás bukik), de a többit nem hagyja ki', function () {
    $beta = rc_tenant('rc-gamma');
    $theirs = rc_paid($beta, 45);
    $real = app(MerchantFiscalIssuance::class);
    $alpha = $this->tenant->id;
    app()->instance(MerchantFiscalIssuance::class, new class($real, $alpha) implements MerchantFiscalIssuance
    {
        public function __construct(private MerchantFiscalIssuance $real, private string $broken) {}

        public function openForPayment(string $merchantPaymentId): ?string
        {
            return $this->real->openForPayment($merchantPaymentId);
        }

        public function openFinalAfterAppointment(string $depositPaymentId, ?string $serviceDate): string
        {
            return $this->real->openFinalAfterAppointment($depositPaymentId, $serviceDate);
        }

        public function reconcileMissing(DateTimeInterface $since, DateTimeInterface $before, int $limit, ?string $cursor = null): array
        {
            if (app(TenantContext::class)->id() === $this->broken) {
                throw new RuntimeException('adatbázis-hiba');
            }

            return $this->real->reconcileMissing($since, $before, $limit, $cursor);
        }

        public function openForRefund(string $merchantRefundId): ?string
        {
            return $this->real->openForRefund($merchantRefundId);
        }

        public function issue(string $documentId): void
        {
            $this->real->issue($documentId);
        }

        public function due(): array
        {
            return $this->real->due();
        }

        public function requeue(string $merchantId, array $errorCodes, ?string $customerId = null): array
        {
            return $this->real->requeue($merchantId, $errorCodes, $customerId);
        }

        public function reopen(string $documentId, string $reason, string $operator): void
        {
            $this->real->reopen($documentId, $reason, $operator);
        }
    });

    $this->artisan('ventpay:reconcile-merchant-invoices')->assertFailed();

    expect(rc_docs($beta, $theirs))->toHaveCount(1);
});

it('tenantonként, a saját RLS-e alatt; a tenantra szűkíthető; élő világot kapcsolók nélkül nem söpör', function () {
    $beta = rc_tenant('rc-beta');
    $mine = rc_paid($this->tenant, 45);
    $theirs = rc_paid($beta, 45);

    $this->artisan('ventpay:reconcile-merchant-invoices', ['--tenant' => $beta->id])->assertSuccessful();
    expect(rc_docs($beta, $theirs))->toHaveCount(1)->and(rc_docs($this->tenant, $mine))->toBe([]);

    $this->artisan('ventpay:reconcile-merchant-invoices')->assertSuccessful();
    expect(rc_docs($this->tenant, $mine))->toHaveCount(1)
        ->and(rc_docs($this->tenant, $mine)[0]->tenant_id)->toBe($this->tenant->id);

    expect(fn () => $this->artisan('ventpay:reconcile-merchant-invoices', ['--mode' => 'live'])->run())->toThrow(LiveModeUnavailable::class);
});

it('strukturált log azonosítókkal és számokkal — vevőnév, cím nélkül', function () {
    rc_paid($this->tenant, 45);
    $lines = [];
    Log::listen(function ($message) use (&$lines): void {
        $lines[] = $message->message.' '.json_encode($message->context);
    });

    $this->artisan('ventpay:reconcile-merchant-invoices')->assertSuccessful();

    $all = implode("\n", $lines);
    expect($all)->toContain('reconcil')->toContain($this->tenant->id)->toContain('"opened":1')
        ->not->toContain('Titkos')->not->toContain('Bartók')->not->toContain('1114');
});

it('ütemezve van, óránként, átfedés ellen védett', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'ventpay:reconcile-merchant-invoices'));

    expect($event)->not->toBeNull()->and($event->withoutOverlapping)->toBeTrue()->and($event->expression)->toBe('40 * * * *');
});

it('egy fizetés SQL-hibája a külső tranzakcióban csak azt a fizetést görgeti vissza (mentési pont): az audit megíródik, a kurzor halad, a többi megnyílik', function () {
    // v1.36.0 (a v1.35.0 biztonsági review-ja): a hiba a bizonylat saját
    // tranzakcióján KÍVÜL, a fizetés első olvasásában történik. Mentési pont
    // nélkül a külső tranzakció „aborted" állapotba kerül, a hibát rögzítő
    // audit-írás is elbukik, és az egész tenant-futás megszakad.
    $poisoned = rc_paid($this->tenant, 50);
    $healthy = rc_paid($this->tenant, 49);
    $fired = false;
    $connection = DB::connection();
    $connection->beforeExecuting(function (string $query, array $bindings) use ($connection, $poisoned, &$fired): void {
        if ($fired || ! str_starts_with($query, 'select') || ! str_contains($query, '"merchant_fiscal_documents"') || ! in_array($poisoned, $bindings, true)
            // The payment's own look-up (`limit 1`), not the page's `in (…)` read.
            || ! str_contains($query, 'limit 1')) {
            return;
        }

        $fired = true;
        // A real SQL error on the same connection, inside whatever transaction is open.
        $connection->select('select 1 / 0');
    });

    expect($connection->transactionLevel())->toBeGreaterThan(0);

    $this->artisan('ventpay:reconcile-merchant-invoices')->assertFailed();

    expect($fired)->toBeTrue()
        ->and(rc_docs($this->tenant, $poisoned))->toBe([])
        ->and(rc_docs($this->tenant, $healthy))->toHaveCount(1);

    $this->context->bind($this->tenant->id, Mode::Test);
    $audit = DB::table('audit_logs')->where('action', 'merchant_fiscal_document.reconcile_failed')->where('resource_id', $poisoned)->first();
    expect($audit)->not->toBeNull()->and(json_decode((string) $audit->changes, true))->toBe(['exception' => QueryException::class]);
    $this->context->forget();

    // The cursor moved past it: the next run does not try the poisoned payment again.
    $this->artisan('ventpay:reconcile-merchant-invoices')->assertSuccessful();
});

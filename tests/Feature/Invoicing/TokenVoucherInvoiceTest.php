<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\TokenPackageDocuments;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedInvoicer;

uses(RefreshesSchema::class, LoadsTaxRates::class, CreatesBillingDocuments::class);

/**
 * HUMAN-QUEUE #84, tulajdonosi döntés (2026-10-15, B3): a token-csomag
 * számláján a tétel neve a CSOMAG neve, és a megjegyzés mondja ki, hogy egycélú
 * utalvány (Áfa tv. 18/A. §). Az előfizetés számlája változatlan.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->loadTaxRate('HU', 'standard', 2_700);

    DB::table('invoicer_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'null',
        'active' => true, 'display_name' => 'Teszt', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->seen = null;
    app()->instance(Invoicer::class, new ScriptedInvoicer(
        onIssue: function (IssueInvoiceRequest $request) {
            $this->seen = $request;

            return new FiscalDocumentResult(
                externalId: 'T-1', number: 'T-1', kind: FiscalDocumentKind::Invoice, isFiscal: true,
                pdf: new PdfResult('%PDF-1.4'), navStatus: 'reported',
            );
        },
        onFetchPdf: fn (): PdfResult => new PdfResult('%PDF-1.4'),
    ));
});

it('a token-csomag számláján a tétel a csomag neve, a megjegyzés az egycélú utalvány', function () {
    $customers = app(Customers::class);
    $customerId = $customers->create('Vevő Kft.')->id;
    $address = $customers->setBillingAddress($customerId, 'HU', '1051', 'Budapest', 'Fő utca 1.');
    $customers->setBillingProfile($customerId, 'HUF', $address);

    $packages = app(TokenPackages::class);
    $package = $packages->publish(
        $packages->create('ventsign', 'whatsapp-s', 'WhatsApp értesítés S csomag', 100, 365, 'standard', Money::of(5_000, new Currency('HUF', 0)))->id
    );

    $document = app(TokenPackageDocuments::class)->open((string) Str::uuid(), $customerId, $package->id);
    app(BillingDocuments::class)->finalize($document->id);

    app(FiscalIssuance::class)->issueFor($document->id);

    expect($this->seen->lineDescription)->toBe('WhatsApp értesítés S csomag')
        ->and($this->seen->remark)->toBe('Egycélú utalvány (Áfa tv. 18/A. §)');
});

it('az előfizetés számlája NEM kap tételnevet és utalvány-megjegyzést', function () {
    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    app(FiscalIssuance::class)->issueFor($documentId);

    expect($this->seen->lineDescription)->toBeNull()
        ->and($this->seen->remark)->toBeNull();
});

it('a tételnév és a megjegyzés a kérés DIGESTJÉBE is bekerül — egy beállításcsere más kérés', function () {
    // venture-reviewer (A12, BLOKKOLÓ volt): az utalvány-megjegyzés
    // konfigurációból jön; ha a digest nem látja, egy kísérlet és az
    // újrapróbája közti csere ugyanazzal a kulccsal más dokumentumot küld,
    // miközben a reissue-őr „ugyanazt kérték”-et mond.
    app()->instance(Invoicer::class, new ScriptedInvoicer(
        onIssue: fn () => throw InvoicerUnavailable::because('teszt'),
        onFetchPdf: fn (): PdfResult => new PdfResult('%PDF-1.4'),
    ));

    $customers = app(Customers::class);
    $customerId = $customers->create('Vevő Kft.')->id;
    $address = $customers->setBillingAddress($customerId, 'HU', '1051', 'Budapest', 'Fő utca 1.');
    $customers->setBillingProfile($customerId, 'HUF', $address);

    $packages = app(TokenPackages::class);
    $package = $packages->publish(
        $packages->create('ventsign', 'whatsapp-s', 'WhatsApp értesítés S csomag', 100, 365, 'standard', Money::of(5_000, new Currency('HUF', 0)))->id
    );

    $document = app(TokenPackageDocuments::class)->open((string) Str::uuid(), $customerId, $package->id);
    app(BillingDocuments::class)->finalize($document->id);

    try {
        app(FiscalIssuance::class)->issueFor($document->id);
    } catch (InvoicerUnavailable) {
    }

    config()->set('ventpay.invoicing.szamlazz.voucher_note', 'Egycélú utalvány');

    try {
        app(FiscalIssuance::class)->issueFor($document->id);
    } catch (InvoicerUnavailable) {
    }

    $digests = DB::table('fiscal_document_attempts')->orderBy('attempt')->pluck('payload_digest')->all();

    expect($digests)->toHaveCount(2)
        ->and($digests[0])->not->toBe($digests[1]);
});

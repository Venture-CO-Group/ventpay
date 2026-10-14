<?php

declare(strict_types=1);

use App\Modules\Invoicing\Application\IssueFiscalDocument;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedInvoicer;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * A céges vevő adószáma a számlára kerül (tulajdonosi döntés, 2026-10-13,
 * HUMAN-QUEUE #119 (b)): magyar vevőnél a magyar adószám, uniós vevőnél a
 * közösségi adószám — rossz mezőbe soha.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    DB::table('invoicer_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'null',
        'active' => true, 'display_name' => 'Teszt', 'created_at' => now(), 'updated_at' => now(),
    ]);

    Carbon::setTestNow(Carbon::parse('2026-05-01T10:00:00Z'));
});

afterEach(fn () => Carbon::setTestNow());

/**
 * The buyer tax number the invoicer was asked to print, for a customer with
 * this tax identity on its billing profile.
 */
function issued_buyer_tax_number(?array $identity): array
{
    $seen = [];

    app()->instance(Invoicer::class, new ScriptedInvoicer(
        onIssue: function (IssueInvoiceRequest $request) use (&$seen) {
            $seen[] = [$request->buyer->taxNumber, $request->buyer->euVatNumber];

            throw InvoicerUnavailable::because('csak a kérést nézzük');
        },
        onFetchPdf: fn (): PdfResult => new PdfResult('%PDF-1.4'),
    ));
    app()->forgetInstance(FiscalIssuance::class);

    $documentId = test()->createBillingDocument(test()->tenant->id, withTaxDetermination: true);
    $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');

    if ($identity !== null) {
        $identityId = (string) Str::uuid();
        DB::table('tax_identities')->insert([
            'id' => $identityId, 'tenant_id' => test()->tenant->id, 'customer_id' => $customerId,
            'kind' => $identity[0], 'value' => $identity[1], 'country' => $identity[2],
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('customer_billing_profiles')->where('customer_id', $customerId)->update(['tax_identity_id' => $identityId]);
    }

    try {
        app()->call([new IssueFiscalDocument(test()->tenant->id, $documentId, Mode::Test), 'handle']);
    } catch (InvoicerUnavailable) {
        // The request is what this test reads.
    }

    expect($seen)->toHaveCount(1);

    return $seen[0];
}

it('a vevő adószámát a számlára teszi — a magyart a magyar, a közösségit a közösségi mezőbe (#78, #119)', function (?array $identity, array $expected) {
    expect(issued_buyer_tax_number($identity))->toBe($expected);
})->with([
    'magyar cég, magyar adószám' => [['tax_number', '12345678-2-13', 'HU'], ['12345678-2-13', null]],
    'német cég, közösségi adószám: a közösségi mezőbe' => [['eu_vat', 'DE123456789', 'DE'], [null, 'DE123456789']],
    'magyar cég csak közösségi adószámmal: egyik mezőbe sem' => [['eu_vat', 'HU12345678', 'HU'], [null, null]],
    'nem uniós nemzeti szám: egyik mezőbe sem' => [['tax_number', '27/123/45678', 'DE'], [null, null]],
    'magánszemély' => [null, [null, null]],
]);

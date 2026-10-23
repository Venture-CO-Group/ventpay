<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Vemoa M3.4 (2026-10-23): a family app lists its customer's invoices and
 * hands the customer the PDF — the one ventPay's invoice pipeline already
 * archived from the invoicer (spec 13.4). Nothing is rendered here.
 */
beforeEach(function () {
    Storage::fake('local');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'inv-api-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'inv-api-beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    $this->context->bind($this->beta->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => ['invoices.read'], 'customer_ref_prefix' => 'vemoa']);

    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => ['invoices.read', 'subscriptions.read'], 'customer_ref_prefix' => 'vemoa']);
    active_service_client(['client_id' => 'other', 'name' => 'Other', 'scopes' => ['invoices.read'], 'customer_ref_prefix' => 'other']);

    $this->account = (string) Str::uuid();
    DB::table('invoicer_accounts')->insert([
        'id' => $this->account, 'tenant_id' => $this->tenant->id, 'provider' => 'null',
        'active' => true, 'display_name' => 'Teszt', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->document = $this->createBillingDocument($this->tenant->id, 'HUF');
    $customer = (string) DB::table('billing_documents')->where('id', $this->document)->value('customer_id');
    DB::table('customers')->where('id', $customer)->update(['external_ref' => 'vemoa:biz_1']);

    $this->foreignDocument = $this->createBillingDocument($this->tenant->id, 'HUF');
    $foreignCustomer = (string) DB::table('billing_documents')->where('id', $this->foreignDocument)->value('customer_id');
    DB::table('customers')->where('id', $foreignCustomer)->update(['external_ref' => 'other:biz_9']);

    $this->invoice = inv_api_fiscal($this->tenant->id, $this->account, $this->document, 'invoice', 'issued', '2026-01-10T10:00:00Z', number: 'VEM-2026-1', gross: 12_700, pdf: true);
    $this->correction = inv_api_fiscal($this->tenant->id, $this->account, $this->document, 'receipt', 'issued', '2026-02-10T10:00:00Z', number: 'VEM-2026-2', gross: 2_540, pdf: false);
    $this->pending = inv_api_fiscal($this->tenant->id, $this->account, $this->document, 'storno', 'pending', null);
    $this->foreign = inv_api_fiscal($this->tenant->id, $this->account, $this->foreignDocument, 'invoice', 'issued', '2026-01-11T10:00:00Z', number: 'OTH-1', gross: 5_000, pdf: true);

    $this->context->forget();
});

function inv_api_fiscal(
    string $tenantId,
    string $account,
    string $documentId,
    string $kind,
    string $state,
    ?string $issuedAt,
    ?string $number = null,
    ?int $gross = null,
    bool $pdf = false,
): string {
    $id = (string) Str::uuid();
    $reference = $pdf ? 'ventvault-pending/'.$tenantId.'/'.$id.'.pdf' : null;

    DB::table('fiscal_documents')->insert([
        'id' => $id, 'tenant_id' => $tenantId, 'billing_document_id' => $documentId,
        'invoicer_account_id' => $account, 'kind' => $kind, 'state' => $state,
        'external_id' => $state === 'issued' ? 'ext-'.$id : null,
        'number' => $state === 'issued' ? $number : null,
        'is_fiscal' => $state === 'issued',
        'idempotency_key' => 'invoice:'.$id,
        'issued_at' => $issuedAt === null ? null : Carbon::parse($issuedAt),
        'expected_gross_minor' => $gross,
        'amount_currency' => $gross === null ? null : 'HUF',
        'pdf_reference' => $reference,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    if ($reference !== null) {
        Storage::disk('local')->put($reference, '%PDF-1.4 '.$number);
    }

    return $id;
}

function inv_api_get(string $tenantId, string $uri, string $client = 'vemoa', string $scope = 'invoices.read')
{
    return test()->withHeaders(['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => $tenantId, 'scope' => $scope,
    ]))])->get($uri, ['Accept' => 'application/json']);
}

it('a vevő kiállított számláit adja, a legújabbal kezdve — a függőben lévőt nem', function () {
    inv_api_get($this->tenant->id, '/v1/invoices?customer_ref=vemoa:biz_1')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $this->correction)
        ->assertJsonPath('data.0.kind', 'receipt')
        ->assertJsonPath('data.0.number', 'VEM-2026-2')
        ->assertJsonPath('data.0.total.amount_minor', 2_540)
        ->assertJsonPath('data.0.total.currency', 'HUF')
        ->assertJsonPath('data.0.pdf_available', false)
        ->assertJsonPath('data.1.id', $this->invoice)
        ->assertJsonPath('data.1.billing_document_id', $this->document)
        ->assertJsonPath('data.1.customer_ref', 'vemoa:biz_1')
        ->assertJsonPath('data.1.is_fiscal', true)
        ->assertJsonPath('data.1.issued_at', '2026-01-10T10:00:00Z')
        ->assertJsonPath('data.1.pdf_available', true)
        ->assertJsonPath('meta.next_cursor', null);
});

it('cursorral lapoz, ismétlés és kihagyás nélkül', function () {
    $first = inv_api_get($this->tenant->id, '/v1/invoices?customer_ref=vemoa:biz_1&limit=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->correction);

    $cursor = $first->json('meta.next_cursor');
    expect($cursor)->toBeString();

    inv_api_get($this->tenant->id, '/v1/invoices?customer_ref=vemoa:biz_1&limit=1&cursor='.$cursor)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->invoice)
        ->assertJsonPath('meta.next_cursor', null);
});

it('egy értelmezhetetlen cursor 422 — nem csendben az első oldal', function () {
    inv_api_get($this->tenant->id, '/v1/invoices?customer_ref=vemoa:biz_1&cursor=bm90LWEtY3Vyc29y')
        ->assertStatus(422);
});

it('ismeretlen, idegen előtagú vagy idegen bérlőbeli vevőre 404', function (string $which) {
    [$tenant, $ref, $client] = match ($which) {
        'unknown' => [$this->tenant->id, 'vemoa:nobody', 'vemoa'],
        'foreign prefix' => [$this->tenant->id, 'other:biz_9', 'vemoa'],
        'other app on ours' => [$this->tenant->id, 'vemoa:biz_1', 'other'],
        'foreign tenant' => [$this->beta->id, 'vemoa:biz_1', 'vemoa'],
    };

    inv_api_get($tenant, '/v1/invoices?customer_ref='.$ref, $client)
        ->assertNotFound()
        ->assertJsonPath('type', 'https://ventpay.app/problems/customer-not-found');
})->with(['unknown', 'foreign prefix', 'other app on ours', 'foreign tenant']);

it('a customer_ref kötelező', function () {
    inv_api_get($this->tenant->id, '/v1/invoices')->assertStatus(422);
});

it('az invoices.read scope kell', function () {
    inv_api_get($this->tenant->id, '/v1/invoices?customer_ref=vemoa:biz_1', scope: 'subscriptions.read')->assertForbidden();
    inv_api_get($this->tenant->id, "/v1/invoices/{$this->invoice}/pdf", scope: 'subscriptions.read')->assertForbidden();
});

it('a PDF-et az archívumból adja, letöltésként, gyorsítótár nélkül', function () {
    $response = inv_api_get($this->tenant->id, "/v1/invoices/{$this->invoice}/pdf")->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename="VEM-2026-1.pdf"')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->getContent())->toBe('%PDF-1.4 VEM-2026-1');
});

it('még nem archivált PDF-re 409 invoice-pdf-not-ready', function () {
    inv_api_get($this->tenant->id, "/v1/invoices/{$this->correction}/pdf")
        ->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/invoice-pdf-not-ready');
});

it('idegen vevő, függőben lévő, ismeretlen vagy értelmezhetetlen számla PDF-je 404', function (string $which) {
    [$tenant, $id, $client] = match ($which) {
        'foreign customer' => [$this->tenant->id, $this->foreign, 'vemoa'],
        'other app on ours' => [$this->tenant->id, $this->invoice, 'other'],
        'foreign tenant' => [$this->beta->id, $this->invoice, 'vemoa'],
        'pending' => [$this->tenant->id, $this->pending, 'vemoa'],
        'unknown' => [$this->tenant->id, (string) Str::uuid(), 'vemoa'],
        'malformed' => [$this->tenant->id, 'nope', 'vemoa'],
    };

    inv_api_get($tenant, "/v1/invoices/{$id}/pdf", $client)->assertNotFound();
})->with(['foreign customer', 'other app on ours', 'foreign tenant', 'pending', 'unknown', 'malformed']);

it('egy számla nélküli vevőre üres lista, nem 404', function () {
    app(TenantContext::class)->runFor($this->tenant->id, fn () => app(Customers::class)
        ->create('Új Kft.', null, 'vemoa:biz_new'), Mode::Test);

    inv_api_get($this->tenant->id, '/v1/invoices?customer_ref=vemoa:biz_new')
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('meta.next_cursor', null);
});

it('a rögzített összeg nélküli bizonylat a számlázási bizonylat végösszegét adja, a sztornó semmit', function () {
    app(TenantContext::class)->runFor($this->tenant->id, fn () => DB::table('fiscal_documents')->where('id', $this->pending)->update([
        'state' => 'issued', 'external_id' => 'ext-sto', 'number' => 'STO-1', 'issued_at' => Carbon::parse('2026-03-11T10:00:00Z'),
    ]), Mode::Test);
    $storno = $this->pending;
    $proforma = app(TenantContext::class)->runFor($this->tenant->id, fn () => inv_api_fiscal($this->tenant->id, $this->account, $this->document, 'proforma', 'issued', '2026-03-10T10:00:00Z', number: 'DIJ-1'), Mode::Test);

    $response = inv_api_get($this->tenant->id, '/v1/invoices?customer_ref=vemoa:biz_1')->assertOk();
    $byId = collect($response->json('data'))->keyBy('id');

    expect($byId[$proforma]['total'])->toMatchArray(['currency' => 'HUF'])
        ->and($byId[$proforma]['total']['amount_minor'])->toBeInt()
        ->and($byId[$storno]['total'])->toBeNull();
});

it('egy archívumból már nem olvasható PDF 409, és nem szivárogtat utat', function () {
    $id = app(TenantContext::class)->runFor($this->tenant->id, fn () => inv_api_fiscal($this->tenant->id, $this->account, $this->foreignDocument, 'proforma', 'issued', '2026-03-12T10:00:00Z', number: 'DIJ-2', pdf: true), Mode::Test);
    app(TenantContext::class)->runFor($this->tenant->id, fn () => DB::table('customers')
        ->where('id', DB::table('billing_documents')->where('id', $this->foreignDocument)->value('customer_id'))
        ->update(['external_ref' => 'vemoa:biz_2']), Mode::Test);
    Storage::disk('local')->delete('ventvault-pending/'.$this->tenant->id.'/'.$id.'.pdf');

    inv_api_get($this->tenant->id, "/v1/invoices/{$id}/pdf")
        ->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/invoice-pdf-not-ready');
});

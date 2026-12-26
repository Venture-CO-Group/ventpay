<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Domain\ExternalRefPrefixMismatch;
use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Identity\Domain\CustomerRefPrefixTaken;
use App\Modules\Identity\Domain\PrefixRole;
use App\Modules\Identity\Domain\ServiceScope;
use App\Modules\Identity\Infrastructure\Sso\ServiceClientLookup;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Merchant\BusinessCategory;
use App\Modules\Payments\Domain\Merchant\LegalForm;
use App\Modules\Payments\Domain\Merchant\MerchantDraft;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Csak olvasó társ-kliens egy már birtokolt előtagon (2026-12-26).
 *
 * A `venthub` bérlő `venthub` előtagja a ventHub kliensé (customers.read,
 * checkout.write). A ventSSO-nak ugyanezeknek a `venthub:` ügyfeleknek a
 * licenceit kell olvasnia (`GET /v1/customers/{ref}/licences`), hogy egy
 * előfizetési webhook után app-hozzáférést adjon. Egy előtagnak továbbra is
 * EGY gazdája van; mellé `--reader`-rel csak olvasó kliens vehető fel, ami
 * soha nem ír: sem ügyfelet nem „tűz ki", sem írási scope-ot nem kap meg.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'venthub', 'name' => 'ventHub', 'timezone' => 'Europe/Budapest']);
    $this->context = app(TenantContext::class);

    $this->artisan('ventpay:register-service-client', [
        'tenant' => 'venthub', 'client_id' => 'venthub', '--name' => 'ventHub',
        '--prefix' => 'venthub', '--scope' => ['customers.read', 'checkout.write'], '--attest' => true,
    ])->assertSuccessful();
});

afterEach(function () {
    app(CurrentActor::class)->forget();
    app(TenantContext::class)->forget();
});

function reader_row(string $tenantId, string $clientId = 'ventsso'): ?object
{
    return app(TenantContext::class)->runFor(
        $tenantId,
        fn () => DB::table('service_clients')->where('client_id', $clientId)->first(),
        Mode::Test,
    );
}

/**
 * @param  array<string, mixed>  $overrides
 */
function register_reader(array $overrides = []): mixed
{
    return test()->artisan('ventpay:register-service-client', array_merge([
        'tenant' => 'venthub', 'client_id' => 'ventsso', '--name' => 'ventSSO',
        '--prefix' => 'venthub', '--scope' => ['customers.read'], '--reader' => true, '--attest' => true,
    ], $overrides));
}

function reader_get(string $tenantId, string $uri, string $client, string $scope): TestResponse
{
    return test()->withHeaders(['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => $tenantId, 'scope' => $scope,
    ]))])->getJson($uri);
}

/**
 * @param  array<string, mixed>  $body
 */
function reader_post(string $tenantId, string $uri, string $client, string $scope, array $body = []): TestResponse
{
    return test()->withHeaders([
        'Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
            'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => $tenantId, 'scope' => $scope,
        ])),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson($uri, $body);
}

it('egy csak olvasó klienst felvesz a gazda előtagjára, auditálva', function () {
    register_reader()->assertSuccessful();

    $row = reader_row($this->tenant->id);

    expect($row)->not->toBeNull()
        ->and($row->customer_ref_prefix)->toBe('venthub')
        ->and($row->prefix_role)->toBe('reader')
        ->and(json_decode((string) $row->scopes, true))->toBe(['customers.read'])
        ->and($row->credential_status)->toBe('active');

    // The owner is untouched: still the one owner of the prefix.
    expect(reader_row($this->tenant->id, 'venthub')->prefix_role)->toBe('owner');

    $audit = $this->context->runFor($this->tenant->id, fn () => DB::table('audit_logs')
        ->where('action', 'service_client.registered')->where('resource_id', $row->id)->first(), Mode::Test);

    expect($audit)->not->toBeNull()
        ->and(json_decode((string) $audit->changes, true))->toMatchArray([
            'client_id' => 'ventsso', 'scopes' => ['customers.read'],
            'customer_ref_prefix' => 'venthub', 'prefix_role' => 'reader',
        ]);
});

it('írási scope-pal az olvasó klienst elutasítja', function (array $scopes) {
    register_reader(['--scope' => $scopes])->assertFailed();

    expect(reader_row($this->tenant->id))->toBeNull();
})->with([
    'checkout.write' => [['checkout.write']],
    'olvasás mellett írás' => [['customers.read', 'subscriptions.write']],
    'tokens.write' => [['customers.read', 'tokens.write']],
    'usage.write' => [['usage.write']],
    'merchants.invoicer.write' => [['merchants.invoicer.write']],
]);

it('csak olvasó scope-ok minősülnek olvasónak — minden más írás', function () {
    expect(ServiceScope::readOnly())->toBe(array_values(array_filter(
        ServiceScope::values(),
        fn (string $scope): bool => str_ends_with($scope, '.read'),
    )))->and(ServiceScope::readOnly())->not->toContain('checkout.write');
});

it('gazda nélküli előtagra olvasót nem vesz fel', function () {
    register_reader(['--prefix' => 'senkie'])->assertFailed();

    expect(reader_row($this->tenant->id))->toBeNull();
});

it('visszavont gazda előtagjára olvasót nem vesz fel', function () {
    $this->context->runFor($this->tenant->id, function () {
        app(ServiceClients::class)->revoke('venthub', 'HQ-teszt', 'cli');
    }, Mode::Test);

    register_reader()->assertFailed();

    expect(reader_row($this->tenant->id))->toBeNull();
});

it('két gazda továbbra sem osztozhat egy előtagon', function () {
    $this->artisan('ventpay:register-service-client', [
        'tenant' => 'venthub', 'client_id' => 'masik', '--name' => 'Másik',
        '--prefix' => 'venthub', '--scope' => ['customers.read'],
    ])->assertFailed();

    expect(reader_row($this->tenant->id, 'masik'))->toBeNull();

    $this->context->runFor($this->tenant->id, function () {
        expect(fn () => app(ServiceClients::class)->register('masik', 'Másik', ['customers.read'], 'venthub', null, 'cli'))
            ->toThrow(CustomerRefPrefixTaken::class);
    }, Mode::Test);
});

it('az adatbázis sem enged írási vagy nem szöveg scope-ot olvasónak', function (array $scopes) {
    $this->context->runFor($this->tenant->id, function () use ($scopes) {
        expect(fn () => active_service_client([
            'client_id' => 'csempeszett', 'name' => 'Csempészett', 'scopes' => $scopes,
            'customer_ref_prefix' => 'venthub', 'prefix_role' => 'reader',
        ]))->toThrow(QueryException::class, 'service_clients_reader_scopes_are_read_only');
    }, Mode::Test);
})->with([
    'írás' => [['customers.read', 'checkout.write']],
    'nem szöveg' => [['customers.read', 1]],
]);

it('az adatbázis előtag nélküli vagy ismeretlen szerepet sem enged', function (array $row, string $constraint) {
    $this->context->runFor($this->tenant->id, function () use ($row, $constraint) {
        expect(fn () => active_service_client($row + ['client_id' => 'x', 'name' => 'X', 'scopes' => ['customers.read']]))
            ->toThrow(QueryException::class, $constraint);
    }, Mode::Test);
})->with([
    'olvasó előtag nélkül' => [['customer_ref_prefix' => null, 'prefix_role' => 'reader'], 'service_clients_reader_has_a_prefix'],
    'ismeretlen szerep' => [['customer_ref_prefix' => 'venthub', 'prefix_role' => 'admin'], 'service_clients_prefix_role_is_known'],
]);

it('az olvasó a gazda ügyfeleinek licenceit olvassa', function () {
    register_reader()->assertSuccessful();

    $this->context->runFor($this->tenant->id, function () {
        app(Customers::class)->create('Acme Kft.', null, 'venthub:org_1');
        app(Customers::class)->create('Idegen Kft.', null, 'ventdocs:org_1');
    }, Mode::Test);

    reader_get($this->tenant->id, '/v1/customers/org_1/licences', 'ventsso', 'customers.read')
        ->assertOk()
        ->assertJsonPath('data', []);
    reader_get($this->tenant->id, '/v1/customers/venthub:org_1/licences', 'ventsso', 'customers.read')->assertOk();
    // Another app's customer stays the same 404 the owner gets.
    reader_get($this->tenant->id, '/v1/customers/ventdocs:org_1/licences', 'ventsso', 'customers.read')->assertNotFound();
    // The same answer the owner gets for the same customer.
    reader_get($this->tenant->id, '/v1/customers/org_1/licences', 'venthub', 'customers.read')->assertOk();
});

it('az olvasó nem ér el írási végpontot', function () {
    register_reader()->assertSuccessful();

    reader_post($this->tenant->id, '/v1/checkout-sessions', 'ventsso', 'checkout.write', ['customer_ref' => 'venthub:org_1'])
        ->assertForbidden();
    reader_post($this->tenant->id, '/v1/billing-portal-sessions', 'ventsso', 'checkout.write')->assertForbidden();
});

it('mélységi védelem: az olvasó szerep plafonja csak olvasó scope-ot enged át', function () {
    // `ServiceClientLookup` narrows a reader's granted set through this on
    // EVERY request, so a write scope that reached the row some other way
    // (the CHECK constraint refuses every ordinary write) never reaches the
    // identity `RequireScope` consults.
    expect(PrefixRole::Reader->ceiling(['customers.read', 'checkout.write', 'subscriptions.write', 'invoices.read']))
        ->toBe(['customers.read', 'invoices.read'])
        ->and(PrefixRole::Owner->ceiling(['customers.read', 'checkout.write']))
        ->toBe(['customers.read', 'checkout.write']);

    register_reader()->assertSuccessful();

    $identity = app(ServiceClientLookup::class)->identityFor($this->tenant->id, 'ventsso', ['customers.read', 'checkout.write']);

    expect($identity->scopes)->toBe(['customers.read'])
        ->and($identity->allows('checkout.write'))->toBeFalse();
});

it('mélységi védelem: olvasó nevében ügyfél nem tűzhető ki az előtag alá', function () {
    register_reader()->assertSuccessful();

    $this->context->bind($this->tenant->id, Mode::Test);
    app(CurrentActor::class)->bind(AuditActor::serviceClient('ventsso'));

    expect(fn () => app(Customers::class)->create('Acme Kft.', null, 'venthub:org_2'))
        ->toThrow(ExternalRefPrefixMismatch::class);
    expect(fn () => app(Customers::class)->assertExternalRefAllowed('venthub:org_2'))
        ->toThrow(ExternalRefPrefixMismatch::class);

    // Nor a merchant: the Payments prefix guard is the same rule.
    expect(fn () => app(Merchants::class)->create(new MerchantDraft(
        externalRef: 'venthub:salon-1', legalForm: LegalForm::Company, legalName: 'Próba Szalon Kft.',
        displayName: 'Próba Szalon', email: 'salon@example.com', phone: null, url: null,
        businessCategory: BusinessCategory::HairSalon, country: 'HU', currency: 'HUF',
        taxNumber: null, euVatNumber: null, registeredAddress: null, representative: null,
    )))->toThrow(ExternalRefPrefixMismatch::class);

    // The owner still can.
    app(CurrentActor::class)->bind(AuditActor::serviceClient('venthub'));
    expect(app(Customers::class)->create('Acme Kft.', null, 'venthub:org_2')->externalRef)->toBe('venthub:org_2');
});

it('a gazda visszavonása nem lépteti elő csendben az olvasót', function () {
    register_reader()->assertSuccessful();

    $this->context->runFor($this->tenant->id, function () {
        app(ServiceClients::class)->revoke('venthub', 'HQ-teszt', 'cli');

        $reader = app(ServiceClients::class)->find('ventsso');

        expect($reader->prefixRole)->toBe(PrefixRole::Reader)
            ->and($reader->isPrefixReader())->toBeTrue()
            // Only an owner holds a prefix: a person may no longer write
            // under it, the same as with no client at all.
            ->and(app(ServiceClients::class)->prefixIsLive('venthub'))->toBeFalse();

        // A new owner may take the prefix; the reader stays a reader beside it.
        app(ServiceClients::class)->register('venthub-2', 'ventHub 2', ['customers.read'], 'venthub', null, 'cli');
        expect(app(ServiceClients::class)->find('venthub-2')->prefixRole)->toBe(PrefixRole::Owner)
            ->and(app(ServiceClients::class)->find('ventsso')->prefixRole)->toBe(PrefixRole::Reader);
    }, Mode::Test);

    expect(reader_row($this->tenant->id)->prefix_role)->toBe('reader');

    // Still read-only, still unable to pin a customer.
    $this->context->bind($this->tenant->id, Mode::Test);
    app(CurrentActor::class)->bind(AuditActor::serviceClient('ventsso'));
    expect(fn () => app(Customers::class)->create('Acme Kft.', null, 'venthub:org_3'))
        ->toThrow(ExternalRefPrefixMismatch::class);
});

it('újrafuttatva a szerepet nem írja át, és szól, ha mást kértek', function () {
    register_reader()->assertSuccessful();

    register_reader(['--reader' => false])
        ->expectsOutputToContain('already on record')
        ->assertSuccessful();

    expect(reader_row($this->tenant->id)->prefix_role)->toBe('reader');
});

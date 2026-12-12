<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Gateway\AccountSessionRequest;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountRequest;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountUpdate;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Merchant\BusinessCategory;
use App\Modules\Payments\Domain\Merchant\DisabledReason;
use App\Modules\Payments\Domain\Merchant\LegalForm;
use App\Modules\Payments\Domain\Merchant\MerchantStatus;
use App\Modules\Payments\Domain\Merchant\OnboardingComponent;
use App\Modules\Payments\Domain\Merchant\RequirementCode;
use App\Modules\Payments\Infrastructure\Stripe\StripeAccountStateMapper;
use App\Modules\Payments\Infrastructure\Stripe\StripeClient;
use App\Modules\Payments\Infrastructure\Stripe\StripeConnect;
use App\Modules\Payments\Infrastructure\Stripe\StripeErrorMapper;
use App\Modules\Payments\Infrastructure\Stripe\StripeGateway;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * Connect V3a (ADR 0012 3.–4.): the Stripe adapter behind ConnectGateway.
 * The fixtures are DOCUMENTATION-derived until HUMAN-QUEUE #150 lets the
 * sandbox create accounts (tests/Fixtures/stripe/connect/README.md).
 */

function connect_fixture(string $name): array
{
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode((string) file_get_contents(base_path("tests/Fixtures/stripe/connect/{$name}.json")), true, 512, JSON_THROW_ON_ERROR);

    return $decoded;
}

function connect_request(LegalForm $form = LegalForm::Company, array $overrides = []): ConnectedAccountRequest
{
    $values = array_replace([
        'merchantId' => '0193a1d2-0000-7000-8000-000000000001',
        'country' => 'HU',
        'currency' => 'HUF',
        'legalForm' => $form,
        'legalName' => 'Próba Szalon Kft.',
        'displayName' => 'Próba Szalon',
        'email' => 'salon@example.com',
        'phone' => '+36301234567',
        'url' => 'https://proba-szalon.example',
        'businessCategory' => BusinessCategory::HairSalon,
        'taxNumber' => '12345678-2-41',
        'euVatNumber' => 'HU12345678',
        'registeredAddress' => ['line1' => 'Fő utca 1.', 'line2' => null, 'city' => 'Budapest', 'postal_code' => '1011', 'country' => 'HU'],
        'representative' => ['first_name' => 'Anna', 'last_name' => 'Kovács', 'email' => 'anna@example.com', 'phone' => '+36301111111'],
        'idempotencyKey' => 'merchant-create:abc',
    ], $overrides);

    return new ConnectedAccountRequest(...$values);
}

beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.publishable_key', 'pk_'.'test_placeholder');

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_platform', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Platform sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->gateway = app(StripeGateway::class);
});

it('a Stripe adapter a connect képességet hordozza, és a ConnectGateway szerződést teljesíti', function () {
    expect($this->gateway)->toBeInstanceOf(ConnectGateway::class)
        ->and($this->gateway->capabilities()->supports('connect'))->toBeTrue();
});

it('a fiókot a tulajdonos döntése szerinti konfigurációval hozza létre (#147: full Dashboard, Stripe-felelősség, a merchant fizet)', function () {
    Http::fake(['api.stripe.com/v1/accounts' => Http::response(connect_fixture('account_created'))]);

    $state = $this->gateway->createConnectedAccount(connect_request());

    expect($state->reference)->toBe('acct_1ProbeCreated000');

    Http::assertSent(function (Request $request) {
        $form = $request->data();

        return $request->url() === 'https://api.stripe.com/v1/accounts'
            && $request->method() === 'POST'
            && $form['controller']['requirement_collection'] === 'stripe'
            && $form['controller']['losses']['payments'] === 'stripe'
            && $form['controller']['fees']['payer'] === 'account'
            && $form['controller']['stripe_dashboard']['type'] === 'full'
            && $form['capabilities']['card_payments']['requested'] === 'true'
            && $form['country'] === 'HU'
            && $form['default_currency'] === 'huf'
            && $form['business_type'] === 'company'
            && $form['company']['name'] === 'Próba Szalon Kft.'
            && $form['company']['tax_id'] === '12345678-2-41'
            && $form['company']['vat_id'] === 'HU12345678'
            && $form['company']['address']['city'] === 'Budapest'
            && $form['business_profile']['name'] === 'Próba Szalon'
            && $form['business_profile']['mcc'] === '7230'
            && $form['business_profile']['url'] === 'https://proba-szalon.example'
            && $form['business_profile']['support_email'] === 'salon@example.com'
            && $form['business_profile']['support_phone'] === '+36301234567'
            && ! isset($form['individual'])
            && ! isset($form['tos_acceptance'])
            && str_starts_with((string) $request->header('Idempotency-Key')[0], 'ventpay_');
    });
});

it('egyéni vállalkozó és magánszemély: individual, a képviselő adataival előtöltve', function (LegalForm $form) {
    Http::fake(['api.stripe.com/v1/accounts' => Http::response(connect_fixture('account_created'))]);

    $this->gateway->createConnectedAccount(connect_request($form));

    Http::assertSent(fn (Request $request) => $request->data()['business_type'] === 'individual'
        && $request->data()['individual']['first_name'] === 'Anna'
        && $request->data()['individual']['last_name'] === 'Kovács'
        && $request->data()['individual']['address']['postal_code'] === '1011'
        && ! isset($request->data()['company']));
})->with([LegalForm::Individual, LegalForm::SoleProprietor]);

it('a tevékenység-kategória zárt táblával képeződik MCC-re', function (BusinessCategory $category, string $mcc) {
    Http::fake(['api.stripe.com/v1/accounts' => Http::response(connect_fixture('account_created'))]);

    $this->gateway->createConnectedAccount(connect_request(overrides: ['businessCategory' => $category]));

    Http::assertSent(fn (Request $request) => $request->data()['business_profile']['mcc'] === $mcc);
})->with([
    [BusinessCategory::HairSalon, '7230'],
    [BusinessCategory::BeautySalon, '7230'],
    [BusinessCategory::Barber, '7230'],
    [BusinessCategory::NailSalon, '7230'],
    [BusinessCategory::Massage, '7297'],
    [BusinessCategory::Spa, '7298'],
    [BusinessCategory::Fitness, '7997'],
    [BusinessCategory::HealthPractitioner, '8099'],
    [BusinessCategory::OtherPersonalService, '7299'],
]);

it('minden kategóriának van MCC-je — új kategória leképzés nélkül nem kerülhet be', function () {
    Http::fake(['api.stripe.com/v1/accounts' => Http::response(connect_fixture('account_created'))]);

    foreach (BusinessCategory::cases() as $category) {
        $this->gateway->createConnectedAccount(connect_request(overrides: ['businessCategory' => $category, 'idempotencyKey' => 'k:'.$category->value]));
    }

    Http::assertSentCount(count(BusinessCategory::cases()));
});

it('a követelményeket ventPay-kódokra képezi le, sorrendtartóan és ismétlés nélkül', function () {
    Http::fake(['api.stripe.com/v1/accounts/*' => Http::response(connect_fixture('account_created'))]);

    $state = $this->gateway->retrieveConnectedAccount('acct_1ProbeCreated000');

    expect($state->currentlyDue)->toBe([
        RequirementCode::WebsiteOrDescription,
        RequirementCode::BusinessAddress,
        RequirementCode::BusinessTaxId,
        RequirementCode::BankAccount,
        RequirementCode::RepresentativeIdentity,
        RequirementCode::RepresentativeAddress,
        RequirementCode::RepresentativeContact,
        RequirementCode::Owners,
        RequirementCode::Directors,
        RequirementCode::TermsAcceptance,
    ])
        ->and($state->pastDue)->toBe([RequirementCode::BankAccount, RequirementCode::TermsAcceptance])
        ->and($state->eventuallyDue)->toContain(RequirementCode::RepresentativeIdentityDocument)
        ->and($state->disabledReason)->toBe(DisabledReason::RequirementsOverdue)
        ->and($state->chargesEnabled)->toBeFalse()
        ->and($state->started)->toBeFalse()
        ->and($state->submitted)->toBeFalse()
        ->and(MerchantStatus::of($state))->toBe(MerchantStatus::NotStarted);
});

it('beküldött, ellenőrzés alatt álló fiók: pending_verification, határidővel', function () {
    Http::fake(['api.stripe.com/v1/accounts/*' => Http::response(connect_fixture('account_pending_verification'))]);

    $state = $this->gateway->retrieveConnectedAccount('acct_1ProbePending000');

    expect($state->submitted)->toBeTrue()
        ->and($state->started)->toBeTrue()
        ->and($state->pendingVerification)->toBe([RequirementCode::BusinessTaxId, RequirementCode::RepresentativeIdentityDocument])
        ->and($state->disabledReason)->toBe(DisabledReason::VerificationPending)
        ->and($state->currentDeadline?->getTimestamp())->toBe(1767225600)
        ->and(MerchantStatus::of($state))->toBe(MerchantStatus::PendingVerification);
});

it('aktív fiók: terhelhető és kifizethető, nincs nyitott követelmény', function () {
    Http::fake(['api.stripe.com/v1/accounts/*' => Http::response(connect_fixture('account_enabled'))]);

    $state = $this->gateway->retrieveConnectedAccount('acct_1ProbeEnabled000');

    expect($state->chargesEnabled)->toBeTrue()
        ->and($state->payoutsEnabled)->toBeTrue()
        ->and($state->currentlyDue)->toBe([])
        ->and($state->disabledReason)->toBeNull()
        ->and(MerchantStatus::of($state))->toBe(MerchantStatus::Active);
});

it('elutasított fiók: rejected, a szolgáltató okkódja nélkül', function () {
    Http::fake(['api.stripe.com/v1/accounts/*' => Http::response(connect_fixture('account_rejected'))]);

    $state = $this->gateway->retrieveConnectedAccount('acct_1ProbeRejected00');

    expect($state->rejected)->toBeTrue()
        ->and($state->disabledReason)->toBe(DisabledReason::Rejected)
        ->and(MerchantStatus::of($state))->toBe(MerchantStatus::Rejected);
});

it('ismeretlen követelménykód → other, és figyelmeztetés a leképzés bővítéséért (a kód a logban, a fiók nem)', function () {
    Log::spy();
    Http::fake(['api.stripe.com/v1/accounts/*' => Http::response(connect_fixture('account_unknown_requirement'))]);

    $state = $this->gateway->retrieveConnectedAccount('acct_1ProbeUnknown000');

    expect($state->currentlyDue)->toBe([RequirementCode::Other, RequirementCode::BusinessDetails])
        ->and($state->disabledReason)->toBe(DisabledReason::Other);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => str_contains($message, 'requirement')
        && ($context['requirement'] ?? null) === 'some_future_field.added_by_stripe'
        && ! str_contains(json_encode($context), 'acct_'))->once();
});

it('a frissítés csak a kért mezőket küldi, és a weboldal törölhető', function () {
    Http::fake(['api.stripe.com/v1/accounts/*' => Http::response(connect_fixture('account_created'))]);

    $this->gateway->updateConnectedAccount(new ConnectedAccountUpdate(
        accountReference: 'acct_1ProbeCreated000', displayName: 'Új Név', email: 'help@example.com', phone: '+36309999999',
        url: null, clearUrl: true, idempotencyKey: 'merchant-update:1',
    ));

    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.stripe.com/v1/accounts/acct_1ProbeCreated000'
        && $request->data() === ['business_profile' => [
            'name' => 'Új Név', 'support_email' => 'help@example.com', 'support_phone' => '+36309999999', 'url' => '',
        ]]);
});

it('a fiókhivatkozás csak acct_ alakú lehet: útvonal-injekció nincs', function (string $reference) {
    Http::fake();

    expect(fn () => $this->gateway->retrieveConnectedAccount($reference))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with(['../customers', 'acct_x/../../balance', 'cus_123', '', "acct_1Abc\n"]);

it('az Account Session a kért komponensekkel, a titkot és a publikus kulcsot a ventPay-nek adja, tárolás nélkül', function () {
    Http::fake(['api.stripe.com/v1/account_sessions' => Http::response(connect_fixture('account_session'))]);

    $session = $this->gateway->createAccountSession(new AccountSessionRequest(
        accountReference: 'acct_1ProbeCreated000',
        components: [OnboardingComponent::Onboarding, OnboardingComponent::Management, OnboardingComponent::Notifications],
        idempotencyKey: 'session:1',
    ));

    expect($session->secret)->toBe('example-client-secret-placeholder')
        ->and($session->publicKey)->toBe('pk_'.'test_placeholder')
        ->and($session->component)->toBe('stripe-connect')
        ->and($session->expiresAt->getTimestamp())->toBe(1765500000);

    Http::assertSent(fn (Request $request) => $request->data() === [
        'account' => 'acct_1ProbeCreated000',
        'components' => [
            'account_onboarding' => ['enabled' => 'true', 'features' => ['external_account_collection' => 'true', 'disable_stripe_user_authentication' => 'false']],
            'account_management' => ['enabled' => 'true', 'features' => ['external_account_collection' => 'true', 'disable_stripe_user_authentication' => 'false']],
            'notification_banner' => ['enabled' => 'true', 'features' => ['external_account_collection' => 'true', 'disable_stripe_user_authentication' => 'false']],
        ],
    ]);
});

it('a szolgáltató elutasítása GatewayCallFailed, nem nyers kivétel és nem üres állapot', function () {
    Http::fake(['api.stripe.com/v1/accounts' => Http::response(connect_fixture('account_error'), 400)]);

    expect(fn () => $this->gateway->createConnectedAccount(connect_request()))->toThrow(GatewayCallFailed::class);
});

it('a publikus kulcs a világhoz kötött, és a session ELŐTT ellenőrzött: rossz vagy hiányzó kulcsnál a Stripe-ot sem hívjuk', function (string $key) {
    config()->set('ventpay.payments.stripe.publishable_key', $key);
    Http::fake();

    expect(fn () => $this->gateway->createAccountSession(new AccountSessionRequest(
        accountReference: 'acct_1ProbeCreated000', components: [OnboardingComponent::Onboarding], idempotencyKey: 'session:2',
    )))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
})->with(['pk_'.'live_placeholder', '', 'sk_'.'test_wrong_kind']);

it('az éles világban csak az élő publikus kulcs megy át', function () {
    config()->set('ventpay.payments.stripe.live_publishable_key', 'pk_'.'test_placeholder');
    $guard = new StripeConnect(
        app(StripeClient::class),
        app(StripeErrorMapper::class),
        app(StripeAccountStateMapper::class),
        new class implements TenantContext
        {
            public function has(): bool
            {
                return true;
            }

            public function id(): string
            {
                return 'x';
            }

            public function mode(): Mode
            {
                return Mode::Live;
            }

            public function bind(string $tenantId, Mode $mode): void {}

            public function forget(): void {}
        },
    );
    $method = new ReflectionMethod($guard, 'publishableKey');

    expect(fn () => $method->invoke($guard))->toThrow(RuntimeException::class);

    config()->set('ventpay.payments.stripe.live_publishable_key', 'pk_'.'live_placeholder');
    expect($method->invoke($guard))->toBe('pk_'.'live_placeholder');
});

it('a visszakapott fiókazonosító is szigorú alakú: záró sortörés vagy idegen azonosító nem íródik el', function (string $id) {
    Http::fake(['api.stripe.com/v1/accounts' => Http::response(['id' => $id] + connect_fixture('account_created'))]);

    expect(fn () => $this->gateway->createConnectedAccount(connect_request()))->toThrow(GatewayCallFailed::class);
})->with(["acct_1Abc\n", 'cus_123', 'acct_']);

it('a már létrehozott személyek (person_…) hiánya mezőcsalád szerint képeződik', function () {
    Log::spy();
    Http::fake(['api.stripe.com/v1/accounts/*' => Http::response(array_replace_recursive(connect_fixture('account_unknown_requirement'), [
        'requirements' => ['currently_due' => ['person_1Abc.verification.document', 'person_1Abc.address.city', 'person_2Xyz.email', 'person_2Xyz.dob.day'], 'disabled_reason' => 'under_review'],
    ]))]);

    $state = $this->gateway->retrieveConnectedAccount('acct_1ProbeUnknown000');

    expect($state->currentlyDue)->toBe([
        RequirementCode::RepresentativeIdentityDocument,
        RequirementCode::RepresentativeAddress,
        RequirementCode::RepresentativeContact,
        RequirementCode::RepresentativeIdentity,
    ])->and($state->disabledReason)->toBe(DisabledReason::UnderReview);
    Log::shouldNotHaveReceived('warning');
});

it('egy ismeretlen követelmény olvasásonként egyszer figyelmeztet, és az ismeretlen letiltási ok is figyelmeztet', function () {
    Log::spy();
    Http::fake(['api.stripe.com/v1/accounts/*' => Http::response(array_replace_recursive(connect_fixture('account_unknown_requirement'), [
        'requirements' => ['eventually_due' => ['some_future_field.added_by_stripe'], 'past_due' => ['some_future_field.added_by_stripe']],
    ]))]);

    $this->gateway->retrieveConnectedAccount('acct_1ProbeUnknown000');

    Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c = []) => ($c['requirement'] ?? null) === 'some_future_field.added_by_stripe')->once();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c = []) => ($c['disabled_reason'] ?? null) === 'some_new_reason')->once();
});

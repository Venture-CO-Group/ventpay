<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Payments\Domain\Contracts\GatewayAccountSwitch;
use App\Modules\Payments\Domain\Contracts\GatewayObjectOwners;
use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Payments\Infrastructure\Elavon\ElavonWebhookVerifier;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Application\ProcessGatewayEvent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Bérlőnként választható gateway (tulajdonosi döntés, 2026-11-01; spec 2.4:
 * több gateway egyszerre aktív). Választás nélkül a telepítés drivere marad —
 * a mai viselkedés —; a tulajdonos egy regisztrált fiókot aktivál, világonként.
 */
const PTG_ELAVON = 'https://uat.api.converge.eu.elavonaws.com';

/** Elavon's own documented example secret, from the KAT vector file — not repeated here. */
function ptg_secret(): string
{
    return (string) json_decode((string) file_get_contents(__DIR__.'/../../Golden/vectors/elavon-signature.json'), true, flags: JSON_THROW_ON_ERROR)['secret'];
}

function ptg_account(string $tenantId, string $provider, bool $live = false): string
{
    $id = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $id, 'tenant_id' => $tenantId, 'provider' => $provider,
        'external_account_id' => $provider.'-acct-'.substr($id, 0, 8), 'livemode' => $live, 'credential_source' => 'env',
        'display_name' => ucfirst($provider), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.elavon.merchant_alias', 'sandboxalias');
    config()->set('ventpay.payments.elavon.secret_key', 'sk_sandbox_testing_000');
    config()->set('ventpay.payments.elavon.webhook_signer_id', 'signer01');
    config()->set('ventpay.payments.elavon.webhook_secret', ptg_secret());

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'ptg-vemoa', 'name' => 'Vemoa', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
    $this->stripe = ptg_account($this->tenant->id, 'stripe');
    $this->elavon = ptg_account($this->tenant->id, 'elavon');
});

it('választás nélkül a telepítés drivere a válasz — ma is ugyanaz, mint eddig', function () {
    expect(app(GatewayProviders::class)->active())->toBe('stripe')
        ->and(app(GatewayProviders::class)->configured())->toBe('stripe');

    $this->context->forget();
    expect(app(GatewayProviders::class)->active())->toBe('stripe');
});

it('a tulajdonos világonként aktivál egy fiókot — indokkal, auditálva, a másik világot nem érinti', function () {
    app(GatewayAccountSwitch::class)->activate($this->elavon, 'A Vemoa-előfizetés az Elavonon megy.');

    expect(app(GatewayProviders::class)->active())->toBe('elavon');

    $audit = DB::table('audit_logs')->where('action', 'gateway_account.activated')->first();
    $changes = json_decode((string) $audit->changes, true);

    expect($changes['provider'])->toBe('elavon')
        ->and(app(Reasons::class)->find((string) $changes['reason_ref']))->toBe('A Vemoa-előfizetés az Elavonon megy.')
        ->and(json_encode($changes))->not->toContain('Elavonon megy');

    // again: nothing moves, nothing is audited twice
    app(GatewayAccountSwitch::class)->activate($this->elavon, 'Még egyszer.');
    expect(DB::table('audit_logs')->where('action', 'gateway_account.activated')->count())->toBe(1);

    // back to Stripe: one active per world, the index holds it
    app(GatewayAccountSwitch::class)->activate($this->stripe, 'Vissza.');
    expect(app(GatewayProviders::class)->active())->toBe('stripe')
        ->and(DB::table('gateway_accounts')->where('active', true)->count())->toBe(1);

    expect(fn () => DB::table('gateway_accounts')->update(['active' => true]))->toThrow(QueryException::class);
});

it('indok, ismert fiók és a kötött világ nélkül nem aktivál', function () {
    expect(fn () => app(GatewayAccountSwitch::class)->activate($this->elavon, '  '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(GatewayAccountSwitch::class)->activate((string) Str::uuid(), 'x'))->toThrow(InvalidArgumentException::class);

    $live = ptg_account($this->tenant->id, 'elavon', live: true);

    expect(fn () => app(GatewayAccountSwitch::class)->activate($live, 'egy élő fiók a teszt világból'))->toThrow(InvalidArgumentException::class);

    // a stopped account, or one whose credential is missing, is not a gateway to move to
    DB::table('gateway_accounts')->where('id', $this->elavon)->update(['new_charges_stopped_at' => now(), 'new_charges_stopped_reason_ref' => (string) Str::uuid()]);
    expect(fn () => app(GatewayAccountSwitch::class)->activate($this->elavon, 'leállított'))->toThrow(InvalidArgumentException::class);

    DB::table('gateway_accounts')->where('id', $this->elavon)->update(['new_charges_stopped_at' => null, 'new_charges_stopped_reason_ref' => null]);
    config()->set('ventpay.payments.elavon.secret_key', '');
    expect(fn () => app(GatewayAccountSwitch::class)->activate($this->elavon, 'kulcs nélkül'))->toThrow(InvalidArgumentException::class)
        ->and(app(GatewayProviders::class)->active())->toBe('stripe');
});

it('a meglévő objektum a sajátja gatewayén marad, ha a bérlő közben váltott', function () {
    app(GatewayObjectOwners::class)->claim('pi_old_stripe_payment', GatewayObjectKind::PaymentIntent, 'stripe');
    app(GatewayAccountSwitch::class)->activate($this->elavon, 'Váltás.');

    $providers = app(GatewayProviders::class);

    expect($providers->ofReference('pi_old_stripe_payment'))->toBe('stripe')
        ->and($providers->ofReference('ismeretlen'))->toBe('elavon');

    // another tenant's claim on a reference never routes this tenant's call
    $other = Tenant::create(['slug' => 'ptg-other', 'name' => 'Más', 'timezone' => 'Europe/Budapest']);
    $this->context->runFor($other->id, fn () => app(GatewayObjectOwners::class)->claim('pi_masik_berloe', GatewayObjectKind::PaymentIntent, 'stripe'), Mode::Test);
    expect($providers->ofReference('pi_masik_berloe'))->toBe('elavon');

    // a new claim without a provider is the active gateway's
    app(GatewayObjectOwners::class)->claim('sale0001aaaabbbbcccc', GatewayObjectKind::PaymentIntent);
    expect(DB::table('gateway_object_owners')->where('object_reference', 'sale0001aaaabbbbcccc')->value('provider'))->toBe('elavon');
});

it('a parancs a tulajdonos lépése: regisztrált fiók nélkül megáll, azzal aktivál', function () {
    $this->context->forget();

    $this->artisan('ventpay:activate-gateway', ['tenant' => 'ptg-vemoa', 'provider' => 'simplepay', '--reason' => 'x'])->assertFailed();
    $this->artisan('ventpay:activate-gateway', ['tenant' => 'ptg-vemoa', 'provider' => 'elavon'])->assertFailed();
    $this->artisan('ventpay:activate-gateway', ['tenant' => 'ptg-vemoa', 'provider' => 'elavon', '--reason' => 'A Vemoa az Elavonon.'])
        ->expectsOutputToContain('elavon')
        ->assertSuccessful();

    $active = $this->context->runFor($this->tenant->id, fn () => app(GatewayProviders::class)->active(), Mode::Test);
    expect($active)->toBe('elavon');
});

it('webhookot csak a drivertől, vagy olyan beállított szolgáltatótól fogad, akinél már van objektuma valamelyik bérlőnek', function () {
    // before any object exists with Elavon: a configured key alone is not enough
    $this->context->forget();
    expect(app(GatewayProviders::class)->acceptsEventsFrom('elavon'))->toBeFalse();

    $this->context->bind($this->tenant->id, Mode::Test);
    app(GatewayObjectOwners::class)->claim('shopper0001', GatewayObjectKind::Customer, 'elavon');
    $this->context->forget();
    $body = '{"href":"'.PTG_ELAVON.'/notifications/note0001","id":"note0001","eventType":"saleSettled","resourceType":"transaction","resource":"'.PTG_ELAVON.'/transactions/sale0001","createdAt":"2026-11-01T10:00:00.000Z"}';

    $this->call('POST', '/webhooks/elavon', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_SIGNATURE_SIGNER01' => ElavonWebhookVerifier::sign($body, ptg_secret()),
    ], $body)->assertStatus(201);

    expect(DB::table('gateway_events')->where('provider', 'elavon')->value('external_event_id'))->toBe('note0001');
    Queue::assertPushed(ProcessGatewayEvent::class);

    // the same body again: stored once
    $this->call('POST', '/webhooks/elavon', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_SIGNATURE_SIGNER01' => ElavonWebhookVerifier::sign($body, ptg_secret()),
    ], $body)->assertStatus(201);
    expect(DB::table('gateway_events')->where('provider', 'elavon')->count())->toBe(1);

    // nobody has a SimplePay account, and it is not the driver
    $this->postJson('/webhooks/simplepay', ['x' => 1])->assertStatus(503);

    expect(app(GatewayProviders::class)->acceptsEventsFrom('elavon'))->toBeTrue()
        ->and(app(GatewayProviders::class)->acceptsEventsFrom('simplepay'))->toBeFalse()
        ->and(app(GatewayProviders::class)->acceptsEventsFrom('null'))->toBeFalse()
        ->and(app(GatewayProviders::class)->acceptsEventsFrom('paypal'))->toBeFalse();
});

it('a pull-feed ugyanabba a csővezetékbe tölt, és amit már ismer, azt nem tárolja újra', function () {
    // the feed is read for an active account (or one still holding live objects — ElavonStandbyTest)
    app(GatewayAccountSwitch::class)->activate($this->elavon, 'A Vemoa az Elavonon.');
    $this->context->forget();
    Http::fake([
        PTG_ELAVON.'/notifications?*' => Http::response(['items' => [[
            'href' => PTG_ELAVON.'/notifications/note0002', 'id' => 'note0002', 'eventType' => 'saleCaptured',
            'resourceType' => 'transaction', 'resource' => PTG_ELAVON.'/transactions/sale0002', 'createdAt' => '2026-11-01T10:00:00.000Z',
        ]]]),
        PTG_ELAVON.'/payment-method-sessions?*' => Http::response(['items' => []]),
    ]);

    $this->artisan('ventpay:poll-gateway-notifications', ['provider' => 'elavon'])->assertSuccessful();
    $this->artisan('ventpay:poll-gateway-notifications', ['provider' => 'elavon'])->assertSuccessful();

    expect(DB::table('gateway_events')->where('provider', 'elavon')->pluck('external_event_id')->all())->toBe(['note0002'])
        ->and((bool) DB::table('gateway_events')->where('external_event_id', 'note0002')->value('livemode'))->toBeFalse();
    Queue::assertPushed(ProcessGatewayEvent::class, 1);
});

it('a connector-képernyőn a tulajdonos aktivál, más szerep nem', function () {
    Queue::fake();
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $session = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];
    $post = fn (string $role) => $this->withSession($session($role))
        ->withHeader('Idempotency-Key', (string) Str::uuid())
        ->post("/admin/connectors/gateways/{$this->elavon}/activate", ['reason' => 'A Vemoa az Elavonon.']);

    $post('finance')->assertForbidden();
    expect(app(GatewayProviders::class)->active())->toBe('stripe');

    $post('owner')->assertRedirect('/admin/connectors');
    expect(app(GatewayProviders::class)->active())->toBe('elavon');
});

it('ha a feed csak részben olvasható, a kurzor nem lép — a következő futás ugyanazt az ablakot olvassa', function () {
    // the feed is read for an active account (or one still holding live objects — ElavonStandbyTest)
    app(GatewayAccountSwitch::class)->activate($this->elavon, 'A Vemoa az Elavonon.');
    $this->context->forget();
    Http::fake([
        PTG_ELAVON.'/notifications?*' => Http::response(['items' => []]),
        PTG_ELAVON.'/payment-method-sessions?*' => Http::sequence()
            ->push(['status' => 400], 400)
            ->push(['items' => []]),
    ]);

    $this->artisan('ventpay:poll-gateway-notifications', ['provider' => 'elavon'])->assertSuccessful();
    expect(Cache::get('ventpay:gateway-poll:elavon:test'))->toBeNull();

    $this->artisan('ventpay:poll-gateway-notifications', ['provider' => 'elavon'])->assertSuccessful();
    expect(Cache::get('ventpay:gateway-poll:elavon:test'))->toBeString();
});

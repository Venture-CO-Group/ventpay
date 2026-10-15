<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Documents\FinalizedEvent;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Fx\Domain\AppliedRate;
use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\FxConversion;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Payments\Domain\Gateway\FeeEvent;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * UI v2 U6: az ügyfél- és a fizetés-részletnézet.
 *
 * A következő számla a számlázó futás SAJÁT kalkulátora (a számokat a
 * `NextInvoicePreviewTest` méri a futáshoz); a money rail lépései a fizetés
 * saját soraiból és eseményeiből jönnek; a díj és az átváltás a KÖNYVELT
 * tételből, hogy a képernyő ne mondhasson mást, mint a főkönyv.
 */
beforeEach(function () {
    $this->withoutVite();
    Queue::fake();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'det-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    $this->currencies = app(Currencies::class);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];

    $this->payment = function (string $currency = 'HUF', string $state = 'succeeded', ?string $methodId = null): array {
        $documentId = $this->createBillingDocument($this->tenant->id, $currency);
        $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
        $id = (string) Str::uuid();
        $at = Carbon::parse('2026-10-14T09:30:00Z');

        DB::table('payments')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
            'customer_id' => $customerId, 'payment_method_id' => $methodId, 'state' => $state,
            'amount_minor' => 12_700, 'currency' => $currency, 'gateway_reference' => 'pi_titkos',
            'settled_at' => $state === 'succeeded' ? $at->copy()->addMinutes(2) : null,
            'created_at' => $at, 'updated_at' => $at,
        ]);

        return [$id, $documentId, $customerId];
    };
});

function det_attempt(object $t, string $paymentId, int $ordinal, string $state, string $at): void
{
    DB::table('payment_attempts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $t->tenant->id, 'payment_id' => $paymentId, 'ordinal' => $ordinal,
        'idempotency_key' => 'idem-'.Str::random(8), 'off_session' => true, 'state' => $state,
        'attempted_at' => $at, 'created_at' => $at, 'updated_at' => $at,
    ]);
}

// ---------------------------------------------------------------- payment

it('a money rail lépései sorrendben jönnek, időbélyeggel: created → requires_action → succeeded → refunded → disputed', function () {
    [$id] = ($this->payment)();

    det_attempt($this, $id, 1, 'requires_action', '2026-10-14T09:30:05Z');
    det_attempt($this, $id, 2, 'succeeded', '2026-10-14T09:31:00Z');
    DB::table('refunds')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'payment_id' => $id, 'amount_minor' => 1_000,
        'currency' => 'HUF', 'state' => 'succeeded', 'reason_code' => 'requested_by_customer',
        'refunded_at' => '2026-10-15T08:00:00Z', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('disputes')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'payment_id' => $id,
        'gateway_reference' => 'dp_titkos', 'state' => 'under_review', 'reason' => 'fraudulent',
        'amount_minor' => 12_700, 'currency' => 'HUF', 'opened_at' => '2026-10-16T10:00:00Z',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $props = $this->withSession(($this->sessionAs)('finance'))->get("/admin/payments/{$id}")->assertOk()->viewData('page')['props'];

    expect(array_column($props['rail'], 'key'))->toBe(['created', 'requires_action', 'succeeded', 'refunded', 'disputed'])
        ->and(array_column($props['rail'], 'state'))->toBe(['done', 'done', 'done', 'done', 'failed'])
        ->and($props['rail'][0]['at'])->toBe('2026-10-14T09:30:00+00:00')
        ->and($props['rail'][1]['at'])->toBe('2026-10-14T09:30:05+00:00')
        ->and($props['rail'][2]['at'])->toBe('2026-10-14T09:32:00+00:00')
        ->and($props['rail'][3]['at'])->toBe('2026-10-15T08:00:00+00:00')
        ->and($props['rail'][4]['at'])->toBe('2026-10-16T10:00:00+00:00');
});

it('egy elbukott fizetés rail-je created → failed, a sikertelen lépés failed állapotú', function () {
    [$id] = ($this->payment)('HUF', 'failed');
    det_attempt($this, $id, 1, 'failed', '2026-10-14T09:30:07Z');

    $rail = $this->withSession(($this->sessionAs)('finance'))->get("/admin/payments/{$id}")->viewData('page')['props']['rail'];

    expect(array_column($rail, 'key'))->toBe(['created', 'failed'])
        ->and($rail[1]['state'])->toBe('failed')
        ->and($rail[1]['at'])->toBe('2026-10-14T09:30:07+00:00');
});

it('a folyamatban lévő fizetésnél a kimenet lépés még nincs kész — current, idő nélkül', function () {
    [$id] = ($this->payment)('HUF', 'processing');

    $rail = $this->withSession(($this->sessionAs)('finance'))->get("/admin/payments/{$id}")->viewData('page')['props']['rail'];

    expect(array_column($rail, 'state'))->toBe(['done', 'current'])->and($rail[1]['at'])->toBeNull();
});

it('a kártya márka, •••• utolsó négy és lejárat — a token és a szolgáltató nélkül', function () {
    $method = (string) Str::uuid();
    [, , $customerId] = ($this->payment)();
    DB::table('payment_methods')->insert([
        'id' => $method, 'tenant_id' => $this->tenant->id, 'customer_id' => $customerId,
        'gateway_token' => 'pm_titkos_token', 'provider' => 'stripe', 'brand' => 'visa', 'last_four' => '4242',
        'exp_month' => 3, 'exp_year' => 2029, 'created_at' => now(), 'updated_at' => now(),
    ]);
    [$id] = ($this->payment)('HUF', 'succeeded', $method);

    $props = $this->withSession(($this->sessionAs)('finance'))->get("/admin/payments/{$id}")->assertOk()->viewData('page')['props'];

    expect($props['card'])->toBe(['brand' => 'visa', 'lastFour' => '4242', 'expiry' => '03/29', 'detached' => false]);

    $raw = json_encode($props, JSON_THROW_ON_ERROR);

    expect($raw)->not->toContain('pm_titkos_token')->not->toContain('stripe')->not->toContain('pi_titkos');
});

it('kártya nélküli fizetésnél nincs kártya-blokk, ismeretlen lejáratnál az expiry null', function () {
    [$id] = ($this->payment)();
    expect($this->withSession(($this->sessionAs)('finance'))->get("/admin/payments/{$id}")->viewData('page')['props']['card'])->toBeNull();

    $method = (string) Str::uuid();
    [, , $customerId] = ($this->payment)();
    DB::table('payment_methods')->insert([
        'id' => $method, 'tenant_id' => $this->tenant->id, 'customer_id' => $customerId,
        'gateway_token' => 'pm_x', 'provider' => 'stripe', 'brand' => 'mastercard', 'last_four' => '5555',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    [$other] = ($this->payment)('HUF', 'succeeded', $method);

    expect($this->withSession(($this->sessionAs)('finance'))->get("/admin/payments/{$other}")->viewData('page')['props']['card']['expiry'])->toBeNull();
});

/**
 * A ledger-event booked the way the relay does it: with the id the producer
 * gave it, so the screen can find the entry again.
 *
 * @param  array<string, mixed>  $payload
 */
function det_book(object $t, string $name, array $payload, string $id): void
{
    app(PostLedgerEntries::class)->handle(new OutboxEvent($name, $payload, $id, $t->tenant->id));
}

it('a PSP-díj és a nettó a KÖNYVELT díjból jön, formázva — és hiányzik, amíg nincs könyvelve', function () {
    [$id] = ($this->payment)();

    $props = $this->withSession(($this->sessionAs)('finance'))->get("/admin/payments/{$id}")->viewData('page')['props'];
    expect($props['fees'])->toBeNull();

    det_book($this, 'psp_fee.observed', ['payment_id' => $id, 'fee_minor' => 450, 'currency' => 'HUF'], FeeEvent::idFor(FeeEvent::PSP_FEE_OBSERVED, $this->tenant->id, $id));

    $huf = $this->currencies->get('HUF');
    $props = $this->withSession(($this->sessionAs)('finance'))->get("/admin/payments/{$id}")->viewData('page')['props'];

    expect($props['fees'])->toBe([
        'psp' => Money::of(450, $huf)->displayIn('en'),
        'net' => Money::of(12_700 - 450, $huf)->displayIn('en'),
        'dispute' => null,
    ]);
});

it('az átváltás átláthatósága: az árfolyam, a forrás és a dátum a bizonylat KÖNYVELT jegyzéséről', function () {
    app()->instance(Fx::class, new class implements Fx
    {
        public function convert(Money $amount, Currency $into, string $onDate): FxConversion
        {
            return new FxConversion(
                amount: Money::of((int) round($amount->amountMinor * 3.9), $into),
                askedFor: $onDate,
                rates: [new AppliedRate('01930000-0000-7000-8000-0000000000bb', $amount->currency->code, '390.12', 1, '2026-10-13')],
            );
        }
    });
    DB::connection('pgsql_owner')->table('fx_rates')->insert([
        'id' => '01930000-0000-7000-8000-0000000000bb', 'currency' => 'EUR', 'unit' => 1, 'rate' => '390.12',
        'quote_date' => '2026-10-13', 'source' => 'mnb', 'fetched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    [$id, $documentId] = ($this->payment)('EUR');
    det_book($this, 'billing_document.finalized', [
        'billing_document_id' => $documentId, 'total_minor' => 12_700, 'tax_minor' => 0, 'currency' => 'EUR',
    ], FinalizedEvent::idFor($documentId));

    $props = $this->withSession(($this->sessionAs)('finance'))->get("/admin/payments/{$id}")->viewData('page')['props'];

    expect($props['fx'])->toBe(['currency' => 'EUR', 'unit' => 1, 'rate' => '390.12', 'source' => 'mnb', 'quoteDate' => '2026-10-13']);

    // A forintos fizetésnek nincs mit átváltania.
    [$huf] = ($this->payment)('HUF');
    expect($this->withSession(($this->sessionAs)('finance'))->get("/admin/payments/{$huf}")->viewData('page')['props']['fx'])->toBeNull();
});

it('a PDF-állapot a számla fiskális állapotából jön; /v1 PDF-link nincs', function () {
    [$id, $documentId] = ($this->payment)();

    $props = $this->withSession(($this->sessionAs)('finance'))->get("/admin/payments/{$id}")->viewData('page')['props'];
    expect($props['pdf'])->toBe(['status' => 'disabled', 'number' => null]);

    $account = (string) Str::uuid();
    DB::table('invoicer_accounts')->insert([
        'id' => $account, 'tenant_id' => $this->tenant->id, 'provider' => 'szamlazz_hu',
        'active' => true, 'display_name' => 'Számlázz.hu', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('fiscal_documents')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
        'invoicer_account_id' => $account, 'kind' => 'invoice', 'state' => 'issued', 'number' => 'VP-2026-1',
        'external_id' => 'ext-1', 'is_fiscal' => true, 'idempotency_key' => 'k-'.Str::random(8), 'issued_at' => now(), 'attempts' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $props = $this->withSession(($this->sessionAs)('finance'))->get("/admin/payments/{$id}")->viewData('page')['props'];

    expect($props['pdf'])->toBe(['status' => 'success', 'number' => 'VP-2026-1']);
});

it('idegen bérlő fizetése továbbra is 404 — a díj, a rail és a kártya sem szivárog', function () {
    $other = Tenant::create(['slug' => 'det-beta', 'name' => 'Béta', 'timezone' => 'Europe/Budapest']);
    $foreign = app(TenantContext::class)->runFor($other->id, function () use ($other): string {
        $doc = $this->createBillingDocument($other->id, 'HUF');
        $id = (string) Str::uuid();
        DB::table('payments')->insert([
            'id' => $id, 'tenant_id' => $other->id, 'billing_document_id' => $doc,
            'customer_id' => DB::table('billing_documents')->where('id', $doc)->value('customer_id'),
            'state' => 'succeeded', 'amount_minor' => 1, 'currency' => 'HUF', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }, Mode::Test);

    $this->withSession(($this->sessionAs)('finance'))->get("/admin/payments/{$foreign}")->assertNotFound();
    $this->withSession(($this->sessionAs)('support'))->get("/admin/payments/{$foreign}")->assertForbidden();
});

// --------------------------------------------------------------- customer

function det_customer(object $t, string $timing = 'arrears'): array
{
    config(['ventpay.billing.timing' => $timing]);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro csomag');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
    $customer = untaxed_customer(app(Customers::class)->create('Kovács Bt.')->id);
    $subscription = app(Subscriptions::class)->create($customer, $version->id, 'HUF');
    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'fizetve');
    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));

    return [$customer, $subscription->id];
}

afterEach(fn () => Carbon::setTestNow());

it('az ügyfél oldalán a következő számla EGYEZIK a számlázó futás eredményével', function () {
    [$customer, $subscriptionId] = det_customer($this);

    $props = $this->withSession(($this->sessionAs)('finance'))->get("/admin/customers/{$customer}")->assertOk()->viewData('page')['props'];

    expect($props['subscriptions'])->toHaveCount(1)
        ->and($props['subscriptions'][0])->toMatchArray(['id' => $subscriptionId, 'state' => 'active', 'plan' => 'Pro csomag']);

    $next = $props['subscriptions'][0]['nextInvoice'];
    $huf = $this->currencies->get('HUF');

    expect($next['total'])->toBe(Money::of(31_000, $huf)->displayIn('en'))
        ->and($next['lines'])->toHaveCount(1)
        ->and($next['lines'][0]['kind'])->toBe('subscription');

    // A futás ugyanezt a bizonylatot állítja ki.
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    expect((int) DB::table('billing_documents')->where('subscription_id', $subscriptionId)->value('total_minor'))->toBe(31_000);
});

it('a support szerepkör az ügyfelet és az előfizetést látja — a következő számlát és a fizetéseket NEM', function () {
    [$customer] = det_customer($this);

    $props = $this->withSession(($this->sessionAs)('support'))->get("/admin/customers/{$customer}")->assertOk()->viewData('page')['props'];

    expect($props['seesMoney'])->toBeFalse()
        ->and($props['payments'])->toBeNull()
        ->and($props['subscriptions'][0])->not->toHaveKey('nextInvoice');
});

it('az ügyfél fizetései a legújabbtól jönnek, formázott összeggel, a rail állapotával', function () {
    [$id, , $customerId] = ($this->payment)();

    $props = $this->withSession(($this->sessionAs)('finance'))->get("/admin/customers/{$customerId}")->assertOk()->viewData('page')['props'];

    expect($props['seesMoney'])->toBeTrue()
        ->and($props['payments'])->toHaveCount(1)
        ->and($props['payments'][0])->toBe([
            'id' => $id,
            'date' => '2026-10-14T09:30:00+00:00',
            'state' => 'succeeded',
            'amount' => Money::of(12_700, $this->currencies->get('HUF'))->displayIn('en'),
        ]);

    $raw = json_encode($props, JSON_THROW_ON_ERROR);

    expect($raw)->not->toContain('pi_titkos')->not->toContain('gatewayReference');
});

it('a kártya lejárata az ügyfél oldalán MM/YY, ismeretlen lejáratnál null — a token nélkül', function () {
    [, , $customerId] = ($this->payment)();
    DB::table('payment_methods')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'customer_id' => $customerId,
        'gateway_token' => 'pm_titkos_token_9', 'provider' => 'stripe', 'brand' => 'visa', 'last_four' => '4242',
        'exp_month' => 10, 'exp_year' => 2027, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $props = $this->withSession(($this->sessionAs)('support'))->get("/admin/customers/{$customerId}")->viewData('page')['props'];

    expect($props['paymentMethods'][0])->toBe(['brand' => 'visa', 'lastFour' => '4242', 'expiry' => '10/27', 'detachedAt' => null])
        ->and(json_encode($props))->not->toContain('pm_titkos_token_9');
});

it('idegen bérlő ügyfele 404, a readonly 403', function () {
    $other = Tenant::create(['slug' => 'det-gamma', 'name' => 'Gamma', 'timezone' => 'Europe/Budapest']);
    $foreign = app(TenantContext::class)->runFor($other->id, fn (): string => app(Customers::class)->create('Idegen')->id, Mode::Test);
    [, , $own] = ($this->payment)();

    $this->withSession(($this->sessionAs)('finance'))->get("/admin/customers/{$own}")->assertOk();
    $this->withSession(($this->sessionAs)('finance'))->get("/admin/customers/{$foreign}")->assertNotFound();
    $this->withSession(($this->sessionAs)('readonly'))->get("/admin/customers/{$own}")->assertForbidden();
});

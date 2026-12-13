<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Payments\Domain\Contracts\MerchantCharges;
use App\Modules\Payments\Domain\Contracts\MerchantOffPlatformCharges;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\MerchantIntentReadback;
use App\Modules\Payments\Domain\Gateway\MerchantIntentState;
use App\Modules\Payments\Domain\MerchantPayment\CheckoutSettlement;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedGateway;

require_once __DIR__.'/../../Support/platform_cards.php';
require_once __DIR__.'/../../Support/merchant_money.php';

uses(RefreshesSchema::class);

/*
 * Connect V6b (HUMAN-QUEUE #169 (b), the owner's mitigation): a card ventPay
 * cloned onto the merchant's account and attached there can ALSO be charged
 * from the merchant's own Dashboard — technically, outside any mandate. When a
 * Connect event names a charge on such a card that no ventPay payment holds,
 * the charge is READ BACK from the provider (4th prohibition: the event is only
 * a trigger) and recorded as an `off_platform_charge` OBSERVATION: no money
 * mirror row, no ledger entry. It is surfaced in the admin (finance, read-only)
 * and announced to the tenant as `merchant.off_platform_charge_detected`
 * (ventPay ids only — no card data, no provider ids).
 */

const OP_SCOPES = 'merchants.read merchants.write merchant_payments.read merchant_payments.write merchant_refunds.write';
const OP_SIGNING = 'ventpay-test-connect-signing-value';

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    Storage::fake('local');
    $this->withoutVite();
    config()->set('ventpay.payments.driver', 'null');
    config()->set('ventpay.family.ventsso_issuer', null);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'op-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'op-beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    $scopes = explode(' ', OP_SCOPES);
    foreach ([$this->beta->id, $this->tenant->id] as $tenantId) {
        $this->context->bind($tenantId, Mode::Test);
        active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => $scopes, 'customer_ref_prefix' => 'vemoa']);
    }
    $this->context->forget();

    $this->null = app(NullGateway::class);
    $this->gateway = new ScriptedGateway($this->null);
    app()->instance(NullGateway::class, $this->gateway);

    $this->merchant = mr_merchant('vemoa:salon_1');
    $this->account = (string) pc_as_tenant(fn () => DB::table('merchant_gateway_accounts')->where('merchant_id', $this->merchant)->value('account_reference'));
    [$this->clone, $this->cloneRef, $this->guest] = op_clone($this->merchant);
});

/**
 * A card ventPay cloned onto the merchant (scope `platform`), as the page flow
 * leaves it.
 *
 * @return array{0: string, 1: string, 2: string} the method id, the provider's reference, the guest's id
 */
function op_clone(string $merchant, string $customerRef = 'vemoa:guest_1', ?string $detachedAt = null): array
{
    $platform = pc_platform_card($customerRef);

    return pc_as_tenant(function () use ($merchant, $customerRef, $platform, $detachedAt) {
        $customer = app(Customers::class)->findByExternalRef($customerRef);
        $now = Carbon::now();
        $tenant = test()->tenant->id;
        $mandate = (string) Str::uuid();
        $id = (string) Str::uuid();
        $ref = 'null_cpm_'.Str::random(10);

        DB::table('merchant_customers')->where('merchant_id', $merchant)->where('customer_id', $customer->id)->exists() || DB::table('merchant_customers')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'livemode' => false, 'merchant_id' => $merchant,
            'customer_id' => $customer->id, 'provider_reference' => 'null_cus_'.Str::random(8), 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('merchant_mandates')->insert([
            'id' => $mandate, 'tenant_id' => $tenant, 'livemode' => false, 'merchant_id' => $merchant, 'customer_id' => $customer->id,
            'text_version' => 'v1', 'text' => 'A szalon terhelheti.', 'purposes' => json_encode(['balance']), 'max_amount_minor' => 50000,
            'currency' => 'HUF', 'accepted_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('merchant_payment_methods')->insert([
            'id' => $id, 'tenant_id' => $tenant, 'livemode' => false, 'merchant_id' => $merchant, 'customer_id' => $customer->id,
            'mandate_id' => $mandate, 'scope' => 'platform', 'type' => 'card', 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030,
            'provider_reference' => $ref, 'cloned_from_payment_method_id' => $platform, 'provider_attached_at' => $now,
            'detached_at' => $detachedAt, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return [$id, $ref, $customer->id];
    });
}

/** The provider's word about a charge: the intent read back, on the merchant's account. */
function op_intent(string $reference, ?string $method, int $amount = 20000, MerchantIntentState $state = MerchantIntentState::Succeeded, bool $livemode = false, ?string $label = null): Closure
{
    return fn (string $account, string $asked) => new MerchantIntentReadback(
        reference: $asked, accountReference: $account, livemode: $livemode, state: $state,
        amount: Money::of($amount, app(Currencies::class)->get('HUF')), chargeReference: 'null_ch_'.$reference, failure: null,
        paymentMethodReference: $method, paymentLabel: $label,
    );
}

function op_observe(string $intent = 'null_pi_dashboard1', bool $live = false): CheckoutSettlement
{
    return pc_as_tenant(fn () => app(MerchantCharges::class)->settleIntent('null', test()->account, $intent, $live));
}

/** @return list<array<string, mixed>> */
function op_events(): array
{
    return pc_as_tenant(fn () => array_map(
        fn (object $row): array => json_decode((string) $row->payload, true),
        DB::table('outbox_events')->where('name', 'merchant.off_platform_charge_detected')->orderBy('sequence')->get()->all(),
    ));
}

it('a ventPay által klónozott kártyán, a ventPay nélkül indított terhelés megfigyelés lesz: visszakérdezve, egy sorral, egy eseménnyel', function () {
    $this->gateway->onMerchantIntentRead = op_intent('dashboard1', $this->cloneRef, 20000);
    $payments = pc_as_tenant(fn () => DB::table('merchant_payments')->count());
    $journal = pc_as_tenant(fn () => DB::table('journal_entries')->count());

    expect(op_observe())->toBe(CheckoutSettlement::Settled);

    $rows = pc_as_tenant(fn () => DB::table('merchant_off_platform_charges')->get());
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->merchant_id)->toBe($this->merchant)
        ->and($rows[0]->merchant_payment_method_id)->toBe($this->clone)
        ->and($rows[0]->customer_id)->toBe($this->guest)
        ->and($rows[0]->amount_minor)->toBe(20000)->and($rows[0]->currency)->toBe('HUF')
        ->and($rows[0]->state)->toBe('succeeded')
        // Megfigyelés, nem pénzmozgás: se tükör-fizetés, se főkönyvi tétel.
        ->and(pc_as_tenant(fn () => DB::table('merchant_payments')->count()))->toBe($payments)
        ->and(pc_as_tenant(fn () => DB::table('journal_entries')->count()))->toBe($journal);

    $events = op_events();
    expect($events)->toHaveCount(1)
        ->and($events[0])->toMatchArray([
            'merchant_off_platform_charge_id' => $rows[0]->id, 'merchant_id' => $this->merchant, 'merchant_payment_method_id' => $this->clone,
            'amount_minor' => 20000, 'currency' => 'HUF', 'state' => 'succeeded',
            'customer_ref' => 'vemoa:guest_1', 'merchant_ref' => 'vemoa:salon_1',
        ])
        ->and(json_encode($events[0]))->not->toContain('null_')->and(json_encode($events[0]))->not->toContain('4242');

    $audit = pc_as_tenant(fn () => DB::table('audit_logs')->where('action', 'merchant_off_platform_charge.observed')->first());
    expect($audit)->not->toBeNull()->and((string) $audit->changes)->not->toContain('null_');
});

it('az esemény mezői a publikált szerződésben vannak, vendégadat és szolgáltatói azonosító nélkül', function () {
    $fields = config('ventpay.webhooks.published_fields')['merchant.off_platform_charge_detected'] ?? null;

    expect($fields)->toBe(['merchant_off_platform_charge_id', 'merchant_id', 'merchant_payment_method_id', 'amount_minor', 'currency', 'state', 'customer_ref', 'merchant_ref'])
        ->and(config('ventpay.webhooks.deliverable'))->toContain('merchant.off_platform_charge_detected');
});

it('ugyanaz a terhelés újra: nincs második sor és második esemény; a későbbi állapot frissíti a sort', function () {
    $this->gateway->onMerchantIntentRead = op_intent('dashboard1', $this->cloneRef, 20000, MerchantIntentState::Processing);
    op_observe();

    $this->gateway->onMerchantIntentRead = op_intent('dashboard1', $this->cloneRef, 20000, MerchantIntentState::Succeeded);
    op_observe();
    op_observe();

    $rows = pc_as_tenant(fn () => DB::table('merchant_off_platform_charges')->get());
    expect($rows)->toHaveCount(1)->and($rows[0]->state)->toBe('succeeded')->and(op_events())->toHaveCount(1);
});

it('a nem klónozott kártyán, vagy ismeretlen kártyán indított terhelés nem megfigyelés — figyelmen kívül', function () {
    $this->gateway->onMerchantIntentRead = op_intent('dashboard1', 'null_pm_somebody_elses');

    expect(op_observe())->toBe(CheckoutSettlement::Unknown)
        ->and(pc_as_tenant(fn () => DB::table('merchant_off_platform_charges')->count()))->toBe(0)->and(op_events())->toBe([]);

    $this->gateway->onMerchantIntentRead = op_intent('dashboard2', null);
    expect(op_observe('null_pi_dashboard2'))->toBe(CheckoutSettlement::Unknown);
});

it('a merchant saját (merchant-scope) kártyáján indított terhelés nem megfigyelés', function () {
    $card = mr_saved_card($this->merchant, 'vemoa:guest_2');
    $ref = pc_as_tenant(fn () => (string) DB::table('merchant_payment_methods')->where('id', $card)->value('provider_reference'));
    $this->gateway->onMerchantIntentRead = op_intent('dashboard1', $ref);

    expect(op_observe())->toBe(CheckoutSettlement::Unknown)->and(op_events())->toBe([]);
});

it('klónozott kártya nélküli merchantnál a szolgáltatót meg sem kérdezzük (a merchant saját forgalma nem terheli a limitet)', function () {
    $other = mr_merchant('vemoa:salon_2');
    $otherAccount = (string) pc_as_tenant(fn () => DB::table('merchant_gateway_accounts')->where('merchant_id', $other)->value('account_reference'));
    $this->gateway->onMerchantIntentRead = fn () => throw new LogicException('Nothing may be read back for a merchant without a clone.');

    $outcome = pc_as_tenant(fn () => app(MerchantCharges::class)->settleIntent('null', $otherAccount, 'null_pi_own_business', false));

    expect($outcome)->toBe(CheckoutSettlement::Unknown);
});

it('a leválasztott klón is megfigyelhető: ha valaki mégis terhelné, az érdemel jelzést', function () {
    [$detached, $ref] = op_clone($this->merchant, 'vemoa:guest_3', detachedAt: now()->toDateTimeString());
    $this->gateway->onMerchantIntentRead = op_intent('dashboard9', $ref, 5000, MerchantIntentState::Failed);

    expect(op_observe('null_pi_dashboard9'))->toBe(CheckoutSettlement::Settled)
        ->and(pc_as_tenant(fn () => DB::table('merchant_off_platform_charges')->where('merchant_payment_method_id', $detached)->value('state')))->toBe('failed');
});

it('a visszakérdezés a tény: más világ vagy más fiók esetén semmi sem íródik, az esemény elbukik', function () {
    $this->gateway->onMerchantIntentRead = op_intent('dashboard1', $this->cloneRef, 20000, MerchantIntentState::Succeeded, livemode: true);

    expect(op_observe())->toBe(CheckoutSettlement::Mismatch)
        ->and(pc_as_tenant(fn () => DB::table('merchant_off_platform_charges')->count()))->toBe(0)->and(op_events())->toBe([]);
});

it('a szolgáltató hallgatása nem eltüntetés: a hiba kijut, az esemény újrapróbálható', function () {
    $this->gateway->onMerchantIntentRead = fn () => throw GatewayCallFailed::unanswered('read a merchant charge');

    expect(fn () => op_observe())->toThrow(GatewayCallFailed::class);
});

it('a ventPay saját terhelése nem megfigyelés — a tárolt azonosítója szerint a miénk', function () {
    $payment = pc_as_tenant(function () {
        $now = now();
        $id = (string) Str::uuid();
        DB::table('merchant_payments')->insert([
            'id' => $id, 'tenant_id' => test()->tenant->id, 'livemode' => false, 'merchant_id' => test()->merchant, 'customer_id' => test()->guest,
            'payment_method_id' => test()->clone, 'purpose' => 'balance', 'status' => 'succeeded', 'currency' => 'HUF', 'amount_minor' => 20000,
            'off_session' => true, 'provider' => 'null', 'account_reference' => test()->account, 'intent_reference' => 'null_pi_ours1',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return $id;
    });
    $this->gateway->onMerchantIntentRead = op_intent('ours1', $this->cloneRef, 20000);

    op_observe('null_pi_ours1');

    expect(pc_as_tenant(fn () => DB::table('merchant_off_platform_charges')->count()))->toBe(0)->and($payment)->not->toBe('');
});

/** @return string a processing off-session payment of ours on the clone, with no intent recorded — the crash between the provider call and its record */
function op_stranded(Carbon $at): string
{
    return pc_as_tenant(function () use ($at) {
        $id = (string) Str::uuid();
        DB::table('merchant_payments')->insert([
            'id' => $id, 'tenant_id' => test()->tenant->id, 'livemode' => false, 'merchant_id' => test()->merchant, 'customer_id' => test()->guest,
            'payment_method_id' => test()->clone, 'purpose' => 'balance', 'status' => 'processing', 'currency' => 'HUF', 'amount_minor' => 20000,
            'off_session' => true, 'provider' => 'null', 'account_reference' => test()->account, 'intent_reference' => null,
            'created_at' => $at, 'updated_at' => $at,
        ]);

        return $id;
    });
}

it('a ventPay saját, még kimenetel nélküli terhelésének szándéka (a címke egy nála lévő, folyamatban lévő fizetést nevez) nem megfigyelés, hanem újrapróbálandó (NotYet)', function () {
    $own = op_stranded(now()->subHours(3));
    $this->gateway->onMerchantIntentRead = op_intent('maybe_ours', $this->cloneRef, 20000, label: $own);

    expect(op_observe('null_pi_maybe_ours'))->toBe(CheckoutSettlement::NotYet)
        ->and(pc_as_tenant(fn () => DB::table('merchant_off_platform_charges')->count()))->toBe(0);
});

it('commit és csatolás/kimenet közti összeomlás után a merchant Dashboard-terhelése (címke nélkül) akkor is megfigyelés, ha a klónon áll egy kimenetel nélküli saját fizetés — a címke csak címke', function () {
    op_stranded(now()->subHours(3));
    $this->gateway->onMerchantIntentRead = op_intent('dashboard1', $this->cloneRef, 20000);

    expect(op_observe())->toBe(CheckoutSettlement::Settled)
        ->and(pc_as_tenant(fn () => DB::table('merchant_off_platform_charges')->count()))->toBe(1);
});

it('a hamisított vagy elavult címke nem mentesít: ismeretlen, a 23 órán túli, nem folyamatban lévő vagy más kártyás fizetést nevező címkére is megfigyelés lesz', function () {
    $old = op_stranded(now()->subHours(30));
    $this->gateway->onMerchantIntentRead = op_intent('forged1', $this->cloneRef, 20000, label: (string) Str::uuid());
    expect(op_observe('null_pi_forged1'))->toBe(CheckoutSettlement::Settled);

    $this->gateway->onMerchantIntentRead = op_intent('forged2', $this->cloneRef, 20000, label: $old);
    expect(op_observe('null_pi_forged2'))->toBe(CheckoutSettlement::Settled)
        ->and(pc_as_tenant(fn () => DB::table('merchant_off_platform_charges')->count()))->toBe(2);
});

it('a bérlők elkülönülnek: a másik bérlő merchantjának megfigyelése nem látszik', function () {
    $this->gateway->onMerchantIntentRead = op_intent('dashboard1', $this->cloneRef);
    op_observe();

    $this->context->bind($this->beta->id, Mode::Test);
    $count = DB::table('merchant_off_platform_charges')->count();
    $this->context->forget();

    expect($count)->toBe(0);
});

it('a Connect webhookon át: payment_intent.succeeded → visszakérdezés a merchant fiókjáról → megfigyelés, feldolgozott esemény', function () {
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.publishable_key', 'pk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.webhook_secret', 'ventpay-test-webhook-signing-value');
    config()->set('ventpay.payments.stripe.connect_webhook_secret', OP_SIGNING);

    $account = 'acct_1OffPlatformAlpha01';
    pc_as_tenant(function () use ($account) {
        DB::table('gateway_accounts')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => test()->tenant->id, 'provider' => 'stripe',
            'external_account_id' => 'acct_platform', 'livemode' => false, 'credential_source' => 'env',
            'display_name' => 'Platform sandbox', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('merchant_gateway_accounts')->where('merchant_id', test()->merchant)->update(['provider' => 'stripe', 'account_reference' => $account]);
        DB::table('gateway_object_owners')->insert([
            'tenant_id' => test()->tenant->id, 'provider' => 'stripe', 'object_kind' => 'connected_account',
            'object_reference' => $account, 'created_at' => now(),
        ]);
        DB::table('merchant_payment_methods')->where('id', test()->clone)->update(['provider_reference' => 'pm_1ClonedAlpha0001']);
    });

    $intent = json_decode((string) file_get_contents(base_path('tests/Fixtures/stripe/connect/payment_intent_succeeded.json')), true)
        + [];
    $intent['id'] = 'pi_3DashboardAlpha0001';
    $intent['payment_method'] = 'pm_1ClonedAlpha0001';
    $intent['amount'] = 2000000;
    $intent['latest_charge'] = 'ch_3DashboardAlpha0001';
    Http::fake(fn (Request $r) => str_contains($r->url(), '/v1/payment_intents/pi_3DashboardAlpha0001') ? Http::response($intent) : null);

    $payload = (string) json_encode([
        'id' => 'evt_'.Str::random(16), 'object' => 'event', 'type' => 'payment_intent.succeeded', 'account' => $account,
        'created' => Carbon::now()->getTimestamp(), 'livemode' => false,
        'data' => ['object' => ['id' => 'pi_3DashboardAlpha0001', 'object' => 'payment_intent', 'amount' => 1, 'payment_method' => 'pm_attacker_claims']],
    ]);
    $t = Carbon::now()->getTimestamp();

    $this->call('POST', '/webhooks/stripe-connect', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, OP_SIGNING),
    ], $payload)->assertOk();

    $id = (string) DB::table('gateway_events')->where('provider', 'stripe-connect')->where('external_event_id', json_decode($payload, true)['id'])->value('id');
    app(GatewayEventProcessor::class)->process($id);

    $row = pc_as_tenant(fn () => DB::table('merchant_off_platform_charges')->first());
    expect((string) DB::table('gateway_event_processing')->where('gateway_event_id', $id)->value('state'))->toBe('processed')
        // A payload állítása (amount 1, másik kártya) semmit nem számít: a visszakérdezett objektum az igaz.
        // A Stripe HUF-ja a szolgáltató-oldali 100-szoros: az adapter térképezi vissza (20000 Ft).
        ->and($row?->amount_minor)->toBe(20000)->and($row?->merchant_payment_method_id)->toBe($this->clone)
        ->and(op_events())->toHaveCount(1);
});

/** Admin ------------------------------------------------------------------------------------ */
function op_session(string $role = 'finance', ?string $tenantId = null): array
{
    return [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $tenantId ?? test()->tenant->id, AdminScope::MODE_SESSION_KEY => 'test',
    ];
}

it('az admin merchant-adatlapja jelzi és listázza a megfigyeléseket — csak olvasható, finance, szolgáltatói azonosító nélkül', function () {
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');
    $this->gateway->onMerchantIntentRead = op_intent('dashboard1', $this->cloneRef, 20000);
    op_observe();

    $props = $this->withSession(op_session())->get("/admin/merchants/{$this->merchant}")->assertOk()->viewData('page')['props'];

    expect($props['offPlatformCharges'])->toHaveCount(1)
        ->and(array_keys($props['offPlatformCharges'][0]))->toEqualCanonicalizing(['id', 'detectedAt', 'amount', 'state', 'cardBrand', 'cardLast4'])
        ->and($props['offPlatformCharges'][0]['cardLast4'])->toBe('4242')
        ->and($props['offPlatformCharges'][0]['state'])->toBe('succeeded')
        ->and($props['offPlatformCount'])->toBe(1)
        ->and(json_encode($props['offPlatformCharges']))->not->toContain('null_');
});

it('megfigyelés nélküli merchantnál az adatlap üres listát és nulla jelzőt ad', function () {
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $props = $this->withSession(op_session())->get("/admin/merchants/{$this->merchant}")->assertOk()->viewData('page')['props'];

    expect($props['offPlatformCharges'])->toBe([])->and($props['offPlatformCount'])->toBe(0);
});

it('az admin-nézetet a support és a readonly nem éri el, másik bérlő merchantja 404, és nincs író útvonal', function () {
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    foreach (['support', 'readonly'] as $role) {
        $this->withSession(op_session($role))->get("/admin/merchants/{$this->merchant}")->assertForbidden();
    }

    $this->withSession(op_session('finance', $this->beta->id))->get("/admin/merchants/{$this->merchant}")->assertNotFound();

    $writes = collect(app('router')->getRoutes()->getRoutes())->filter(
        fn ($route) => str_contains($route->uri(), 'off-platform') && array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) !== [],
    );
    expect($writes)->toHaveCount(0);
});

it('a MerchantOffPlatformCharges olvasása egy lekérdezéssel megy, akárhány megfigyelésnél (nincs N+1)', function () {
    foreach (range(1, 4) as $i) {
        $this->gateway->onMerchantIntentRead = op_intent("d{$i}", $this->cloneRef, 1000 * $i);
        op_observe("null_pi_d{$i}");
    }

    $queries = pc_as_tenant(function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $list = app(MerchantOffPlatformCharges::class)->forMerchant(test()->merchant);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$list, $count];
    });

    expect($queries[0])->toHaveCount(4)->and($queries[1])->toBeLessThanOrEqual(2);
});

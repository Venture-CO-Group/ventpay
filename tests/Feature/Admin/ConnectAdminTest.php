<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Fx\Domain\AppliedRate;
use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\FxConversion;
use App\Modules\Fx\Domain\FxRateTooOld;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedGateway;

require_once __DIR__.'/../../Support/merchant_money.php';

uses(RefreshesSchema::class);

/*
 * Connect V6a (ADR 0012, PLAN „A V6 terve”): a merchantok admin-nézete —
 * lista, adatlap, fizetés-adatlap, CSV — csak olvasható, `finance`
 * szerepkörrel; a merchant-fizetés admin-visszatérítése a meglévő
 * `AuthorizeSensitiveOperation` ajtaján, 100 000 Ft fölött step-uppal.
 *
 * A hetedik tiltás itt is: a szolgáltató neve és azonosítói (`null_pi_…`,
 * `null_cus_…`, `null_pm_…`, a fiók azonosítója) egyik felületen sem
 * jelennek meg, a CSV-ben sem.
 */

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    Storage::fake('local');
    $this->withoutVite();
    config()->set('ventpay.payments.driver', 'null');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'cad-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'cad-beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);
    allow_return_origins($this->tenant->id);
    allow_return_origins($this->beta->id);

    $scopes = explode(' ', MR_SCOPES);
    foreach ([$this->beta->id, $this->tenant->id] as $tenantId) {
        $this->context->bind($tenantId, Mode::Test);
        active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => $scopes, 'customer_ref_prefix' => 'vemoa']);
    }
    $this->context->forget();

    $this->gateway = new ScriptedGateway(app(NullGateway::class));
    app()->instance(NullGateway::class, $this->gateway);

    $this->merchant = mr_merchant('vemoa:salon_1');
    $this->card = mr_saved_card($this->merchant, 'vemoa:guest_1');
    $this->payment = mr_charge($this->merchant, $this->card, 30000);
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->sessionAs = fn (string $role = 'finance', ?string $tenantId = null, string $sub = 'sso-anna', string $mode = 'test'): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity($sub, roles: [$role]),
        AdminScope::SESSION_KEY => $tenantId ?? $this->tenant->id,
        AdminScope::MODE_SESSION_KEY => $mode,
    ];

    $this->limit = fn (string $role, int $perTransaction, ?int $daily = null) => mr_as_tenant(fn () => DB::table('role_limits')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'role' => $role,
        'per_transaction_limit_minor' => $perTransaction, 'daily_limit_minor' => $daily ?? $perTransaction,
        'currency' => 'HUF', 'created_at' => now(), 'updated_at' => now(),
    ]));

    // The /v1 helpers sign in with the development token, which only works
    // WITHOUT a ventSSO issuer; the admin screens need one. Each side sets it.
    $this->v1 = function (callable $call): mixed {
        config()->set('ventpay.family.ventsso_issuer', null);

        try {
            return $call();
        } finally {
            config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');
        }
    };

    $this->adminRefund = fn (string $payment, array $body, string $as = 'finance', ?string $key = null, ?string $tenantId = null) => $this
        ->flushHeaders()
        ->withSession(($this->sessionAs)($as, $tenantId))
        ->withHeaders($key === '' ? [] : ['Idempotency-Key' => $key ?? (string) Str::uuid()])
        ->postJson("/admin/merchant-payments/{$payment}/refund", $body + ['reason_code' => 'customer_request', 'reason' => 'A vendég kérte, ticket 4411.']);

    $this->providerSecrets = function (): array {
        return mr_as_tenant(fn () => array_values(array_filter([
            ...DB::table('merchant_payments')->pluck('intent_reference')->all(),
            ...DB::table('merchant_payments')->pluck('charge_reference')->all(),
            ...DB::table('merchant_payments')->pluck('account_reference')->all(),
            ...DB::table('merchant_customers')->pluck('provider_reference')->all(),
            ...DB::table('merchant_payment_methods')->pluck('provider_reference')->all(),
            ...DB::table('merchant_gateway_accounts')->pluck('account_reference')->all(),
        ])));
    };

    $this->csv = function (string $body): array {
        expect(str_starts_with($body, "\xEF\xBB\xBF"))->toBeTrue();

        return array_map(fn (string $line) => str_getcsv($line, escape: ''), array_values(array_filter(
            preg_split('/\r\n/', substr($body, 3)) ?: [],
            fn (string $l) => $l !== '',
        )));
    };
});

it('V6a: a merchant-lista a finance-é — állapot, képességek, a követelmények darabszáma, rögzített mezők', function () {
    mr_as_tenant(fn () => DB::table('merchants')->where('id', $this->merchant)->update([
        'requirements' => json_encode(['currently_due' => ['business_tax_id', 'representative_identity'], 'past_due' => ['business_address'], 'eventually_due' => [], 'pending_verification' => []]),
    ]));

    $props = $this->withSession(($this->sessionAs)())->get('/admin/merchants')->assertOk()->viewData('page')['props'];
    $row = $props['merchants'][0];

    expect($props['merchants'])->toHaveCount(1)
        ->and(array_keys($row))->toEqualCanonicalizing(['id', 'externalRef', 'displayName', 'status', 'chargesEnabled', 'payoutsEnabled', 'currentlyDue', 'pastDue', 'eventuallyDue', 'pendingVerification', 'createdAt'])
        ->and($row['id'])->toBe($this->merchant)
        ->and($row['status'])->toBe('active')
        ->and($row['chargesEnabled'])->toBeTrue()
        ->and($row['currentlyDue'])->toBe(2)
        ->and($row['pastDue'])->toBe(1);
});

it('V6a: a merchant-képernyők a support és a readonly elől zárva', function (string $role) {
    $this->withSession(($this->sessionAs)($role))->get('/admin/merchants')->assertForbidden();
    $this->withSession(($this->sessionAs)($role))->get("/admin/merchants/{$this->merchant}")->assertForbidden();
    $this->withSession(($this->sessionAs)($role))->get("/admin/merchant-payments/{$this->payment}")->assertForbidden();
})->with(['support', 'readonly']);

it('V6a: az állapotszűrő a merchant állapotára szűr, ismeretlen érték 422', function () {
    $restricted = ($this->v1)(fn () => mr_merchant('vemoa:salon_2'));
    mr_as_tenant(fn () => DB::table('merchants')->where('id', $restricted)->update(['status' => 'restricted']));

    $rows = $this->withSession(($this->sessionAs)())->get('/admin/merchants?state=restricted')->assertOk()->viewData('page')['props']['merchants'];

    expect(array_column($rows, 'id'))->toBe([$restricted]);
    $this->withSession(($this->sessionAs)())->get('/admin/merchants?state=nincs')->assertStatus(422);
});

it('V6a: másik bérlő merchantja és fizetése nem látszik, az adatlapja 404', function () {
    $foreign = ($this->v1)(fn () => mr_merchant('vemoa:salon_b', tenant: $this->beta->id));

    $rows = $this->withSession(($this->sessionAs)())->get('/admin/merchants')->viewData('page')['props']['merchants'];

    expect(array_column($rows, 'id'))->not->toContain($foreign);
    $this->withSession(($this->sessionAs)())->get("/admin/merchants/{$foreign}")->assertNotFound();
});

it('V6a: a livemode-szűrő az admin világválasztója — az éles világ nézetében a teszt-merchant nem látszik', function () {
    $rows = $this->withSession(($this->sessionAs)(mode: 'live'))->get('/admin/merchants')->assertOk()->viewData('page')['props']['merchants'];

    expect($rows)->toBe([]);
    $this->withSession(($this->sessionAs)(mode: 'live'))->get("/admin/merchants/{$this->merchant}")->assertNotFound();
    $this->withSession(($this->sessionAs)(mode: 'live'))->get("/admin/merchant-payments/{$this->payment}")->assertNotFound();
});

it('V6a: a merchant-adatlap a követelménykódokat és a merchant fizetéseit mutatja', function () {
    mr_as_tenant(fn () => DB::table('merchants')->where('id', $this->merchant)->update([
        'requirements' => json_encode(['currently_due' => ['business_tax_id'], 'past_due' => [], 'eventually_due' => ['representative_identity'], 'pending_verification' => []]),
        'disabled_reason' => 'requirements_overdue',
    ]));

    $props = $this->withSession(($this->sessionAs)())->get("/admin/merchants/{$this->merchant}")->assertOk()->viewData('page')['props'];

    expect($props['merchant']['requirements']['currentlyDue'])->toBe(['business_tax_id'])
        ->and($props['merchant']['requirements']['eventuallyDue'])->toBe(['representative_identity'])
        ->and($props['merchant']['disabledReason'])->toBe('requirements_overdue')
        ->and(array_column($props['payments'], 'id'))->toBe([$this->payment])
        ->and($props['payments'][0]['status'])->toBe('succeeded')
        ->and($props['payments'][0]['amountMinor'])->toBe(30000);
});

it('V6a: a merchant-fizetés adatlapja: összeg formázva, kártya márka + utolsó négy, visszatérítések — szolgáltatói azonosító sehol', function () {
    ($this->v1)(fn () => mr_refund($this->payment, ['amount' => ['amount_minor' => 5000, 'currency' => 'HUF']])->assertCreated());

    $response = $this->withSession(($this->sessionAs)())->get("/admin/merchant-payments/{$this->payment}")->assertOk();
    $props = $response->viewData('page')['props'];

    expect($props['payment']['amountMinor'])->toBe(30000)
        ->and($props['payment']['amount'])->toBeString()
        ->and($props['payment']['card'])->toBe(['brand' => 'visa', 'last4' => '4242'])
        ->and($props['refunds'])->toHaveCount(1)
        ->and($props['refunds'][0]['amountMinor'])->toBe(5000);

    $json = json_encode($props);
    expect(strtolower((string) $json))->not->toContain('stripe');
    foreach (($this->providerSecrets)() as $secret) {
        expect($json)->not->toContain((string) $secret);
    }
});

it('V6a: CSV — merchantok és merchant-fizetések, pénz két oszlopban, szolgáltatói azonosító és vendégnév nélkül, auditált kérés', function () {
    $merchants = $this->withSession(($this->sessionAs)())->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/admin/merchants/export')->assertOk()->json('download');
    $payments = $this->withSession(($this->sessionAs)())->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/admin/merchant-payments/export')->assertOk()->json('download');

    $m = ($this->csv)($this->withSession(($this->sessionAs)())->get($merchants)->assertOk()->streamedContent());
    $p = ($this->csv)($this->withSession(($this->sessionAs)())->get($payments)->assertOk()->streamedContent());

    expect($m[0])->toBe(['id', 'external_ref', 'display_name', 'status', 'charges_enabled', 'payouts_enabled', 'currently_due', 'past_due', 'eventually_due', 'pending_verification', 'disabled_reason', 'country', 'currency', 'created_at'])
        ->and($m[1][0])->toBe($this->merchant)
        ->and($p[0])->toBe(['id', 'merchant_id', 'customer_id', 'purpose', 'status', 'amount', 'amount_minor', 'currency', 'amount_refunded_minor', 'platform_fee_minor', 'off_session', 'disputed', 'failure_code', 'created_at', 'succeeded_at'])
        ->and($p[1][0])->toBe($this->payment)
        ->and($p[1][6])->toBe('30000');

    $all = json_encode([$m, $p]);
    foreach (($this->providerSecrets)() as $secret) {
        expect($all)->not->toContain((string) $secret);
    }
    expect($all)->not->toContain('vemoa:guest_1')
        ->and(strtolower((string) $all))->not->toContain('stripe');

    expect(mr_as_tenant(fn () => DB::table('audit_logs')->where('action', 'admin_export.requested')->pluck('changes'))->map(fn ($c) => json_decode((string) $c, true)['list'])->all())
        ->toEqualCanonicalizing(['merchants', 'merchant_payments']);
});

it('V6a: a CSV a support elől zárva, kulcs nélkül 400', function () {
    $this->withSession(($this->sessionAs)('support'))->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/admin/merchants/export')->assertForbidden();
    $this->flushHeaders()->withSession(($this->sessionAs)())->postJson('/admin/merchant-payments/export')->assertStatus(400);
});

it('V6a: admin-visszatérítés a limiten belül — a V4b útján (a sor kulcsa a szolgáltatónál), indoklás hivatkozással, auditálva', function () {
    ($this->limit)('finance', 100_000);

    ($this->adminRefund)($this->payment, ['amount' => '10000'])->assertOk()->assertJsonPath('refunded', true);

    $refund = mr_as_tenant(fn () => DB::table('merchant_refunds')->first());
    expect((int) $refund->amount_minor)->toBe(10000)
        ->and($refund->reason)->toBe('customer_request')
        ->and($refund->origin)->toBe('api')
        ->and($refund->request_key)->not->toBeNull();

    $audit = mr_as_tenant(fn () => DB::table('audit_logs')->where('action', 'admin.merchant_refund.performed')->first());
    $changes = json_decode((string) $audit->changes, true);

    expect($audit->actor_type)->toBe('member')
        ->and($audit->resource_id)->toBe($this->payment)
        ->and($changes)->not->toHaveKey('reason')
        ->and(mr_as_tenant(fn () => app(Reasons::class)->find($changes['reason_ref'])))->toBe('A vendég kérte, ticket 4411.')
        ->and($changes['amount_minor'])->toBe(10000)
        ->and($changes['refund_id'])->toBe($refund->id);
});

it('V6a: ugyanazzal az Idempotency-Key-jel megismételt admin-visszatérítés egyetlen visszatérítés', function () {
    ($this->limit)('finance', 100_000);
    $key = (string) Str::uuid();

    ($this->adminRefund)($this->payment, ['amount' => '10000'], key: $key)->assertOk();
    ($this->adminRefund)($this->payment, ['amount' => '10000'], key: $key)->assertOk();

    expect(mr_as_tenant(fn () => DB::table('merchant_refunds')->count()))->toBe(1);
});

it('V6a: STEP-UP 100 000 Ft fölött — 403 step_up_required, nincs visszatérítés; pontosan a küszögnél nincs step-up', function () {
    ($this->limit)('finance', 1_000_000);
    mr_as_tenant(fn () => DB::table('merchant_mandates')->update(['max_amount_minor' => 500000]));
    [$big, $bigger] = ($this->v1)(fn () => [
        mr_charge($this->merchant, $this->card, 100000, customerRef: 'vemoa:guest_1'),
        mr_charge($this->merchant, $this->card, 150000, customerRef: 'vemoa:guest_1'),
    ]);

    ($this->adminRefund)($bigger, ['amount' => '100001'])
        ->assertForbidden()
        ->assertJsonPath('type', 'https://ventpay.app/problems/step_up_required');

    expect(mr_as_tenant(fn () => DB::table('merchant_refunds')->count()))->toBe(0);

    ($this->adminRefund)($big, ['amount' => '100000'])->assertOk();

    expect(mr_as_tenant(fn () => DB::table('merchant_refunds')->count()))->toBe(1);
});

it('V6a: a visszatéríthetőnél többet nem — 422 refund_too_large, a limit és a step-up előtt', function () {
    ($this->limit)('finance', 100_000);

    ($this->adminRefund)($this->payment, ['amount' => '30001'])
        ->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/refund_too_large');

    expect(mr_as_tenant(fn () => DB::table('merchant_refunds')->count()))->toBe(0);
});

it('V6a: másik bérlő merchant-fizetése 404, a support/readonly 403, kulcs és indoklás nélkül nincs írás', function () {
    ($this->limit)('finance', 100_000);

    ($this->adminRefund)($this->payment, ['amount' => '1000'], tenantId: $this->beta->id)->assertNotFound();
    ($this->adminRefund)($this->payment, ['amount' => '1000'], 'support')->assertForbidden();
    ($this->adminRefund)($this->payment, ['amount' => '1000'], key: '')->assertStatus(400);
    ($this->adminRefund)($this->payment, ['amount' => '1000', 'reason' => 'rövid'])->assertStatus(422);
    ($this->adminRefund)($this->payment, ['amount' => '1000', 'reason_code' => 'requested_by_customer'])->assertStatus(422);

    expect(mr_as_tenant(fn () => DB::table('merchant_refunds')->count()))->toBe(0);
});

it('V6a: az éles világban CONNECT_LIVE nélkül 409 — a step-up és a Domain előtt', function () {
    ($this->limit)('finance', 100_000);
    // The live world is writable at all only with PAYMENTS_LIVE (ADR 0004 §10);
    // CONNECT_LIVE stays off — the case the 409 is for.
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.live.connect', false);

    $this->withSession(($this->sessionAs)(mode: 'live'))->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/admin/merchant-payments/{$this->payment}/refund", ['amount' => '1000', 'reason_code' => 'customer_request', 'reason' => 'A vendég kérte, ticket 4411.'])
        ->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/connect_not_live');

    expect(mr_as_tenant(fn () => DB::table('merchant_refunds')->count()))->toBe(0);
});

it('V6a review: EUR-fizetésnél az MNB-átváltás dönt — 300 EUR = 120 000 Ft fölött step-up; árfolyam nélkül fail-closed', function () {
    ($this->limit)('finance', 1_000_000);
    // 30000 minor in EUR = 300.00 EUR.
    mr_as_tenant(fn () => DB::table('merchant_payments')->where('id', $this->payment)->update(['currency' => 'EUR']));

    app()->instance(Fx::class, new class implements Fx
    {
        public function convert(Money $amount, Currency $into, string $onDate): FxConversion
        {
            // 1 EUR = 400 HUF.
            return new FxConversion(Money::of($amount->amountMinor * 4, $into), $onDate, [new AppliedRate('rate-1', 'EUR', '400', 1, $onDate)]);
        }
    });

    ($this->adminRefund)($this->payment, ['amount' => '300.00'])
        ->assertForbidden()->assertJsonPath('type', 'https://ventpay.app/problems/step_up_required');

    app()->instance(Fx::class, new class implements Fx
    {
        public function convert(Money $amount, Currency $into, string $onDate): FxConversion
        {
            throw FxRateTooOld::for('EUR', '2026-01-01', $onDate, 5);
        }
    });

    ($this->adminRefund)($this->payment, ['amount' => '1.00'])
        ->assertForbidden()->assertJsonPath('type', 'https://ventpay.app/problems/fx_rate_unavailable');

    expect(mr_as_tenant(fn () => DB::table('merchant_refunds')->count()))->toBe(0);
});

it('V6a review: ugyanaz az Idempotency-Key más összeggel — elutasítva, nincs második visszatérítés', function () {
    ($this->limit)('finance', 100_000);
    $key = (string) Str::uuid();

    ($this->adminRefund)($this->payment, ['amount' => '1000'], key: $key)->assertOk();
    $second = ($this->adminRefund)($this->payment, ['amount' => '2000'], key: $key);

    expect($second->status())->toBeIn([409, 422])
        ->and(mr_as_tenant(fn () => DB::table('merchant_refunds')->count()))->toBe(1)
        ->and((int) mr_as_tenant(fn () => DB::table('merchant_refunds')->value('amount_minor')))->toBe(1000);
});

it('V6a review: CONNECT_LIVE=true mellett a másik világ fizetése 404 — a világválasztó határ', function () {
    ($this->limit)('finance', 100_000);
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.live.connect', true);

    $this->flushHeaders()->withSession(($this->sessionAs)(mode: 'live'))->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/admin/merchant-payments/{$this->payment}/refund", ['amount' => '1000', 'reason_code' => 'customer_request', 'reason' => 'A vendég kérte, ticket 4411.'])
        ->assertNotFound();

    expect(mr_as_tenant(fn () => DB::table('merchant_refunds')->count()))->toBe(0);
});

it('V6a review: az oldalfiókok — merchant és merchant-fizetés mezői, szolgáltatói azonosító nélkül', function () {
    $merchant = $this->withSession(($this->sessionAs)())->get("/admin/merchants?open={$this->merchant}")->assertOk()->viewData('page')['props']['drawer'];
    $payment = $this->withSession(($this->sessionAs)())->get("/admin/merchant-payments?open={$this->payment}")->assertOk()->viewData('page')['props']['drawer'];

    $fields = fn (array $d): array => array_column($d['fields'], 'value', 'key');

    expect($merchant['kind'])->toBe('merchants')
        ->and($fields($merchant)['status'])->toBe('active')
        ->and($fields($merchant)['chargesEnabled'])->toBeTrue()
        ->and($merchant['timeline'][0]['kind'])->toBe('merchant.created')
        ->and($payment['kind'])->toBe('merchant_payments')
        ->and($fields($payment)['status'])->toBe('succeeded')
        ->and($fields($payment)['offSession'])->toBeTrue()
        ->and(array_column($payment['timeline'], 'kind'))->toContain('merchant_payment.created');

    $json = json_encode([$merchant, $payment]);
    expect(strtolower((string) $json))->not->toContain('stripe');
    foreach (($this->providerSecrets)() as $secret) {
        expect($json)->not->toContain((string) $secret);
    }

    // Another tenant's id is "not here", like a made-up one.
    $foreign = ($this->v1)(fn () => mr_merchant('vemoa:salon_x', tenant: $this->beta->id));
    expect($this->withSession(($this->sessionAs)())->get("/admin/merchants?open={$foreign}")->viewData('page')['props']['drawer'])->toBeNull();
});

it('V6a review: a merchant-fizetések listája — sorok, bérlő-elszigetelés', function () {
    [$foreignPayment] = ($this->v1)(function () {
        $m = mr_merchant('vemoa:salon_b', tenant: $this->beta->id);
        $card = mr_saved_card($m, 'vemoa:guest_b', $this->beta->id);

        return [mr_charge($m, $card, 12000, customerRef: 'vemoa:guest_b', tenant: $this->beta->id)];
    });

    $rows = $this->withSession(($this->sessionAs)())->get('/admin/merchant-payments')->assertOk()->viewData('page')['props']['payments'];

    expect(array_column($rows, 'id'))->toBe([$this->payment])
        ->and($rows[0]['amountMinor'])->toBe(30000)
        ->and($rows[0]['status'])->toBe('succeeded')
        ->and($rows[0]['merchantId'])->toBe($this->merchant)
        ->and(array_column($rows, 'id'))->not->toContain($foreignPayment);

    $beta = $this->withSession(($this->sessionAs)(tenantId: $this->beta->id))->get('/admin/merchant-payments')->viewData('page')['props']['payments'];
    expect(array_column($beta, 'id'))->toBe([$foreignPayment]);
});

it('V6a review: az adatlap visszatérítés-ajánlata az éles világban CONNECT_LIVE nélkül null — ugyanaz a feltétel, mint az íráson', function () {
    // The test payment, copied into the live world (merchant and payment rows
    // under new ids), so the live world has a payment to look at.
    [$merchant, $payment, $customer] = mr_as_tenant(fn () => [
        (array) DB::table('merchants')->where('id', $this->merchant)->first(),
        $p = (array) DB::table('merchant_payments')->where('id', $this->payment)->first(),
        (array) DB::table('customers')->where('id', $p['customer_id'])->first(),
    ]);
    $live = app(TenantContext::class)->runFor($this->tenant->id, function () use ($merchant, $payment, $customer): string {
        $customer['id'] = (string) Str::uuid();
        $customer['livemode'] = true;
        DB::table('customers')->insert($customer);
        $merchant['id'] = (string) Str::uuid();
        $merchant['livemode'] = true;
        DB::table('merchants')->insert($merchant);
        $payment['id'] = (string) Str::uuid();
        $payment['livemode'] = true;
        $payment['merchant_id'] = $merchant['id'];
        $payment['customer_id'] = $customer['id'];
        $payment['payment_method_id'] = null;
        $payment['request_key'] = null;
        DB::table('merchant_payments')->insert($payment);

        return $payment['id'];
    }, Mode::Live);

    $hint = fn () => $this->withSession(($this->sessionAs)(mode: 'live'))->get("/admin/merchant-payments/{$live}")->assertOk()->viewData('page')['props']['refund'];

    config()->set('ventpay.live.connect', false);
    expect($hint())->toBeNull();

    config()->set('ventpay.live.connect', true);
    expect($hint())->not->toBeNull();

    // The test world is untouched by the switch.
    config()->set('ventpay.live.connect', false);
    expect($this->withSession(($this->sessionAs)())->get("/admin/merchant-payments/{$this->payment}")->viewData('page')['props']['refund'])->not->toBeNull();
});

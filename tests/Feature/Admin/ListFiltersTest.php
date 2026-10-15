<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * A lista-képernyők URL-ben tartott szűrői (UI v2 U5): az URL a bemenet —
 * validált, bérlő- és módkötött, kurzoros lapozással.
 */
beforeEach(function () {
    Queue::fake();
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'flt-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role = 'finance'): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];

    $this->customer = function (string $name, string $email, ?Carbon $at = null): string {
        $id = (string) Str::uuid();
        $at ??= now();
        DB::table('customers')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'external_ref' => 'c-'.Str::random(8),
            'name' => $name, 'email' => $email, 'created_at' => $at, 'updated_at' => $at,
        ]);

        return $id;
    };

    $this->payment = function (string $state, string $currency = 'HUF', ?Carbon $at = null): string {
        $documentId = $this->createBillingDocument($this->tenant->id, $currency);
        $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
        $id = (string) Str::uuid();
        $at ??= now();
        DB::table('payments')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId, 'customer_id' => $customerId,
            'state' => $state, 'amount_minor' => 1_000, 'currency' => $currency,
            'created_at' => $at, 'updated_at' => $at,
        ]);

        return $id;
    };
});

it('az ügyfelek szövegre és létrehozási napra szűrhetők, a nap vége még benne van', function () {
    ($this->customer)('Kovács Béla', 'bela@example.test', Carbon::parse('2026-10-01 23:30:00', 'UTC'));
    ($this->customer)('Nagy Anna', 'anna@example.test', Carbon::parse('2026-10-05 08:00:00', 'UTC'));

    $names = fn (string $qs) => array_column(
        $this->withSession(($this->sessionAs)('support'))->get("/admin/customers{$qs}")->assertOk()->viewData('page')['props']['customers'],
        'name',
    );

    expect($names('?q=anna'))->toBe(['Nagy Anna'])
        ->and($names('?q=EXAMPLE.test'))->toHaveCount(2)
        // A `to` NAP vége benne van: az 1-jén 23:30-kor létrehozott ügyfél látszik.
        ->and($names('?to=2026-10-01'))->toBe(['Kovács Béla'])
        ->and($names('?from=2026-10-02'))->toBe(['Nagy Anna'])
        ->and($names('?q=anna&from=2026-10-06'))->toBe([]);
});

it('a keresőszöveg joker-karakterei nem joker-ként működnek', function () {
    ($this->customer)('Kovács Béla', 'bela@example.test');
    ($this->customer)('100% Kft.', 'szazalek@example.test');

    $rows = $this->withSession(($this->sessionAs)('support'))->get('/admin/customers?q=%25')->assertOk()->viewData('page')['props']['customers'];

    expect(array_column($rows, 'name'))->toBe(['100% Kft.']);
});

it('a fizetések állapotra, pénznemre és napra szűrhetők, együtt is', function () {
    ($this->payment)('succeeded', 'HUF', Carbon::parse('2026-10-01 10:00:00', 'UTC'));
    ($this->payment)('failed', 'EUR', Carbon::parse('2026-10-02 10:00:00', 'UTC'));
    ($this->payment)('failed', 'HUF', Carbon::parse('2026-10-03 10:00:00', 'UTC'));

    $count = fn (string $qs): int => count(
        $this->withSession(($this->sessionAs)())->get("/admin/payments{$qs}")->assertOk()->viewData('page')['props']['payments'],
    );

    expect($count('?state=failed'))->toBe(2)
        ->and($count('?currency=EUR'))->toBe(1)
        ->and($count('?state=failed&currency=HUF'))->toBe(1)
        ->and($count('?from=2026-10-02&to=2026-10-02'))->toBe(1)
        ->and($count(''))->toBe(3);
});

it('a szűrők az oldal propjaiban visszajönnek, normalizálva — az aktív szűrő az URL-é', function () {
    $props = $this->withSession(($this->sessionAs)())->get('/admin/payments?currency=HUF&state=failed&x=1')
        ->assertOk()->viewData('page')['props'];

    // Fix sorrend (state, currency, …), idegen kulcs nélkül.
    expect(array_keys((array) $props['filters']))->toBe(['state', 'currency'])
        ->and($props['state'])->toBe('failed');
});

it('érvénytelen szűrő a sima listára irányít, hibával — nem mutat többet, mint kértek', function (string $uri, string $key) {
    $this->withSession(($this->sessionAs)('finance'))
        ->get($uri)
        ->assertRedirect(strtok($uri, '?'))
        ->assertSessionHasErrors($key);
})->with([
    'ismeretlen állapot' => ['/admin/payments?state=nincs', 'state'],
    'rossz pénznem' => ['/admin/payments?currency=huf', 'currency'],
    'rossz dátum' => ['/admin/payments?from=2026-13-40', 'from'],
    'fordított tartomány' => ['/admin/payments?from=2026-10-05&to=2026-10-01', 'to'],
    'túl hosszú keresés' => ['/admin/tokens?q='.'a-b-c-d-e-f-g-h-i-j-k-l-m-n-o-p-q-r-s-t-u-v-w-x-y-z-a-b-c-d-e-f-g-h-i-j-k-l-m-n-o-p-q-r-s-t-u-v-w-x-y-z', 'q'],
    'rossz nyitott azonosító' => ['/admin/payments?open=nem-uuid', 'open'],
    'rossz low érték' => ['/admin/tokens?low=talan', 'low'],
]);

it('a listához nem tartozó szűrőkulcs nem hiba és nem hat (a fizetéseknek nincs q-ja)', function () {
    ($this->payment)('succeeded');
    ($this->payment)('failed');

    $rows = $this->withSession(($this->sessionAs)())->get('/admin/payments?q=semmi')->assertOk()->viewData('page')['props']['payments'];

    expect($rows)->toHaveCount(2);
});

it('a szűrt lista KURZOROSAN lapoz, és a szűrő a következő oldalon is érvényes', function () {
    foreach (range(0, 2) as $i) {
        ($this->payment)('failed', 'HUF', now()->subMinutes(10 - $i));
    }
    ($this->payment)('succeeded', 'HUF', now()->subMinutes(20));

    $first = $this->withSession(($this->sessionAs)())->get('/admin/payments?state=failed&limit=2')->viewData('page')['props'];
    expect($first['payments'])->toHaveCount(2)->and($first['nextCursor'])->not->toBeNull();

    $second = $this->withSession(($this->sessionAs)())
        ->get('/admin/payments?'.http_build_query(['state' => 'failed', 'limit' => 2, 'cursor' => $first['nextCursor']]))
        ->viewData('page')['props'];

    expect($second['payments'])->toHaveCount(1)->and($second['nextCursor'])->toBeNull()
        ->and(array_unique(array_column($second['payments'], 'state')))->toBe(['failed']);
});

it('a szűrt lista CSAK a bérlő és a világ sorait adja', function () {
    ($this->payment)('failed');

    $other = Tenant::create(['slug' => 'flt-beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->runFor($other->id, function () use ($other) {
        $doc = $this->createBillingDocument($other->id, 'HUF');
        $cust = (string) DB::table('billing_documents')->where('id', $doc)->value('customer_id');
        DB::table('payments')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $other->id, 'billing_document_id' => $doc, 'customer_id' => $cust,
            'state' => 'failed', 'amount_minor' => 5, 'currency' => 'HUF', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }, Mode::Test);

    $rows = $this->withSession(($this->sessionAs)())->get('/admin/payments?state=failed')->viewData('page')['props']['payments'];

    expect($rows)->toHaveCount(1);

    // A másik világ (live) üres, bármilyen szűrővel.
    $live = $this->withSession(($this->sessionAs)() + [AdminScope::MODE_SESSION_KEY => 'live'])
        ->get('/admin/payments?state=failed')->viewData('page')['props']['payments'];

    expect($live)->toBe([]);
});

it('a szerepkör a szűrt listán is a listáé: a readonly nem szűrhet ügyfeleket, a support nem lát fizetést', function () {
    $this->withSession(($this->sessionAs)('readonly'))->get('/admin/customers?q=a')->assertForbidden();
    $this->withSession(($this->sessionAs)('support'))->get('/admin/payments?state=failed')->assertForbidden();
});

it('a token-pénztárcák alacsony egyenlegre szűrhetők, ugyanazzal a szabállyal, mint a lista jelzése', function () {
    $wallets = app(TokenWallets::class);
    $low = $wallets->open(app(Customers::class)->create('Alacsony Kft.')->id, 'ai-tokens');
    $wallets->purchase($low->id, 100, 'p-low', now()->addMonth());
    $ok = $wallets->open(app(Customers::class)->create('Rendben Kft.')->id, 'ai-tokens');
    $wallets->purchase($ok->id, 900, 'p-ok', now()->addMonth());
    DB::table('token_wallets')->where('id', $low->id)->update(['low_balance_threshold' => 100]);
    DB::table('token_wallets')->where('id', $ok->id)->update(['low_balance_threshold' => 100]);

    $rows = $this->withSession(($this->sessionAs)())->get('/admin/tokens?low=1')->assertOk()->viewData('page')['props']['wallets'];

    expect(array_column($rows, 'id'))->toBe([$low->id])->and($rows[0]['lowBalance'])->toBeTrue();
});

it('a lista-kontraktusok szűrő nélkül ugyanazt adják, mint addig', function () {
    ($this->customer)('Kovács Béla', 'bela@example.test');

    $page = app(TenantContext::class)->runFor($this->tenant->id, fn () => app(CustomerBrowse::class)->page(), Mode::Test);

    expect($page->customers)->toHaveCount(1);
});

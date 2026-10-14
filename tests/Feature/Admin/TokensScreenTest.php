<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Metering\Domain\Contracts\TokenBrowse;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A token-képernyő (specifikáció 20.1, 9): pénztárcák és tranzakciók.
 *
 * `finance` szerepkör: a token-egyenleg a 2300-as kötelezettség. A tokenek
 * EGYSÉGEK, nem pénz — egész számként mennek ki.
 *
 * A CSOMAGOK nincsenek itt: token-csomag entitás nem létezik, a vásárlás egy
 * tranzakció. A fogyasztó alkalmazás szövegei (`reference`,
 * `consumption_key`) nem mennek ki — harmadik fél szövege, amibe a jelentők
 * felhasználóneveket és címeket írnak.
 */
beforeEach(function () {
    Queue::fake();
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'tok-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];
    $this->session = ($this->sessionAs)('finance');

    // A wallet through the REAL write path: purchases, a consumption that
    // takes from the oldest lot first (FIFO).
    $this->wallet = function (string $name = 'Béta Kft.'): string {
        $customer = app(Customers::class)->create($name);
        $wallets = app(TokenWallets::class);
        $wallet = $wallets->open($customer->id, 'ai-tokens');
        $wallets->purchase($wallet->id, 1_000, 'user:kovacs.janos@example.test', now()->addMonth());
        $wallets->purchase($wallet->id, 500, 'batch-2', now()->addMonths(2));
        // Consumption keys are unique per tenant; one per wallet here.
        $wallets->consume($wallet->id, 300, 'ventsign:envelope_kovacs_janos_'.$wallet->id);

        return $wallet->id;
    };
});

it('a lista a pénztárcákat mutatja: ügyfél, termék, egyenleg', function () {
    $id = ($this->wallet)();

    $row = $this->withSession($this->session)->get('/admin/tokens')->assertOk()->viewData('page')['props']['wallets'][0];

    expect($row)->toMatchArray(['id' => $id, 'customerName' => 'Béta Kft.', 'productKey' => 'ai-tokens', 'balance' => 1_200])
        ->and(array_keys($row))->toEqualCanonicalizing([
            'id', 'customerId', 'customerName', 'productKey', 'balance', 'overdraftLimit', 'lowBalanceThreshold', 'lowBalance',
        ]);
});

it('a részletnézet a tranzakciókat és a NYITOTT tételeket mutatja, FIFO szerint', function () {
    $id = ($this->wallet)();

    $props = $this->withSession($this->session)->get("/admin/tokens/{$id}")->assertOk()->viewData('page')['props'];

    // Newest first: a wallet can hold hundreds of thousands of movements, and
    // the page shows the latest, with the rest behind a link.
    expect(array_column($props['transactions'], 'kind'))->toBe(['consumption', 'purchase', 'purchase'])
        ->and(array_column($props['transactions'], 'amount'))->toBe([-300, 500, 1_000])
        // The invariant: open lots add up to the balance whenever it is not
        // negative. It holds by construction today and breaks the first writer
        // that moves a balance without a lot.
        ->and(array_sum(array_column($props['lots'], 'remaining')))->toBe(max($props['wallet']['balance'], 0))
        // The consumption took from the OLDEST lot: 700 left of the first,
        // all 500 of the second.
        ->and(array_column($props['lots'], 'remaining'))->toBe([700, 500])
        ->and($props['lots'][0]['expiresAt'])->not->toBeNull();
});

it('a fogyasztó alkalmazás szövegei NEM mennek ki', function () {
    $id = ($this->wallet)();

    $raw = json_encode($this->withSession($this->session)->get("/admin/tokens/{$id}")->viewData('page')['props'], JSON_THROW_ON_ERROR);

    expect($raw)->not->toContain('kovacs')->not->toContain('envelope')->not->toContain('batch-2')
        ->not->toContain('consumptionKey')->not->toContain('reference');
});

it('a readonly és a support NEM látja — a finance igen', function () {
    $id = ($this->wallet)();

    foreach (['readonly', 'support'] as $role) {
        $this->withSession(($this->sessionAs)($role))->get('/admin/tokens')->assertForbidden();
        $this->withSession(($this->sessionAs)($role))->get("/admin/tokens/{$id}")->assertForbidden();
    }

    $this->withSession($this->session)->get("/admin/tokens/{$id}")->assertOk();
});

it('idegen, nem létező és értelmetlen azonosító 404 — pozitív kontrollal', function (string $bad) {
    $own = ($this->wallet)();

    $this->withSession($this->session)->get("/admin/tokens/{$own}")->assertOk();
    $this->withSession($this->session)->get('/admin/tokens/'.rawurlencode($bad))->assertNotFound();
})->with(['nem létező' => '0192f4a0-0000-7000-8000-000000000099', 'nem uuid' => 'x', 'sortörés' => "a\nb"]);

it('idegen bérlő pénztárcája 404 és nem látszik a listán', function () {
    $other = Tenant::create(['slug' => 'tok-beta', 'name' => 'Béta', 'timezone' => 'Europe/Budapest']);
    $foreign = app(TenantContext::class)->runFor($other->id, fn () => ($this->wallet)('Idegen Kft.'), Mode::Test);
    $own = ($this->wallet)();

    $this->withSession($this->session)->get("/admin/tokens/{$own}")->assertOk();
    $this->withSession($this->session)->get("/admin/tokens/{$foreign}")->assertNotFound();
    expect(array_column($this->withSession($this->session)->get('/admin/tokens')->viewData('page')['props']['wallets'], 'id'))->toBe([$own]);
});

it('a pénztárca-lista lapoz, átfedés nélkül', function () {
    foreach (range(1, 3) as $i) {
        ($this->wallet)("Ügyfél {$i}");
    }

    $first = $this->withSession($this->session)->get('/admin/tokens?limit=2')->viewData('page')['props'];
    $second = $this->withSession($this->session)->get('/admin/tokens?limit=2&cursor='.$first['nextCursor'])->viewData('page')['props'];

    $a = array_column($first['wallets'], 'id');
    $b = array_column($second['wallets'], 'id');

    expect($a)->toHaveCount(2)->and($b)->toHaveCount(1)->and(array_intersect($a, $b))->toBe([]);
});

it('a kontraktus KÖTETLEN bérlő mellett semmit nem ad vissza', function () {
    ($this->wallet)();
    app(TenantContext::class)->forget();

    expect(app(TokenBrowse::class)->page()->wallets)->toBe([]);
});

it('egy KIÜRÜLT vásárlás nem szerepel a nyitott tételek között', function () {
    $id = ($this->wallet)();
    // 700 left in the first lot: take it all. The first purchase is empty
    // now, and "tokens still available" must not list it.
    app(TokenWallets::class)->consume($id, 700, 'drain-'.$id);

    $lots = $this->withSession($this->session)->get("/admin/tokens/{$id}")->viewData('page')['props']['lots'];

    expect(array_column($lots, 'purchased'))->toBe([500])->and(array_column($lots, 'remaining'))->toBe([500]);
});

it('a mozgáslista LAPOZ — egy nagy pénztárca nem tölti be az egész táblát', function () {
    // A ventSign wallet collects a row per signature, hundreds of thousands a
    // year; one click used to put every one of them into a single page prop,
    // on the database the payment path shares.
    $id = ($this->wallet)();
    $wallets = app(TokenWallets::class);
    foreach (range(1, 30) as $i) {
        $wallets->consume($id, 1, "bulk-{$i}-{$id}");
    }

    $first = $this->withSession($this->session)->get("/admin/tokens/{$id}")->viewData('page')['props'];
    $second = $this->withSession($this->session)->get("/admin/tokens/{$id}?cursor=".$first['nextCursor'])->viewData('page')['props'];

    expect($first['transactions'])->toHaveCount(25)
        ->and($first['nextCursor'])->not->toBeNull()
        ->and(count($second['transactions']))->toBe(33 - 25)
        ->and($second['nextCursor'])->toBeNull();
});

it('a LEJÁRT, még le nem írt tétel meg van jelölve', function () {
    // If the expiry sweep fails for a lot it only logs, and retries nightly;
    // the page would show a past expiry date as available tokens, hiding a
    // write-off stuck in the 2300 liability.
    $id = ($this->wallet)();
    $this->travel(40)->days();
    // A fresh sign-in after the jump: an admin session has an absolute end.
    $this->session[RequireAdminSession::SIGNED_IN_AT] = now()->getTimestamp();

    $lots = $this->withSession($this->session)->get("/admin/tokens/{$id}")->viewData('page')['props']['lots'];

    expect(array_column($lots, 'expired'))->toBe([true, false]);
});

it('az alacsony egyenleget a BACKEND mondja ki', function () {
    $customer = app(Customers::class)->create('Gamma Kft.');
    $wallets = app(TokenWallets::class);
    $wallet = $wallets->open($customer->id, 'ai-tokens');
    DB::table('token_wallets')->where('id', $wallet->id)->update(['low_balance_threshold' => 100]);
    $wallets->purchase($wallet->id, 100, 'x-'.$wallet->id);

    $row = collect($this->withSession($this->session)->get('/admin/tokens')->viewData('page')['props']['wallets'])->firstWhere('id', $wallet->id);

    expect($row['lowBalance'])->toBeTrue();
});

<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\Coupons;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Catalog\Domain\Coupons\CouponDuration;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\Pricing\Tier;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A katalógus-képernyő (specifikáció 20.1, 8): termék, plan, verzió, ár,
 * feature, kupon. CSAK OLVASÁS — a katalógus írása az API-n megy, és az admin
 * írásai külön csomagban jönnek, auditra és idempotenciára méretezve.
 *
 * `finance` szerepkörtől: árak és kuponkódok. Egy élő kuponkód beváltható
 * kedvezmény, nem puszta szám.
 *
 * Minden összeg a backendtől jön, formázva; a százalék is — a frontend nem
 * számol pénzt, és egy bázispontból százalékot osztani számolás.
 */
beforeEach(function () {
    Queue::fake();
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'cat-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];
    $this->session = ($this->sessionAs)('finance');

    $this->huf = new Currency('HUF', 0);
    $this->eur = new Currency('EUR', 2);

    // A plan through the REAL write path: v1 published, v2 published, v3 a
    // draft. The current version is the last PUBLISHED one.
    $this->plan = function (string $planKey = 'pro'): string {
        $catalogue = app(Catalogue::class);
        $plan = $catalogue->createPlan('ventstudio', $planKey, 'Pro');

        $v1 = $catalogue->draftVersion($plan->id);
        $catalogue->addPrice($v1->id, $this->huf, 'month', PricingModel::Flat, Money::of(9_900, $this->huf));
        $catalogue->publish($v1->id);

        $v2 = $catalogue->draftVersion($plan->id);
        $catalogue->addPrice($v2->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
        $catalogue->addPrice($v2->id, $this->eur, 'month', PricingModel::Flat, Money::of(2_900, $this->eur));
        $catalogue->addPrice($v2->id, $this->eur, 'year', PricingModel::TieredGraduated, definition: PriceDefinition::tiered(
            PricingModel::TieredGraduated,
            $this->eur,
            [new Tier(10, 500, 1_000), new Tier(null, 250)],
        ));
        $catalogue->addPrice($v2->id, $this->eur, 'week', PricingModel::Package, definition: PriceDefinition::package(Money::of(5_000, $this->eur), 1_000));
        $catalogue->addPrice($v2->id, $this->eur, 'day', PricingModel::Metered, definition: PriceDefinition::metered(Money::of(3, $this->eur), 'api_calls'));
        $catalogue->setFeature($v2->id, 'projects', 50);
        $catalogue->setFeature($v2->id, 'storage_gb', null);
        $catalogue->publish($v2->id);

        $catalogue->draftVersion($plan->id);

        return $plan->id;
    };
});

it('a lista a planokat mutatja: termék, plan, a hatályos és a függő verzió', function () {
    $id = ($this->plan)();

    $row = $this->withSession($this->session)->get('/admin/catalog')->assertOk()->viewData('page')['props']['plans'][0];

    expect($row)->toMatchArray([
        'id' => $id,
        'productKey' => 'ventstudio',
        'planKey' => 'pro',
        'name' => 'Pro',
        'active' => true,
        'currentVersion' => 2,
        'draftVersion' => 3,
    ])->and(array_keys($row))->toEqualCanonicalizing([
        'id', 'productKey', 'productName', 'planKey', 'name', 'active', 'currentVersion', 'draftVersion',
    ]);
});

it('egy közzé nem tett plannak nincs hatályos verziója — és ezt null mondja, nem nulla', function () {
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'starter', 'Starter');
    $catalogue->draftVersion($plan->id);

    $row = $this->withSession($this->session)->get('/admin/catalog')->assertOk()->viewData('page')['props']['plans'][0];

    expect($row['currentVersion'])->toBeNull()->and($row['draftVersion'])->toBe(1);
});

it('a részletnézet a verziókat mutatja, a legújabb elöl, az árakkal és a feature-ökkel', function () {
    $id = ($this->plan)();

    $props = $this->withSession($this->session)->get("/admin/catalog/plans/{$id}")->assertOk()->viewData('page')['props'];

    expect($props['plan'])->toMatchArray(['id' => $id, 'planKey' => 'pro', 'currentVersion' => 2])
        ->and(array_column($props['versions'], 'version'))->toBe([3, 2, 1])
        ->and(array_column($props['versions'], 'published'))->toBe([false, true, true])
        ->and(array_column($props['versions'], 'current'))->toBe([false, true, false]);

    $v2 = $props['versions'][1];
    $byKey = [];
    foreach ($v2['prices'] as $price) {
        $byKey[$price['currency'].'/'.$price['interval']] = $price;
    }

    // Localized (HUMAN-QUEUE #98): the admin's own request language — `en`
    // here, since none of these requests sends `Accept-Language`.
    expect($byKey['HUF/month'])->toMatchArray(['model' => 'flat', 'amount' => "HUF\u{00A0}11,900", 'intervalCount' => 1, 'tiers' => []])
        ->and($byKey['EUR/month']['amount'])->toBe('€29.00')
        ->and($byKey['EUR/year'])->toMatchArray(['model' => 'tiered_graduated', 'amount' => null])
        ->and($byKey['EUR/year']['tiers'])->toBe([
            ['upTo' => 10, 'unitAmount' => '€5.00', 'flatAmount' => '€10.00'],
            ['upTo' => null, 'unitAmount' => '€2.50', 'flatAmount' => null],
        ])
        ->and($byKey['EUR/week'])->toMatchArray(['model' => 'package', 'amount' => '€50.00', 'packageSize' => 1_000])
        ->and($byKey['EUR/day'])->toMatchArray(['model' => 'metered', 'amount' => '€0.03', 'meterKey' => 'api_calls']);

    // Null is unlimited, not zero: a quota of zero forbids the feature.
    expect($v2['features'])->toEqualCanonicalizing([
        ['key' => 'projects', 'limit' => 50],
        ['key' => 'storage_gb', 'limit' => null],
    ]);

    // No money leaves as a number a screen could do arithmetic on.
    array_walk_recursive($props, function ($value, $key) {
        expect(is_float($value))->toBeFalse("float: {$key}");
    });
});

it('a kuponok: a kedvezmény formázva jön, a százalék is', function () {
    $planId = ($this->plan)();
    $coupons = app(Coupons::class);
    $coupons->create('HUSZ', CouponDuration::Once, percentage: Percentage::fromPercent(20));
    $coupons->create('FEL', CouponDuration::Repeating, percentage: Percentage::ofBasisPoints(1_250), durationInPeriods: 3, maxRedemptions: 100, planId: $planId);
    $coupons->create('OT', CouponDuration::Forever, amount: Money::of(500, $this->eur), redeemBy: now()->addMonth(), stackable: true);
    $coupons->deactivate('OT');

    $rows = $this->withSession($this->session)->get('/admin/catalog/coupons')->assertOk()->viewData('page')['props']['coupons'];
    $byCode = array_column($rows, null, 'code');

    expect($byCode['HUSZ'])->toMatchArray(['discount' => '20%', 'duration' => 'once', 'periods' => null, 'planKey' => null, 'active' => true])
        ->and($byCode['FEL'])->toMatchArray(['discount' => '12.5%', 'duration' => 'repeating', 'periods' => 3, 'redeemed' => 0, 'maxRedemptions' => 100, 'planKey' => 'pro', 'productKey' => 'ventstudio'])
        ->and($byCode['OT'])->toMatchArray(['discount' => '€5.00', 'duration' => 'forever', 'stackable' => true, 'active' => false])
        ->and($byCode['OT']['redeemBy'])->toBe(now()->addMonth()->toDateString())
        ->and(array_keys($byCode['HUSZ']))->toEqualCanonicalizing([
            'id', 'code', 'discount', 'duration', 'periods', 'redeemBy', 'redeemed', 'maxRedemptions', 'stackable', 'active', 'planKey', 'productKey',
        ]);
});

it('a planok lapozva jönnek', function () {
    $catalogue = app(Catalogue::class);
    for ($i = 0; $i < 30; $i++) {
        $catalogue->createPlan('ventstudio', "plan-{$i}", "Plan {$i}");
    }

    $first = $this->withSession($this->session)->get('/admin/catalog')->assertOk()->viewData('page')['props'];
    expect($first['plans'])->toHaveCount(25)->and($first['nextCursor'])->toBeString();

    $second = $this->withSession($this->session)->get('/admin/catalog?cursor='.rawurlencode($first['nextCursor']))->viewData('page')['props'];
    expect($second['plans'])->toHaveCount(5)->and($second['nextCursor'])->toBeNull()
        ->and(array_intersect(array_column($first['plans'], 'id'), array_column($second['plans'], 'id')))->toBe([]);
});

it('a kuponok lapozva jönnek', function () {
    $coupons = app(Coupons::class);
    for ($i = 0; $i < 27; $i++) {
        $coupons->create("K{$i}", CouponDuration::Once, percentage: Percentage::fromPercent(10));
    }

    $first = $this->withSession($this->session)->get('/admin/catalog/coupons')->assertOk()->viewData('page')['props'];
    expect($first['coupons'])->toHaveCount(25)->and($first['nextCursor'])->toBeString();

    $second = $this->withSession($this->session)->get('/admin/catalog/coupons?cursor='.rawurlencode($first['nextCursor']))->viewData('page')['props'];
    expect($second['coupons'])->toHaveCount(2)->and($second['nextCursor'])->toBeNull()
        ->and(array_intersect(array_column($first['coupons'], 'id'), array_column($second['coupons'], 'id')))->toBe([]);
});

it('a readonly és a support NEM látja — a finance igen', function () {
    $id = ($this->plan)();

    foreach (['readonly', 'support'] as $role) {
        $this->withSession(($this->sessionAs)($role))->get('/admin/catalog')->assertForbidden();
        $this->withSession(($this->sessionAs)($role))->get("/admin/catalog/plans/{$id}")->assertForbidden();
        $this->withSession(($this->sessionAs)($role))->get('/admin/catalog/coupons')->assertForbidden();
    }

    $this->withSession($this->session)->get("/admin/catalog/plans/{$id}")->assertOk();
});

it('egy nem-azonosító és egy másik bérlő planja egyaránt 404', function (string $bad) {
    $this->withSession($this->session)->get('/admin/catalog/plans/'.rawurlencode($bad))->assertNotFound();
})->with(['nem-uuid', "' or 1=1 --", '00000000-0000-0000-0000-000000000000']);

it('egy másik bérlő planja 404, és a listán sem látszik', function () {
    $other = Tenant::create(['slug' => 'cat-beta', 'name' => 'Béta Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($other->id, Mode::Test);
    $foreign = ($this->plan)('idegen');
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->withSession($this->session)->get("/admin/catalog/plans/{$foreign}")->assertNotFound();

    expect($this->withSession($this->session)->get('/admin/catalog')->viewData('page')['props']['plans'])->toBe([]);
});

it('egy másik bérlő kuponjai nem látszanak — a planhez kötöttek sem', function () {
    $other = Tenant::create(['slug' => 'cat-gamma', 'name' => 'Gamma Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($other->id, Mode::Test);
    $foreignPlan = ($this->plan)('idegen');
    app(Coupons::class)->create('IDEGEN', CouponDuration::Once, percentage: Percentage::fromPercent(50));
    app(Coupons::class)->create('IDEGENPLAN', CouponDuration::Once, percentage: Percentage::fromPercent(50), planId: $foreignPlan);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    expect($this->withSession($this->session)->get('/admin/catalog/coupons')->assertOk()->viewData('page')['props']['coupons'])->toBe([]);
});

it('egy lemaradt piszkozat nem „a következő" — a lista nem nevezi meg, a részletnézet jelöli', function () {
    // v1 drafted, v2 drafted and published: v1 can never be sold, since the
    // selling version is the highest published one.
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'late', 'Late');
    $catalogue->draftVersion($plan->id);
    $v2 = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($v2->id, $this->huf, 'month', PricingModel::Flat, Money::of(1_000, $this->huf));
    $catalogue->publish($v2->id);

    $row = $this->withSession($this->session)->get('/admin/catalog')->viewData('page')['props']['plans'][0];
    expect($row['currentVersion'])->toBe(2)->and($row['draftVersion'])->toBeNull();

    $versions = $this->withSession($this->session)->get("/admin/catalog/plans/{$plan->id}")->viewData('page')['props']['versions'];
    expect(array_column($versions, 'superseded'))->toBe([false, true]);
});

it('a token-csomagok fülén minden csomag látszik, a formázott árral és az adókulcs FAJTÁJÁVAL', function () {
    $packages = app(TokenPackages::class);
    $sold = $packages->publish($packages->create('ventsign', 'signatures-100', '100 aláírás', 100, 365, 'standard', Money::of(50_000, $this->huf))->id);
    $packages->create('ventsign', 'signatures-500', '500 aláírás', 500, null, 'standard', Money::of(200_000, $this->huf));
    $retired = $packages->publish($packages->create('ventsign', 'signatures-10', '10 aláírás', 10, null, 'standard', Money::of(6_000, $this->huf))->id);
    $packages->deactivate($retired->id);

    $rows = collect($this->withSession($this->session)->get('/admin/catalog/token-packages')->assertOk()->viewData('page')['props']['packages'])->keyBy('key');

    expect($rows)->toHaveCount(3)
        ->and($rows['signatures-100'])->toMatchArray([
            'productKey' => 'ventsign',
            'tokenCount' => 100,
            'expiresAfterDays' => 365,
            'taxRateKind' => 'standard',
            'price' => Money::of(50_000, $this->huf)->displayIn('en'),
            'published' => true,
            'active' => true,
        ])
        ->and($rows['signatures-500']['published'])->toBeFalse()
        ->and($rows['signatures-10']['active'])->toBeFalse();
});

it('a token-csomagok fülét a támogatás nem látja — árak', function () {
    $this->withSession(($this->sessionAs)('support'))->get('/admin/catalog/token-packages')->assertForbidden();
});

it('a token-csomagok fülén más bérlő csomagja nem látszik', function () {
    $other = Tenant::create(['slug' => 'cat-beta', 'name' => 'Beta Kft.', 'timezone' => 'UTC']);
    app(TenantContext::class)->runFor($other->id, function (): void {
        $packages = app(TokenPackages::class);
        $packages->create('ventsign', 'beta-100', 'Béta', 100, null, 'standard', Money::of(1_000, $this->huf));
    }, Mode::Test);

    app(TokenPackages::class)->create('ventsign', 'alpha-100', 'Alfa', 100, null, 'standard', Money::of(1_000, $this->huf));

    $rows = $this->withSession($this->session)->get('/admin/catalog/token-packages')->assertOk()->viewData('page')['props']['packages'];

    expect(collect($rows)->pluck('key')->all())->toBe(['alpha-100']);
});

it('a token-csomagok kulcs szerint lapoznak, átfedés nélkül — azonos kulcs két terméken is', function () {
    $packages = app(TokenPackages::class);
    // Egy korábbi kulcs elöl, hogy az oldalhatár a két AZONOS kulcs közé
    // essen: egy csak kulcsra épülő kurzor a második `a-pack`-et elnyelné.
    $packages->create('ventsign', '0-pack', 'Z', 10, null, 'standard', Money::of(1_000, $this->huf));
    $packages->create('ventsign', 'b-pack', 'B', 10, null, 'standard', Money::of(1_000, $this->huf));
    $packages->create('ventsign', 'a-pack', 'A', 10, null, 'standard', Money::of(1_000, $this->huf));
    // Ugyanaz a kulcs egy másik terméken: a döntetlent az azonosító bontja.
    $packages->create('ventstudio', 'a-pack', 'A2', 10, null, 'standard', Money::of(1_000, $this->huf));

    $first = $this->withSession($this->session)->get('/admin/catalog/token-packages?limit=2')->assertOk()->viewData('page')['props'];
    $second = $this->withSession($this->session)->get('/admin/catalog/token-packages?limit=2&cursor='.urlencode((string) $first['nextCursor']))->assertOk()->viewData('page')['props'];

    $keys = [...array_column($first['packages'], 'key'), ...array_column($second['packages'], 'key')];
    $ids = [...array_column($first['packages'], 'id'), ...array_column($second['packages'], 'id')];

    expect(array_column($first['packages'], 'key'))->toBe(['0-pack', 'a-pack'])
        ->and($keys)->toBe(['0-pack', 'a-pack', 'a-pack', 'b-pack'])
        ->and(array_unique($ids))->toHaveCount(4)
        ->and($second['nextCursor'])->toBeNull();
});

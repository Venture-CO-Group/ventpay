<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Entitlements\Domain\Contracts\Entitlements;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A ventSuite az egyes appokra is jogot ad (tulajdonosi döntés, 2027-01-01):
 * a `?product=<app>` kérdésre a csomagban foglalt app-csomag korlátai jönnek.
 * A tartalom a ventureco.app/pricing táblázata.
 */
beforeEach(function () {
    Queue::fake();
    Cache::flush();

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'venthub', 'name' => 'ventHub', 'timezone' => 'Europe/Budapest']);
    test()->artisan('ventpay:seed-venthub-catalog', ['--json' => true])->assertSuccessful();

    $this->context->bind($this->tenant->id, Mode::Test);
    $this->customer = app(Customers::class)->create('Teszt Kft.', null, 'venthub:org_1')->id;
});

afterEach(fn () => app(TenantContext::class)->forget());

function suite_version(string $product, string $tier): string
{
    $catalogue = app(Catalogue::class);

    return (string) $catalogue->currentVersion((string) $catalogue->planByKey($product, $tier)?->id)?->id;
}

function suite_subscribe(string $product, string $tier, string $interval = 'month'): string
{
    $id = app(Subscriptions::class)->create(customerId: test()->customer, planVersionId: suite_version($product, $tier), currency: 'EUR', interval: $interval)->id;
    app(Subscriptions::class)->transition($id, SubscriptionState::Active, 'teszt');
    app(Entitlements::class)->forget(test()->customer);

    return $id;
}

/** @return array<string, mixed> */
function suite_answer(string $product): array
{
    $answer = app(Entitlements::class)->forProduct('venthub:org_1', $product)?->jsonSerialize() ?? [];
    $answer['features'] = (array) $answer['features'];

    return $answer;
}

it('minden appra a ventSuite-csomagban foglalt csomagot adja', function (string $tier, array $expected) {
    suite_subscribe('ventsuite', $tier);

    foreach ($expected as $product => [$plan, $limits]) {
        $answer = suite_answer($product);

        expect([$product, $answer['plan'], $answer['access'], $answer['product']])->toBe([$product, $plan, 'full', $product]);

        foreach ($limits as $key => $limit) {
            // `null` = korlátlan, ezért a kulcs léte külön számít.
            $actual = array_key_exists($key, $answer['features']) ? $answer['features'][$key] : 'nincs';
            expect([$product, $key, $actual])->toBe([$product, $key, $limit]);
        }
    }

    // Mind a tizenegy app benne van.
    expect(array_keys($expected))->toHaveCount(11);
})->with([
    'Start' => ['start', [
        'ventpost' => ['solo', ['brands.max' => 1, 'people.max' => 1]],
        'ventmail' => ['starter', ['contacts.max' => 1_000, 'emails.monthly' => 10_000]],
        'venturl' => ['starter', ['links.monthly' => 500]],
        'ventwatch' => ['civil', ['topics.max' => 1, 'mentions.monthly' => 2_000]],
        'ventstudio' => ['site', ['sites.max' => 1]],
        'ventcookie' => ['basic', ['page_views.per_unit_monthly' => 100_000, 'sites.max' => 1, 'scans.monthly' => 30]],
        'venttask' => ['team', ['people.max' => 3]],
        'ventdocs' => ['team', ['people.max' => 3]],
        'ventsign' => ['start', ['signatures.monthly' => 25, 'people.max' => 3]],
        'ventvault' => ['team', ['storage_gb.per_unit' => 200, 'people.max' => 3]],
        'ventpass' => ['team', ['people.max' => 3]],
    ]],
    'Team' => ['team', [
        'ventpost' => ['team', ['brands.max' => 3, 'people.max' => 3]],
        'ventmail' => ['growth', ['contacts.max' => 5_000, 'emails.monthly' => 50_000]],
        'venturl' => ['growth', ['links.monthly' => 3_000]],
        'ventwatch' => ['starter', ['topics.max' => 3, 'mentions.monthly' => 10_000]],
        'ventstudio' => ['business', ['sites.max' => 1, 'editors.per_unit' => 5]],
        'ventcookie' => ['pro', ['page_views.per_unit_monthly' => 300_000, 'sites.max' => 1]],
        'venttask' => ['team', ['people.max' => 10]],
        'ventdocs' => ['team', ['people.max' => 10]],
        'ventsign' => ['team', ['signatures.monthly' => 100, 'people.max' => 10]],
        'ventvault' => ['team', ['storage_gb.per_unit' => 200, 'people.max' => 10]],
        'ventpass' => ['team', ['people.max' => 10]],
    ]],
    'Business' => ['business', [
        'ventpost' => ['agency', ['brands.max' => 10, 'people.max' => 10]],
        'ventmail' => ['scale', ['contacts.max' => 10_000, 'emails.monthly' => 100_000]],
        'venturl' => ['business', ['links.monthly' => 20_000]],
        'ventwatch' => ['growth', ['topics.max' => 10, 'mentions.monthly' => 50_000]],
        'ventstudio' => ['shop', ['sites.max' => 1]],
        'ventcookie' => ['ultimate', ['page_views.per_unit_monthly' => null, 'sites.max' => 1]],
        'venttask' => ['business', ['people.max' => 25]],
        'ventdocs' => ['business', ['people.max' => 25]],
        'ventsign' => ['business', ['signatures.monthly' => 500, 'people.max' => 25]],
        'ventvault' => ['business', ['storage_gb.per_unit' => 500, 'people.max' => 25]],
        'ventpass' => ['business', ['people.max' => 25]],
    ]],
]);

function suite_move(string $id, SubscriptionState $to): void
{
    app(Subscriptions::class)->transition($id, $to, 'teszt');
    app(Entitlements::class)->forget(test()->customer);
}

it('két kifizetett csomagból a nagyobb érvényes, bármelyik tart tovább', function (string $suite, string $suiteInterval, string $own, string $ownInterval, string $plan) {
    suite_subscribe('ventsuite', $suite, $suiteInterval);
    suite_subscribe('ventmail', $own, $ownInterval);

    expect(suite_answer('ventmail'))->toMatchArray(['plan' => $plan, 'access' => 'full'])
        // A többi appra a ventSuite változatlanul hat.
        ->and(suite_answer('venturl')['access'])->toBe('full');
})->with([
    'saját nagyobb, a ventSuite tovább tart' => ['start', 'year', 'scale', 'month', 'scale'],
    'saját nagyobb, a saját tart tovább' => ['start', 'month', 'scale', 'year', 'scale'],
    'ventSuite nagyobb, a saját tart tovább' => ['business', 'month', 'starter', 'year', 'scale'],
    'ventSuite nagyobb, a ventSuite tart tovább' => ['business', 'year', 'starter', 'month', 'scale'],
]);

it('két saját csomag közül is a nagyobb áll szemben a ventSuite-tal', function () {
    suite_subscribe('ventsuite', 'team');
    suite_subscribe('ventmail', 'starter', 'year');
    suite_subscribe('ventmail', 'scale');

    expect(suite_answer('ventmail')['plan'])->toBe('scale');
});

it('a türelmi időben lévő nagyobb saját csomag megmarad', function () {
    suite_subscribe('ventsuite', 'start');
    suite_move(suite_subscribe('ventmail', 'scale'), SubscriptionState::PastDue);

    expect(suite_answer('ventmail'))->toMatchArray(['plan' => 'scale', 'status' => 'past_due', 'access' => 'full']);
});

it('a havi euróárral nem bíró, kézzel kötött saját csomagot a ventSuite nem váltja le', function () {
    $eur = new Currency('EUR', 2);
    $catalogue = app(Catalogue::class);
    $version = $catalogue->draftVersion($catalogue->createPlan('ventwatch', 'agency', 'Agency')->id);
    $catalogue->addPrice($version->id, $eur, 'year', PricingModel::Flat, Money::of(1_548_000, $eur));
    $catalogue->setFeature($version->id, 'topics.max', 100);
    $catalogue->publish($version->id);

    suite_subscribe('ventsuite', 'business');
    suite_subscribe('ventwatch', 'agency', 'year');
    Log::spy();

    expect(suite_answer('ventwatch'))->toMatchArray(['plan' => 'agency', 'features' => ['topics.max' => 100]]);
    Log::shouldHaveReceived('warning')->once();
});

it('egy második domainre vett kisebb ventCookie nem veszi el a ventSuite nagyobb csomagját', function () {
    suite_subscribe('ventsuite', 'business');
    suite_subscribe('ventcookie', 'basic');

    expect(suite_answer('ventcookie'))->toMatchArray(['plan' => 'ultimate'])
        ->and(suite_answer('ventcookie')['features']['scans.monthly'])->toBe(300);
});

it('a ventWatch Civil csomagjánál minden megvett csomag nagyobb', function () {
    suite_subscribe('ventsuite', 'start', 'year');
    suite_subscribe('ventwatch', 'starter');

    expect(suite_answer('ventwatch')['plan'])->toBe('starter');
});

it('azonos csomagnál a tartozásban lévő saját előfizetés nem takarja a kifizetett ventSuite-ot', function () {
    $own = suite_subscribe('ventmail', 'growth', 'year');
    suite_move($own, SubscriptionState::PastDue);
    suite_subscribe('ventsuite', 'team');

    expect(suite_answer('ventmail'))->toMatchArray(['plan' => 'growth', 'status' => 'active']);
});

it('a ventSuite állapota száll az appokra', function (SubscriptionState $state, string $access) {
    $id = suite_subscribe('ventsuite', 'team');

    if ($state === SubscriptionState::Unpaid) {
        suite_move($id, SubscriptionState::PastDue);
    }
    suite_move($id, $state);

    expect(suite_answer('ventmail'))->toMatchArray(['access' => $access, 'status' => $state->value]);
})->with([
    'tartozás' => [SubscriptionState::PastDue, 'full'],
    'nem fizetett' => [SubscriptionState::Unpaid, 'read_only'],
]);

it('a saját próbaidőt a kifizetett ventSuite megelőzi', function () {
    $trial = fn (string $product, string $tier) => app(Subscriptions::class)->transition(
        app(Subscriptions::class)->create(customerId: test()->customer, planVersionId: suite_version($product, $tier), currency: 'EUR', interval: 'month')->id,
        SubscriptionState::Trialing,
        'teszt',
    );

    $trial('ventmail', 'scale');
    suite_subscribe('ventsuite', 'start');
    expect(suite_answer('ventmail'))->toMatchArray(['plan' => 'starter', 'status' => 'active']);

    $trial('venturl', 'business');
    expect(suite_answer('venturl')['plan'])->toBe('starter');
});

it('ha a ventSuite verziójából hiányzik egy átvett korlát, az app nem kap jogot', function () {
    Config::set('ventpay.entitlements.suites.ventsuite.team.ventpass.from_suite', ['people.max', 'nincs.ilyen']);
    suite_subscribe('ventsuite', 'team');
    Log::spy();

    expect(suite_answer('ventpass')['access'])->toBe('revoked');
    Log::shouldHaveReceived('error')->once();
});

it('a /v1 a plan-listás és a termékhez kötött kliensnek is a foglalt csomagot adja, csak a saját appjáról', function () {
    suite_subscribe('ventsuite', 'team');
    $plans = fn (string $product, array $tiers): array => array_map(fn (string $tier): string => (string) app(Catalogue::class)->planByKey($product, $tier)?->id, $tiers);
    $studio = $plans('ventstudio', ['site', 'business', 'shop']);
    $watch = $plans('ventwatch', ['starter', 'growth', 'business']);

    active_service_client(['customer_ref_prefix' => 'venthub', 'client_id' => 'venthub', 'name' => 'ventHub', 'scopes' => ['entitlements.read']]);
    $this->context->forget();

    $register = fn (array $with) => test()->artisan('ventpay:register-service-client', $with + ['tenant' => 'venthub', '--prefix' => 'venthub', '--attest' => true])->assertSuccessful();
    $register(['client_id' => 'studio', '--name' => 'ventStudio', '--scope' => ['tokens.consume', 'entitlements.read'], '--consumes' => 'ventstudio', '--plan' => $studio]);
    $register(['client_id' => 'watch', '--name' => 'ventWatch', '--scope' => ['entitlements.read'], '--reader' => true, '--plan' => $watch]);

    $ask = fn (string $client, string $product) => test()->flushHeaders()->withHeaders(['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => test()->tenant->id, 'scope' => 'entitlements.read',
    ]))])->getJson('/v1/entitlements?customer_ref=venthub:org_1&product='.$product);

    $ask('studio', 'ventstudio')->assertOk()->assertJsonPath('plan', 'business')->assertJsonPath('features', ['editors.per_unit' => 5, 'sites.max' => 1, 'storage_gb.per_unit' => 50]);
    $ask('studio', 'ventwatch')->assertNotFound();
    $ask('watch', 'ventwatch')->assertOk()->assertJsonPath('plan', 'starter');
    $ask('watch', 'ventmail')->assertNotFound();

    // Start: a Civil nincs a katalógusban, a ventWatch mégis választ kap róla.
    Config::set('ventpay.entitlements.suites.ventsuite.team.ventwatch', Config::get('ventpay.entitlements.suites.ventsuite.start.ventwatch'));
    Cache::flush();
    $ask('watch', 'ventwatch')->assertOk()->assertJsonPath('plan', 'civil')->assertJsonPath('access', 'full');
});

it('a megszűnt saját előfizetés nem takarja el a ventSuite-ot', function () {
    $own = suite_subscribe('ventmail', 'scale');
    app(Subscriptions::class)->transition($own, SubscriptionState::Canceled, 'teszt');
    suite_subscribe('ventsuite', 'team');

    expect(suite_answer('ventmail'))->toMatchArray(['plan' => 'growth', 'access' => 'full']);
});

it('a ventSuite állapota az appoké is: megszűnve semmit nem ad', function () {
    $id = suite_subscribe('ventsuite', 'team');
    expect(suite_answer('ventmail')['access'])->toBe('full');

    app(Subscriptions::class)->transition($id, SubscriptionState::Canceled, 'teszt');
    app(Entitlements::class)->forget($this->customer);

    expect(suite_answer('ventmail'))->toMatchArray(['access' => 'revoked', 'features' => []]);
});

it('ismeretlen termékre és a szűkítés nélküli kérdésre a ventSuite nem változtat', function () {
    suite_subscribe('ventsuite', 'team');

    expect(suite_answer('elirt'))->toMatchArray(['plan' => null, 'status' => 'none', 'access' => 'revoked'])
        ->and(suite_answer('ventsuite')['plan'])->toBe('team');

    $unscoped = app(Entitlements::class)->forExternalRef('venthub:org_1')?->jsonSerialize() ?? [];
    expect($unscoped['plan'])->toBe('team')
        ->and((array) $unscoped['features'])->toBe(['people.max' => 10, 'signatures.monthly' => 100]);
});

it('a plan-listás kliens a foglalt csomagot a saját listáján találja', function () {
    suite_subscribe('ventsuite', 'team');

    $snapshot = app(Entitlements::class)->forProduct('venthub:org_1', 'ventstudio');
    expect($snapshot?->planId)->toBe(app(Catalogue::class)->planByKey('ventstudio', 'business')?->id);
});

it('a beállítás minden csomagja létezik a katalógusban', function () {
    expect(Config::get('ventpay.entitlements.suites.ventsuite'))->toHaveCount(3);

    foreach ((array) Config::get('ventpay.entitlements.suites') as $suite => $tiers) {
        foreach ($tiers as $tier => $apps) {
            expect(suite_version($suite, $tier))->not->toBe('');

            foreach ($apps as $product => $terms) {
                if (isset($terms['plan'])) {
                    expect([$product, $terms['plan'], suite_version($product, $terms['plan']) !== ''])->toBe([$product, $terms['plan'], true]);
                }
            }
        }
    }
});

it('a katalógusból hiányzó foglalt csomag nem ad jogot, és hibát naplóz', function () {
    Config::set('ventpay.entitlements.suites.ventsuite.team.ventmail', ['plan' => 'nincs-ilyen']);
    suite_subscribe('ventsuite', 'team');
    Log::spy();

    expect(suite_answer('ventmail')['access'])->toBe('revoked');
    Log::shouldHaveReceived('error')->once();
});

it('másik bérlő azonos kulcsú terméke ugyanígy a saját katalógusából él', function () {
    $other = Tenant::create(['slug' => 'masik', 'name' => 'Másik', 'timezone' => 'Europe/Budapest']);
    suite_subscribe('ventsuite', 'team');
    $this->context->forget();

    $this->context->runFor($other->id, function (): void {
        $eur = new Currency('EUR', 2);
        $catalogue = app(Catalogue::class);
        $plan = $catalogue->createPlan('ventmail', 'growth', 'Growth');
        $version = $catalogue->draftVersion($plan->id);
        $catalogue->addPrice($version->id, $eur, 'month', PricingModel::Flat, Money::of(1_000, $eur));
        $catalogue->publish($version->id);
        app(Customers::class)->create('Más Kft.', null, 'venthub:org_1');

        expect(suite_answer('ventmail')['access'])->toBe('revoked');
    }, Mode::Test);
});

it('a ventSuite-ból jövő csomagnál nincs quantity: a létszám a people.max', function () {
    suite_subscribe('ventsuite', 'team');

    $answer = suite_answer('ventvault');

    expect($answer)->toHaveKey('quantity')
        ->and($answer['quantity'])->toBeNull()
        ->and($answer['features']['people.max'])->toBe(10);
});

it('a saját csomag a saját quantity-jét mondja, ha az érvényes a ventSuite mellett', function () {
    suite_subscribe('ventsuite', 'team');

    // A saját team-csomag nyer azonos méretnél; a ventPass sajátján a people.max a csomag felső határa, nem a férőhelyszám.
    $id = app(Subscriptions::class)->create(customerId: test()->customer, planVersionId: suite_version('ventpass', 'team'), currency: 'EUR', quantity: 4)->id;
    app(Subscriptions::class)->transition($id, SubscriptionState::Active, 'teszt');
    app(Entitlements::class)->forget(test()->customer);

    $answer = suite_answer('ventpass');

    expect([$answer['plan'], $answer['quantity'], $answer['features']['people.max']])->toBe(['team', 4, 50]);
});

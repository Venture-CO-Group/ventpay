<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\ForbiddenTransition;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Tulajdonosi döntés (2026-09-13): a szüneteltetés MEGÁLLÍTJA a periódus
 * óráját. A vevő teljes hónapot fizet és teljes hónapnyi szolgáltatást kap.
 *
 * Ez kerüli meg azt, ami a kérdést eddig megoldhatatlanná tette: nem kell
 * tudni, mely napokat szolgáltuk le, mert minden nap, amit kifizettek, meg is
 * kapják. Nincs szüneteltetés-arányosítás.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->run = app(BillingRun::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);
    $this->version = $version->id;

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $this->customerId = app(Customers::class)->create('Szünetelő Kft.')->id;
    $this->subscription = $this->subscriptions->create($this->customerId, $this->version, 'HUF');
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'fizetve');
});

afterEach(fn () => Carbon::setTestNow());

it('a szüneteltetés napjaival meghosszabbodik a periódus', function () {
    // Tíz nap szünet a hónap közepén: a fordulónap tíz nappal kitolódik, és a
    // vevő ugyanannyi szolgáltatást kap, amennyit kifizet.
    $before = $this->subscriptions->find($this->subscription->id);

    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $resumed = $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    expect($resumed->currentPeriodEnd->equalTo($before->currentPeriodEnd->copy()->addDays(10)))->toBeTrue()
        // A periódus KEZDETE nem mozdul: azok a napok le lettek szolgálva.
        ->and($resumed->currentPeriodStart->equalTo($before->currentPeriodStart))->toBeTrue();
});

it('a meghosszabbított periódust a maga idejében, teljes áron számlázzuk', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    // Az eredeti fordulónapon még nem: a periódus tíz nappal tovább tart.
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    expect($this->run->execute(Carbon::now()))->toBe(0);

    // A meghosszabbított határon viszont igen, teljes áron.
    Carbon::setTestNow(Carbon::parse('2026-04-11T00:05:00', 'Europe/Budapest'));
    expect($this->run->execute(Carbon::now()))->toBe(1);

    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(31_000);
});

it('a hónap végén szüneteltetőnek nem lesz ingyen hónapja', function () {
    // A régi szabály szerint aki a fordulónapon szünetelt, arra a hónapra
    // semmit nem fizetett — havonta ismételhetően. Most a periódus egyszerűen
    // tovább tart, és amikor véget ér, kifizeti.
    Carbon::setTestNow(Carbon::parse('2026-03-31T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet a hónap végén');

    Carbon::setTestNow(Carbon::parse('2026-04-05T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    Carbon::setTestNow(Carbon::parse('2026-04-06T00:05:00', 'Europe/Budapest'));
    expect($this->run->execute(Carbon::now()))->toBe(1);

    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(31_000);
});

it('a szüneteltetés alatt a futás nem számláz, de a hónap nem vész el', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    // Hónapokig szünetel: a futás minden hónapban nemet mond.
    foreach (['2026-04-01', '2026-05-01', '2026-06-01'] as $moment) {
        Carbon::setTestNow(Carbon::parse("{$moment}T00:05:00", 'Europe/Budapest'));
        expect($this->run->execute(Carbon::now()))->toBe(0);
    }

    expect(DB::table('billing_documents')->count())->toBe(0);

    // Visszatéréskor a periódus a szünet hosszával tolódik, és a leszolgált
    // márciusi napok nem vesznek el.
    Carbon::setTestNow(Carbon::parse('2026-06-10T00:00:00', 'Europe/Budapest'));
    $resumed = $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    expect($resumed->currentPeriodStart->equalTo(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')))
        ->toBeTrue()
        // Március 10-től június 10-ig 92 nap: április 1 + 92 nap = július 2.
        ->and($resumed->currentPeriodEnd->equalTo(Carbon::parse('2026-07-02T00:00:00', 'Europe/Budapest')))
        ->toBeTrue();
});

it('a próbaidő alatt szüneteltetett előfizetés próbaidőbe tér vissza, nem aktívba', function () {
    // A hívó nem dönthet arról, amit a szünet már rögzített. „Aktív" itt azt
    // állítaná, hogy elindult egy fizetős periódus, miközben még ingyenes
    // napokkal tartozunk — és a `subscriptions_billable_period_after_trial`
    // kényszer ezt a sort vissza is utasítja.
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest'));

    $trial = $this->subscriptions->create($this->customerId, $this->version, 'HUF', trialDays: 14);

    Carbon::setTestNow(Carbon::parse('2026-04-05T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($trial->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-04-10T00:00:00', 'Europe/Budapest'));

    expect(fn () => $this->subscriptions->transition($trial->id, SubscriptionState::Active, 'vissza'))
        ->toThrow(ForbiddenTransition::class);

    // És az elutasítás előtt semmit nem írt: a szünet változatlan.
    /** @var object{state: string, paused_at: ?string} $row */
    $row = DB::table('subscriptions')->where('id', $trial->id)->first();

    expect($row->state)->toBe('paused')
        ->and($row->paused_at)->not->toBeNull();

    $resumed = $this->subscriptions->transition($trial->id, SubscriptionState::Trialing, 'vissza');

    expect($resumed->state)->toBe(SubscriptionState::Trialing)
        ->and($resumed->trialEnd?->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        // Öt nap szünet: az öt hátralévő ingyenes nap megmarad.
        ->toBe('2026-04-20 00:00:00');
});

it('a szünetből lemondani lehet, és az nem hagy hátra szünetet', function () {
    // A lemondás az egyetlen kivétel a „oda térj vissza, ahonnan jöttél" alól:
    // a vevő nem a szolgáltatáshoz tér vissza, hanem elmegy. A szünet nyomát
    // ugyanabban az írásban töröljük — ha ott maradna, a kényszer utasítaná el
    // a sort, és a szüneteltető vevő soha nem tudna lemondani.
    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $canceled = $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'nem kell tovább');

    expect($canceled->state)->toBe(SubscriptionState::Canceled);

    /** @var object{paused_at: ?string, paused_from: ?string} $row */
    $row = DB::table('subscriptions')->where('id', $this->subscription->id)->first();

    expect($row->paused_at)->toBeNull()
        ->and($row->paused_from)->toBeNull();
});

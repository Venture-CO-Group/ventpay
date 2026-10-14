<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Reporting\Domain\Contracts\SubscriptionsReport;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A churn nevezője — az a szám, amit a legkönnyebb elrontani úgy, hogy senki
 * ne vegye észre.
 *
 * Az első változat a MAI aktív darabszámból vonta ki az ablakban indultakat.
 * Két különböző populáció: az indulás minden állapotot számolt, a bázis csak a
 * fizetőket. Egy sok próbaidőt hozó hónapban a nevező kisebb lett, a churn
 * ráta nagyobb — és pont a JÓ hónapokban romlott el a legjobban. Egy múltbeli
 * ablakra pedig semmilyen időpont bázisát nem adta.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $this->catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->customer = app(Customers::class)->create('Teszt Kft.')->id;

    $plan = $this->catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(10_000, $huf));
    $this->catalogue->publish($version->id);

    $this->versionId = $version->id;
    $this->report = app(SubscriptionsReport::class);
});

afterEach(fn () => Carbon::setTestNow());

function activate(?int $trialDays = null): string
{
    $subscription = test()->subscriptions->create(
        customerId: test()->customer,
        planVersionId: test()->versionId,
        currency: 'HUF',
        trialDays: $trialDays,
    );

    if ($trialDays === null) {
        test()->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');
    }

    return $subscription->id;
}

it('a PRÓBAIDŐS előfizetés nem növeli a churn nevezőjét', function () {
    // A hibás képlet itt bukott: száz fizető, húsz új próbaidős, semmi churn —
    // és a nevező 80 lett a valódi 100 helyett. A churn ráta 25%-kal nagyobb,
    // mint a valóság, pont a legjobb hónapban.
    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:00+02:00'));

    foreach (range(1, 5) as $i) {
        activate();
    }

    Carbon::setTestNow(Carbon::parse('2026-04-15T10:00:00+02:00'));

    foreach (range(1, 3) as $i) {
        activate(trialDays: 14);
    }

    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    $snapshot = $this->report->between(
        Carbon::parse('2026-04-10T00:00:00+02:00'),
        Carbon::parse('2026-05-04T10:00:00+02:00'),
    );

    // Az ablak elején öten fizettek. A három próbaidős nem indulás, mert nem
    // lépett be bevételt hozó állapotba.
    expect($snapshot->activeAtWindowStart)->toBe(5)
        ->and($snapshot->started)->toBe(0)
        ->and($snapshot->ended)->toBe(0);
});

it('a MÚLTBELI ablak bázisa a MÚLTÉ, nem a maié', function () {
    Carbon::setTestNow(Carbon::parse('2026-01-15T10:00:00+01:00'));
    $one = activate();
    $two = activate();

    Carbon::setTestNow(Carbon::parse('2026-03-01T10:00:00+01:00'));

    foreach (range(1, 8) as $i) {
        activate();
    }

    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    // A januári ablak bázisa kettő volt — akkor is, ha ma tízen fizetnek.
    $snapshot = $this->report->between(
        Carbon::parse('2026-02-01T00:00:00+01:00'),
        Carbon::parse('2026-03-01T00:00:00+01:00'),
    );

    expect($snapshot->activeAtWindowStart)->toBe(2)
        ->and($snapshot->started)->toBe(0);

    // A márciusi ablakban nyolcan indultak, és akkor a bázis még kettő volt.
    $march = $this->report->between(
        Carbon::parse('2026-03-01T00:00:00+01:00'),
        Carbon::parse('2026-04-01T00:00:00+02:00'),
    );

    expect($march->activeAtWindowStart)->toBe(2)
        ->and($march->started)->toBe(8);
});

it('a LEMONDÁS churn, a próbaidő lejárta nem', function () {
    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:00+02:00'));
    $paying = activate();
    activate(trialDays: 14);

    Carbon::setTestNow(Carbon::parse('2026-04-20T10:00:00+02:00'));
    $this->subscriptions->cancel($paying, immediately: true, reason: 'a vevő kérte');

    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    $snapshot = $this->report->between(
        Carbon::parse('2026-04-10T00:00:00+02:00'),
        Carbon::parse('2026-05-04T10:00:00+02:00'),
    );

    expect($snapshot->activeAtWindowStart)->toBe(1)
        ->and($snapshot->ended)->toBe(1);
});

it('a próbaidőből FIZETŐVÉ válás INDULÁS, nem a létrehozás', function () {
    // A szerződés azt mondja: „bevételt hozó állapotba lépett". A vevő nem
    // akkor lett bevétel, amikor regisztrált, hanem amikor fizetni kezdett —
    // és a kettő között hetek telhetnek el.
    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:00+02:00'));
    $id = activate(trialDays: 14);

    Carbon::setTestNow(Carbon::parse('2026-04-20T10:00:00+02:00'));
    $this->subscriptions->transition($id, SubscriptionState::Active, 'a próbaidő lejárt, fizetett');

    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    // Az áprilisi első felében LÉTREJÖTT, de nem indult.
    $early = $this->report->between(
        Carbon::parse('2026-04-01T00:00:00+02:00'),
        Carbon::parse('2026-04-15T00:00:00+02:00'),
    );

    expect($early->started)->toBe(0);

    // A második felében viszont igen.
    $late = $this->report->between(
        Carbon::parse('2026-04-15T00:00:00+02:00'),
        Carbon::parse('2026-05-01T00:00:00+02:00'),
    );

    expect($late->started)->toBe(1);
});

it('az OSZCILLÁLÓ előfizetés egyszer számít, nem háromszor', function () {
    // Sikertelen fizetés, behajtás, siker, megint sikertelen — egy hónapon
    // belül. Eseményből öt, churn-ből egy: az a kérdés, hány VEVŐ esett ki.
    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:00+02:00'));
    $id = activate();

    Carbon::setTestNow(Carbon::parse('2026-04-10T10:00:00+02:00'));
    $this->subscriptions->transition($id, SubscriptionState::PastDue, 'sikertelen');
    $this->subscriptions->transition($id, SubscriptionState::Unpaid, 'feladtuk');

    Carbon::setTestNow(Carbon::parse('2026-04-15T10:00:00+02:00'));
    $this->subscriptions->transition($id, SubscriptionState::Active, 'fizetett');

    Carbon::setTestNow(Carbon::parse('2026-04-20T10:00:00+02:00'));
    $this->subscriptions->transition($id, SubscriptionState::PastDue, 'megint sikertelen');
    $this->subscriptions->transition($id, SubscriptionState::Unpaid, 'megint feladtuk');

    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    $snapshot = $this->report->between(
        Carbon::parse('2026-04-01T00:00:00+02:00'),
        Carbon::parse('2026-05-01T00:00:00+02:00'),
    );

    expect($snapshot->ended)->toBe(1)
        ->and($snapshot->started)->toBe(1);
});

it('MÁSIK bérlő mozgása nem látszik', function () {
    activate();

    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC']);

    $snapshot = $this->context->runFor($beta->id, fn () => $this->report->between(
        Carbon::parse('2026-01-01T00:00:00+01:00'),
        Carbon::parse('2026-06-01T00:00:00+02:00'),
    ), Mode::Test);

    expect($snapshot->activeAtWindowStart)->toBe(0)
        ->and($snapshot->started)->toBe(0);
});

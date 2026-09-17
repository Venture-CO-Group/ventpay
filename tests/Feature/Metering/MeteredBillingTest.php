<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\Contracts\UsageRecords;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A MÉRT ár a mérésből jön, nem a férőhelyszámból.
 *
 * A spec 3.4 szerint a `POST /v1/usage` a NÉGY dolog egyike, amit egy fogyasztó
 * app lát. Enélkül a katalógus elfogad mért árat, az előfizetés létrejön, a
 * számlázás pedig az egységárat a FÉRŐHELYSZÁMMAL szorozza — vagyis egy
 * tízezer API-hívást fogyasztó vevő egy egységnyi díjat kap, és senki nem szól.
 * Ez nem hiányzó funkció, hanem csendben rossz számla.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $this->huf = new Currency('HUF', 0);
    $this->catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->customer = app(Customers::class)->create('Teszt Kft.')->id;

    $plan = $this->catalogue->createPlan('ventstudio', 'api', 'API');
    $version = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice(
        $version->id,
        $this->huf,
        'month',
        PricingModel::Metered,
        definition: PriceDefinition::metered(Money::of(5, $this->huf), 'api_calls'),
    );
    $this->catalogue->publish($version->id);

    $this->versionId = $version->id;

    // A mérőt külön definiáljuk: az egysége és az aggregációja olyan tudás,
    // amit a katalógus nem hordoz — egy ár csak a KULCSRA hivatkozik.
    app(UsageRecords::class)
        ->defineMeter('api_calls', unit: 'hívás');
});

afterEach(fn () => Carbon::setTestNow());

it('a MÉRT előfizetés díja a mért mennyiségből jön', function () {
    $subscription = $this->subscriptions->create(
        customerId: $this->customer,
        planVersionId: $this->versionId,
        currency: 'HUF',
    );

    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    // Kétezer hívás, egységenként 5 forint.
    app(UsageRecords::class)->record(
        subscriptionId: $subscription->id,
        meterKey: 'api_calls',
        quantity: 2_000,
        occurredAt: Carbon::parse('2026-05-10T12:00:00+02:00'),
        reference: 'ventstudio:batch-1',
    );

    Carbon::setTestNow(Carbon::parse('2026-06-04T10:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());

    $line = DB::table('billing_document_lines')->where('kind', 'usage')->first();

    expect($line)->not->toBeNull()
        ->and((int) $line->quantity)->toBe(2_000)
        ->and((int) $line->unit_amount_minor)->toBe(5)
        ->and((int) $line->amount_minor)->toBe(10_000);
});

it('a MÉRÉS NÉLKÜLI periódus nem ad díjsort', function () {
    // Nulla fogyasztás nulla díj — nem egy egységnyi, ahogy a férőhely-alapú
    // szorzás adná.
    $subscription = $this->subscriptions->create(
        customerId: $this->customer,
        planVersionId: $this->versionId,
        currency: 'HUF',
    );

    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-06-04T10:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());

    expect(DB::table('billing_document_lines')->where('kind', 'usage')->count())->toBe(0);
});

it('a KISZÁMLÁZOTT mérés nem kerül a következő számlára is', function () {
    // A kiszámlázott mennyiséget a sor maga jelöli, nem egy dátumtartomány.
    // Tartománnyal egy késve érkező jelentés vagy kétszer, vagy sosem
    // számlázódna — attól függően, melyik végét írta valaki.
    $subscription = $this->subscriptions->create(
        customerId: $this->customer,
        planVersionId: $this->versionId,
        currency: 'HUF',
    );

    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    app(UsageRecords::class)->record(
        subscriptionId: $subscription->id,
        meterKey: 'api_calls',
        quantity: 100,
        occurredAt: Carbon::parse('2026-05-10T12:00:00+02:00'),
        reference: 'ventstudio:batch-1',
    );

    Carbon::setTestNow(Carbon::parse('2026-06-04T10:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());

    expect(DB::table('billing_document_lines')->where('kind', 'usage')->count())->toBe(1);

    // A következő periódus mérés nélkül: nincs újabb díjsor.
    Carbon::setTestNow(Carbon::parse('2026-07-04T10:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());

    expect(DB::table('billing_document_lines')->where('kind', 'usage')->count())->toBe(1);
});

it('a KÉSVE érkező jelentés a KÖVETKEZŐ számlára kerül, nem vész el', function () {
    // A jelentő kiesett, a batch késett. A periódusa már ki van számlázva — a
    // bizonylat fiskális rekord, visszamenőleg nem írható. A mennyiség tehát
    // nem tűnhet el: a következő futás viszi, a saját megtörténési dátumaival
    // a sorok mögött.
    $subscription = $this->subscriptions->create(
        customerId: $this->customer,
        planVersionId: $this->versionId,
        currency: 'HUF',
    );

    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-06-04T10:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());

    // Mérés nélkül nincs díjsor.
    expect(DB::table('billing_document_lines')->where('kind', 'usage')->count())->toBe(0);

    // A májusi fogyasztás JÚNIUSBAN érkezik meg.
    app(UsageRecords::class)->record(
        subscriptionId: $subscription->id,
        meterKey: 'api_calls',
        quantity: 40,
        occurredAt: Carbon::parse('2026-05-20T12:00:00+02:00'),
        reference: 'ventstudio:late',
    );

    Carbon::setTestNow(Carbon::parse('2026-07-04T10:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());

    $line = DB::table('billing_document_lines')->where('kind', 'usage')->first();

    expect((int) $line->quantity)->toBe(40)
        ->and((int) $line->amount_minor)->toBe(200);
});

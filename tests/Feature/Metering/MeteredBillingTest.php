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
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\QueryException;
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
    $this->context->bind($this->tenant->id, Mode::Test);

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

it('a MÉRÉS NÉLKÜLI periódus LEZÁRUL, nem akasztja meg a számlázást', function () {
    // Nulla fogyasztás nulla díj — de a periódusnak akkor is le kell zárulnia.
    //
    // A korábbi állítás („nincs díjsor") ÜRESEN IGAZ volt: akkor is teljesült,
    // ha a futás összeomlott, bizonylat sem lett, és az előfizetés
    // bebetonozódott — óránként egy `failed` sor a világ végéig, a vevőnek egy
    // ingyen periódus, a rendszernek egy hónap lemaradás. A teszt nem tudta
    // megkülönböztetni a két világot.
    $subscription = $this->subscriptions->create(
        customerId: $this->customer,
        planVersionId: $this->versionId,
        currency: 'HUF',
    );

    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-06-04T10:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());

    expect(DB::table('billing_document_lines')->where('kind', 'usage')->count())->toBe(0);

    // És ami a lényeg: az ÓRA ELLÉPETT, és a futás nem hagyott hibás tételt.
    expect(DB::table('billing_run_items')->where('status', 'failed')->count())->toBe(0)
        ->and(DB::table('subscriptions')->where('id', $subscription->id)->value('billed_through'))
        ->not->toBeNull();

    // A második futás nem próbálja újra ugyanazt.
    app(BillingRun::class)->execute(Carbon::now());

    expect(DB::table('billing_run_items')->where('status', 'failed')->count())->toBe(0);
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

it('a periódus VÉGE UTÁN történt fogyasztás nem a lezárt periódusra megy', function () {
    // A futás sosem esik pontosan a periódushatárra. Felső korlát nélkül
    // MINDEN mért számla vinne egy szeletet a KÖVETKEZŐ periódusból — az előző
    // dátumaival és egy adóponttal, ami korábbi, mint amikor a fogyasztás
    // megtörtént.
    $subscription = $this->subscriptions->create(
        customerId: $this->customer,
        planVersionId: $this->versionId,
        currency: 'HUF',
    );

    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    $usage = app(UsageRecords::class);

    $usage->record(
        subscriptionId: $subscription->id,
        meterKey: 'api_calls',
        quantity: 100,
        occurredAt: Carbon::parse('2026-05-10T12:00:00+02:00'),
        reference: 'a-periodusban',
    );

    // A periódus 2026-06-04-én zárul; ez UTÁNA történt.
    $usage->record(
        subscriptionId: $subscription->id,
        meterKey: 'api_calls',
        quantity: 7,
        occurredAt: Carbon::parse('2026-06-04T10:30:00+02:00'),
        reference: 'a-kovetkezoben',
    );

    Carbon::setTestNow(Carbon::parse('2026-06-04T12:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());

    $line = DB::table('billing_document_lines')->where('kind', 'usage')->first();

    // Csak a periódusba eső száz.
    expect((int) $line->quantity)->toBe(100);

    // És a hét nem vész el: a következő periódus számlájára kerül.
    Carbon::setTestNow(Carbon::parse('2026-07-04T12:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());

    $second = DB::table('billing_document_lines')->where('kind', 'usage')
        ->orderByDesc('created_at')->first();

    expect((int) $second->quantity)->toBe(7);
});

it('az adópont a periódus VÉGE, nem a kezdete', function () {
    // Egy mért díj azért jár, ami a periódus ALATT történt, tehát a teljesítés
    // a periódussal együtt fejeződik be — szemben az előfizetési díjjal, ami
    // magáért a periódusért jár, és a kezdetekor érvényes kulcsot viszi.
    $subscription = $this->subscriptions->create(
        customerId: $this->customer,
        planVersionId: $this->versionId,
        currency: 'HUF',
    );

    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    app(UsageRecords::class)->record(
        subscriptionId: $subscription->id,
        meterKey: 'api_calls',
        quantity: 10,
        occurredAt: Carbon::parse('2026-05-10T12:00:00+02:00'),
        reference: 'adopont',
    );

    Carbon::setTestNow(Carbon::parse('2026-06-04T12:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());

    $line = DB::table('billing_document_lines')->where('kind', 'usage')->first();

    expect(Carbon::parse((string) $line->tax_point_at)->toIso8601String())
        ->toBe(Carbon::parse((string) $line->period_end)->toIso8601String());
});

it('a KISZÁMLÁZOTT jelentést nem lehet visszavonni', function () {
    // Az már bizonylaton van; kivéve a számításból a dokumentum olyan
    // mennyiséget állítana, amit a bizonyíték már nem támaszt alá. Egy
    // kiszámlázott hibát helyesbítő bizonylattal javítunk, nem azzal, hogy
    // átírjuk, miből készült.
    $subscription = $this->subscriptions->create(
        customerId: $this->customer,
        planVersionId: $this->versionId,
        currency: 'HUF',
    );

    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    $usage = app(UsageRecords::class);

    $record = $usage->record(
        subscriptionId: $subscription->id,
        meterKey: 'api_calls',
        quantity: 10,
        occurredAt: Carbon::parse('2026-05-10T12:00:00+02:00'),
        reference: 'szamlazott',
    );

    Carbon::setTestNow(Carbon::parse('2026-06-04T12:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());

    expect(DB::table('usage_records')->where('id', $record->id)->value('billed_on_document_id'))
        ->not->toBeNull();

    expect(fn () => $usage->void($record->id, 'meggondoltuk magunkat'))
        ->toThrow(InvalidArgumentException::class);
});

it('a KISZÁMLÁZOTT sor bizonylat-hivatkozása nem írható át', function () {
    // Az adatbázis is őrzi, nem csak az alkalmazás: egy átírt hivatkozás azt
    // jelentené, hogy egy számla olyan mennyiséget állít, amit sosem vitt.
    $subscription = $this->subscriptions->create(
        customerId: $this->customer,
        planVersionId: $this->versionId,
        currency: 'HUF',
    );

    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    app(UsageRecords::class)->record(
        subscriptionId: $subscription->id,
        meterKey: 'api_calls',
        quantity: 10,
        occurredAt: Carbon::parse('2026-05-10T12:00:00+02:00'),
        reference: 'rogzitett',
    );

    Carbon::setTestNow(Carbon::parse('2026-06-04T12:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());

    expect(fn () => DB::table('usage_records')->update(['billed_on_document_id' => null]))
        ->toThrow(QueryException::class);
});

it('a KÉSVE érkezett CSÚCS nem lesz a következő hónap csúcsa', function () {
    // A „ami kiszámlázatlan, azt visszük" szabály ÖSSZEADÓ mérőre helyes: a
    // késés csak eltolja a mennyiséget, az összeg a végén stimmel. Egy
    // mérőórára viszont nem: a késve érkező MÁJUSI csúcs a JÚNIUSI számlán
    // jelenne meg júniusi csúcsként — egy fiskális bizonylaton egy érték, ami
    // abban a hónapban nem fordult elő. Mérve a review-ban: 320 forint ott,
    // ahol 250 a helyes.
    $usage = app(UsageRecords::class);
    $usage->defineMeter('tarhely', unit: 'GB', aggregation: 'max');

    $plan = $this->catalogue->createPlan('ventstudio', 'storage', 'Storage');
    $version = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice(
        $version->id,
        $this->huf,
        'month',
        PricingModel::Metered,
        definition: PriceDefinition::metered(Money::of(1, $this->huf), 'tarhely'),
    );
    $this->catalogue->publish($version->id);

    $subscription = $this->subscriptions->create(
        customerId: $this->customer,
        planVersionId: $version->id,
        currency: 'HUF',
    );

    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    // Májusban 120-at látunk; a valódi 200-as csúcs jelentése késik.
    $usage->record(
        subscriptionId: $subscription->id,
        meterKey: 'tarhely',
        quantity: 120,
        occurredAt: Carbon::parse('2026-05-10T12:00:00+02:00'),
        reference: 'majus-lattuk',
    );

    Carbon::setTestNow(Carbon::parse('2026-06-04T12:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());

    expect((int) DB::table('billing_document_lines')->where('kind', 'usage')->value('quantity'))->toBe(120);

    // A májusi 200 KÉSVE érkezik, és a júniusi 50 is megvan.
    $usage->record(
        subscriptionId: $subscription->id,
        meterKey: 'tarhely',
        quantity: 200,
        occurredAt: Carbon::parse('2026-05-20T12:00:00+02:00'),
        reference: 'majus-keson',
    );

    $usage->record(
        subscriptionId: $subscription->id,
        meterKey: 'tarhely',
        quantity: 50,
        occurredAt: Carbon::parse('2026-06-20T12:00:00+02:00'),
        reference: 'junius',
    );

    Carbon::setTestNow(Carbon::parse('2026-07-04T12:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());

    $june = DB::table('billing_document_lines')->where('kind', 'usage')
        ->orderByDesc('created_at')->first();

    // A júniusi csúcs ötven, nem kétszáz.
    expect((int) $june->quantity)->toBe(50);

    // A májusi kétszáz pedig nem tűnt el: jelezve van, hogy egy LEZÁRT
    // periódushoz tartozik, és valakinek el kell döntenie, kell-e helyesbítő.
    expect(DB::table('outbox_events')->where('name', 'usage.late_for_closed_period')->count())->toBe(1);

    $alarm = json_decode(
        (string) DB::table('outbox_events')->where('name', 'usage.late_for_closed_period')->value('payload'),
        true,
    );

    expect($alarm['quantity'])->toBe(200);
});

it('a CSENDES hónapban is szól a késő csúcs miatt, és csak EGYSZER', function () {
    // A riadó korábban a bizonylat kiállításában ült, tehát pont ott hallgatott,
    // ahol kellett volna: egy mért termék csendes hónapja a „nincs mit
    // számlázni" ágon megy, bizonylat nem készül, és a lezárt periódusra érkező
    // leolvasás számlázatlanul, visszavonatlanul ÉS bejelentés nélkül maradt.
    //
    // A másik irányban meg túlszólt: a sor sosem lesz kiszámlázott, tehát
    // minden jövőbeli futás újra jelentette. Egy riadó, ami havonta ismétli
    // ugyanazt, néhány hónap múlva nem riadó.
    $usage = app(UsageRecords::class);
    $usage->defineMeter('tarhely', unit: 'GB', aggregation: 'max');

    $plan = $this->catalogue->createPlan('ventstudio', 'storage2', 'Storage');
    $version = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice(
        $version->id,
        $this->huf,
        'month',
        PricingModel::Metered,
        definition: PriceDefinition::metered(Money::of(1, $this->huf), 'tarhely'),
    );
    $this->catalogue->publish($version->id);

    $subscription = $this->subscriptions->create(
        customerId: $this->customer,
        planVersionId: $version->id,
        currency: 'HUF',
    );

    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    $usage->record(
        subscriptionId: $subscription->id,
        meterKey: 'tarhely',
        quantity: 120,
        occurredAt: Carbon::parse('2026-05-10T12:00:00+02:00'),
        reference: 'majus',
    );

    Carbon::setTestNow(Carbon::parse('2026-06-04T12:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());

    // A valódi májusi csúcs késve érkezik, és júniusban NINCS saját fogyasztás.
    $usage->record(
        subscriptionId: $subscription->id,
        meterKey: 'tarhely',
        quantity: 200,
        occurredAt: Carbon::parse('2026-05-20T12:00:00+02:00'),
        reference: 'majus-keson',
    );

    Carbon::setTestNow(Carbon::parse('2026-07-04T12:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());

    // Csendes hónap — bizonylat nélkül is szól.
    expect(DB::table('outbox_events')->where('name', 'usage.late_for_closed_period')->count())->toBe(1);

    // És a további futásokon már nem ismétli.
    Carbon::setTestNow(Carbon::parse('2026-08-04T12:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());
    Carbon::setTestNow(Carbon::parse('2026-09-04T12:00:00+02:00'));
    app(BillingRun::class)->execute(Carbon::now());

    expect(DB::table('outbox_events')->where('name', 'usage.late_for_closed_period')->count())->toBe(1);
});

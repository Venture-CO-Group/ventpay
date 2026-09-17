<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Infrastructure\Eloquent\ServiceClient;
use App\Modules\Metering\Domain\Contracts\UsageRecords;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Specifikáció 3.4: a fogyasztó app NÉGY dolgot lát, és ez az egyik.
 *
 * A jelentő egy másik szolgáltatás, ami újrapróbál — ezért két kulcs védi: a
 * platformé (ugyanaz a KÉRÉS ugyanazt a választ kapja) és a jelentőé (ugyanaz
 * a BATCH egyszer kerül pénzbe, akárhány kérésből is).
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    ServiceClient::create([
        'client_id' => 'ventstudio',
        'name' => 'ventStudio',
        'scopes' => ['usage.write'],
    ]);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $customer = app(Customers::class)->create('Mérő Kft.', null, 'ventstudio:tenant_9');

    $plan = $catalogue->createPlan('ventstudio', 'api', 'API');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice(
        $version->id,
        $huf,
        'month',
        PricingModel::Metered,
        definition: PriceDefinition::metered(Money::of(5, $huf), 'api_calls'),
    );
    $catalogue->publish($version->id);

    app(UsageRecords::class)->defineMeter('api_calls', unit: 'hívás');

    $subscription = app(Subscriptions::class)->create(
        customerId: $customer->id,
        planVersionId: $version->id,
        currency: 'HUF',
    );

    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    $this->context->forget();
});

afterEach(fn () => Carbon::setTestNow());

function usage_token(string $tenantId, string $scope = 'usage.write'): string
{
    return 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay',
        'azp' => 'ventstudio',
        'tenant_id' => $tenantId,
        'scope' => $scope,
    ]));
}

/**
 * @param  array<string, mixed>  $payload
 */
function post_usage(array $payload, string $tenantId, ?string $key = null, string $scope = 'usage.write'): TestResponse
{
    return test()->withHeaders([
        'Authorization' => 'Bearer '.usage_token($tenantId, $scope),
        'Idempotency-Key' => $key ?? (string) Str::uuid(),
    ])->postJson('/v1/usage', $payload);
}

function usage_payload(array $overrides = []): array
{
    return array_merge([
        'customer_ref' => 'ventstudio:tenant_9',
        'meter' => 'api_calls',
        'quantity' => 250,
        'occurred_at' => '2026-05-04T09:00:00+02:00',
        'reference' => 'ventstudio:batch-1',
    ], $overrides);
}

it('a jelentés rögzül', function () {
    post_usage(usage_payload(), $this->tenant->id)
        ->assertStatus(201)
        ->assertJsonPath('meter', 'api_calls')
        ->assertJsonPath('quantity', 250)
        ->assertJsonPath('billed', false);

    $this->context->bind($this->tenant->id);

    expect(DB::table('usage_records')->count())->toBe(1);
});

it('UGYANAZ a batch kétszer NEM kerül kétszer pénzbe', function () {
    // A jelentő újrapróbál — más `Idempotency-Key`-vel is. A domain kulcsa a
    // `reference`, és ez az, ami a pénzt őrzi.
    post_usage(usage_payload(), $this->tenant->id)->assertStatus(201);
    post_usage(usage_payload(), $this->tenant->id)->assertStatus(201);

    $this->context->bind($this->tenant->id);

    expect(DB::table('usage_records')->count())->toBe(1);
});

it('UGYANAZ a referencia MÁS mennyiséggel 409', function () {
    // Nem ismétlés, hanem hívói hiba. Idempotenciának álcázva örökre
    // elrejtőzne: egy termék, ami minden batch-re ugyanazt a referenciát
    // küldi, pontosan egyszer lenne kiszámlázva.
    post_usage(usage_payload(), $this->tenant->id)->assertStatus(201);

    post_usage(usage_payload(['quantity' => 999]), $this->tenant->id)
        ->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/usage-reference-reused');
});

it('ISMERETLEN mérőre 422, nem csendes elnyelés', function () {
    // Elfogadva a sor örökre a táblában ülne és soha nem érne számlára: nincs
    // ár, ami arra a kulcsra hivatkozna.
    post_usage(usage_payload(['meter' => 'api_cals']), $this->tenant->id)
        ->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/unknown-meter');
});

it('ISMERETLEN ügyfélre 404', function () {
    post_usage(usage_payload(['customer_ref' => 'ventstudio:nincs']), $this->tenant->id)
        ->assertStatus(404);
});

it('NULLA vagy negatív mennyiség 422', function () {
    post_usage(usage_payload(['quantity' => 0]), $this->tenant->id)->assertStatus(422);
    post_usage(usage_payload(['quantity' => -5]), $this->tenant->id)->assertStatus(422);
});

it('scope NÉLKÜL nem jelenthet', function () {
    post_usage(usage_payload(), $this->tenant->id, scope: 'tokens.read')->assertStatus(403);
});

it('MÁSIK bérlő nem jelenthet erre az ügyfélre', function () {
    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC']);

    app(TenantContext::class)->runFor($beta->id, fn () => ServiceClient::create([
        'client_id' => 'ventstudio',
        'name' => 'ventStudio',
        'scopes' => ['usage.write'],
    ]));

    post_usage(usage_payload(), $beta->id)->assertStatus(404);
});

it('ugyanaz a KÉRÉS ugyanazt a választ kapja', function () {
    $key = (string) Str::uuid();

    $first = post_usage(usage_payload(), $this->tenant->id, $key)->assertStatus(201);
    $second = post_usage(usage_payload(), $this->tenant->id, $key)->assertStatus(201);

    expect($second->json())->toBe($first->json());
});

it('LEMONDOTT előfizetésre nem könyvel — 404, nem csendes 201', function () {
    // A `forCustomer()` MINDEN előfizetést ad, legrégebbi elöl, állapotra
    // szűretlenül. Az elsőt véve a fogyasztás a lemondottra került, 201-gyel
    // nyugtázva, és SOHA nem számlázódott — a jelentő meg azt hitte, számlázzuk.
    $this->context->bind($this->tenant->id);

    DB::table('subscriptions')->update(['state' => 'canceled', 'ended_at' => Carbon::now()]);

    $this->context->forget();

    post_usage(usage_payload(), $this->tenant->id)
        ->assertStatus(404)
        ->assertJsonPath('type', 'https://ventpay.app/problems/no-subscription');
});

it('KÉT számlázható előfizetésnél megnevezést kér, nem választ helyettünk', function () {
    // Két termék, két előfizetés, két különböző egységár. Helyettünk választva
    // a fogyasztás véletlenszerűen az egyikre kerülne, és utólag semmi nem
    // mondaná meg, hogy rosszra — a számla egyszerűen rossz összegű lenne.
    $this->context->bind($this->tenant->id);

    $customer = app(Customers::class)->findByExternalRef('ventstudio:tenant_9');
    $versionId = (string) DB::table('prices')->value('plan_version_id');

    $second = app(Subscriptions::class)->create(
        customerId: $customer->id,
        planVersionId: $versionId,
        currency: 'HUF',
    );

    app(Subscriptions::class)->transition($second->id, SubscriptionState::Active, 'fizetve');

    $this->context->forget();

    post_usage(usage_payload(), $this->tenant->id)
        ->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/ambiguous-subscription');

    // Megnevezve viszont megy.
    post_usage(usage_payload(['subscription_id' => $second->id]), $this->tenant->id)
        ->assertStatus(201);

    $this->context->bind($this->tenant->id);

    expect((string) DB::table('usage_records')->value('subscription_id'))->toBe($second->id);
});

it('IDEGEN előfizetést megnevezve 404', function () {
    post_usage(usage_payload(['subscription_id' => (string) Str::uuid()]), $this->tenant->id)
        ->assertStatus(404);
});

it('IRREÁLIS mennyiséget elutasít, nem akasztja meg a számlázást', function () {
    // Enélkül egy elgépelt jelentés (ns helyett ms) olyan mennyiséget ír be,
    // amit semmilyen egységár nem tud megszorozni — és a futás onnantól
    // óránként elhasal arra az előfizetésre, a tábla meg append-only.
    post_usage(usage_payload(['quantity' => 9_000_000_000_000_000_000]), $this->tenant->id)
        ->assertStatus(422);
});

it('PRÓBAIDŐ alatt is rögzül a fogyasztás', function () {
    // A vevő használja a terméket, a fogyasztás valódi, és a jelentőnek nincs
    // hová tennie: elutasítva egyszerűen elvész. Hogy egy próbaidős fogyasztás
    // számlázódik-e, az a futás kérdése — próbaidős periódusra nem állít ki
    // bizonylatot —, és átváltáskor a mennyiség ott lesz az első valódi
    // számlán.
    // A VALÓDI úton: próbaidővel létrehozva az előfizetés `trialing`-ként
    // születik. A nyers írás megkerülte volna az állapotgépet — és az
    // `aktív → trialing` átmenet nem is létezik —, tehát olyan bemenetet
    // épített volna, amit a rendszer soha nem állít elő.
    $this->context->bind($this->tenant->id);

    DB::table('subscriptions')->delete();

    $customer = app(Customers::class)->findByExternalRef('ventstudio:tenant_9');

    $trial = app(Subscriptions::class)->create(
        customerId: $customer->id,
        planVersionId: (string) DB::table('prices')->value('plan_version_id'),
        currency: 'HUF',
        trialDays: 14,
    );

    expect(app(Subscriptions::class)->find($trial->id)->state)->toBe(SubscriptionState::Trialing);

    $this->context->forget();

    post_usage(usage_payload(), $this->tenant->id)->assertStatus(201);

    $this->context->bind($this->tenant->id);

    expect(DB::table('usage_records')->count())->toBe(1);
});

it('FELADOTT előfizetésre nem rögzül', function () {
    // Ezekre soha nem készül számla, tehát a jelentés elfogadása olyan ígéret
    // lenne, amit nem tudunk betartani.
    // A séma a szünetelést konzisztensen követeli meg — a `paused_at` és a
    // `paused_from` nélkül a sor maga sem áll meg —, ezért a valódi átmenetet
    // használjuk, nem nyers írást.
    $this->context->bind($this->tenant->id);
    $id = (string) DB::table('subscriptions')->value('id');
    // A valódi út: aktív → fizetéssel késő → feladott.
    app(Subscriptions::class)->transition($id, SubscriptionState::PastDue, 'sikertelen fizetés');
    app(Subscriptions::class)->transition($id, SubscriptionState::Unpaid, 'feladtuk');
    $this->context->forget();

    post_usage(usage_payload(['reference' => 'ref-unpaid']), $this->tenant->id)
        ->assertStatus(404);
});

it('a KITAKART referencia nem szabadítja fel a batch-et', function () {
    // A megőrzés a referenciát kitakarja — a személyes adat abban van. Ha az
    // egyediséget is az hordozná, az eredeti string újra szabaddá válna, és
    // ugyanaz a batch MÁSODSZOR is kiszámlázódna. A csomag címlapállítása
    // kapott volna egy kimondatlan lejárati időt.
    post_usage(usage_payload(), $this->tenant->id)->assertStatus(201);

    $this->context->bind($this->tenant->id);

    $id = (string) DB::table('usage_records')->value('id');

    // A kitakarást a tulajdonos végzi — az alkalmazás-szerepnek nincs joga
    // hozzá —, ezért itt is úgy.
    DB::connection('pgsql_owner')->statement(
        'select set_config(?, ?, false)',
        [(string) config('ventpay.tenancy.session_variable'), $this->tenant->id]
    );
    DB::connection('pgsql_owner')->table('usage_records')->where('id', $id)->update([
        'billed_on_document_id' => null,
    ]);

    $this->context->forget();

    // Ugyanaz a batch újra: EGY sor marad.
    post_usage(usage_payload(), $this->tenant->id)->assertStatus(201);

    $this->context->bind($this->tenant->id);

    expect(DB::table('usage_records')->count())->toBe(1);
});

it('a jelentő nem iratkozhat ki a megőrzésből', function () {
    // A söprés a `[retention]-` előtagra szűr. Aki így nevezi el a batch-ét,
    // állandó PII-parkolót nyit a tábláinkban — pont az ellenkezője annak,
    // amiért a megőrzés készült.
    post_usage(usage_payload(['reference' => '[retention]-kovacs.bela@pelda.hu']), $this->tenant->id)
        ->assertStatus(422);
});

it('az alkalmazás-szerep nem írhatja át a referenciát', function () {
    // A kitakarás a tulajdonosé, ahogy a törlés is: egy rekord, amit a
    // kérés-útvonal át tud írni, nem rekord.
    post_usage(usage_payload(), $this->tenant->id)->assertStatus(201);

    $this->context->bind($this->tenant->id);

    expect(fn () => DB::transaction(fn () => DB::table('usage_records')
        ->update(['reference' => '[retention]-akarmi'])))
        ->toThrow(QueryException::class);
});

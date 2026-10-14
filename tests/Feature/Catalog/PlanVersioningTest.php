<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\PlanVersionNotPublishable;
use App\Modules\Catalog\Domain\PlanVersionPublished;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\Pricing\Tier;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A grandfathering azon áll, hogy egy kiadott verzió sorai nem változnak. Ez
 * nem alkalmazáslogikai ígéret: aki nyers SQL-lel vagy egy adatmigrációval
 * átírná az árat, visszamenőleg írná át azt, amiben az ügyfél megállapodott.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->catalogue = app(Catalogue::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->huf = new Currency('HUF', 0);
    $this->eur = new Currency('EUR', 2);

    $this->plan = $this->catalogue->createPlan(productKey: 'ventstudio', planKey: 'pro', name: 'Pro');
});

it('a kiadott verzió ársorát nem lehet átírni', function () {
    $version = $this->catalogue->draftVersion($this->plan->id);
    $this->catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $this->catalogue->publish($version->id);

    expect(fn () => DB::update('update prices set amount_minor = 1 where plan_version_id = ?', [$version->id]))
        ->toThrow(QueryException::class);
});

it('a kiadott verzió árát törölni sem lehet', function () {
    $version = $this->catalogue->draftVersion($this->plan->id);
    $this->catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $this->catalogue->publish($version->id);

    expect(fn () => DB::delete('delete from prices where plan_version_id = ?', [$version->id]))
        ->toThrow(QueryException::class);
});

it('kiadott verzióhoz új árat sem lehet fűzni', function () {
    // Egy utólag hozzáadott deviza ugyanúgy megváltoztatja, mit jelent a
    // verzió, mint egy átírt összeg.
    $version = $this->catalogue->draftVersion($this->plan->id);
    $this->catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $this->catalogue->publish($version->id);

    expect(fn () => $this->catalogue->addPrice(
        $version->id, $this->eur, 'month', PricingModel::Flat, Money::of(2_900, $this->eur)
    ))->toThrow(PlanVersionPublished::class);
});

it('a kiadott verziót nem lehet visszavonni piszkozatba', function () {
    $version = $this->catalogue->draftVersion($this->plan->id);
    $this->catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $this->catalogue->publish($version->id);

    expect(fn () => DB::update('update plan_versions set published_at = null where id = ?', [$version->id]))
        ->toThrow(QueryException::class);
});

it('a piszkozat még szabadon alakítható', function () {
    $version = $this->catalogue->draftVersion($this->plan->id);
    $price = $this->catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));

    DB::update('update prices set amount_minor = 12900 where id = ?', [$price->id]);

    expect((int) DB::table('prices')->where('id', $price->id)->value('amount_minor'))->toBe(12_900);
});

it('árat kiadatlan verzió nélkül nem lehet felvenni', function () {
    expect(fn () => $this->catalogue->addPrice(
        (string) Str::uuid(), $this->huf, 'month', PricingModel::Flat, Money::of(1, $this->huf)
    ))->toThrow(InvalidArgumentException::class);
});

it('egy verzión egy deviza és egy periódus egyszer szerepel', function () {
    $version = $this->catalogue->draftVersion($this->plan->id);
    $this->catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));

    expect(fn () => $this->catalogue->addPrice(
        $version->id, $this->huf, 'month', PricingModel::Flat, Money::of(9_900, $this->huf)
    ))->toThrow(QueryException::class);
});

it('devizánként külön sor áll, nem átváltás', function () {
    // A katalógus per-deviza árat tart (spec 7.4). Az EUR ár nem a HUF ár
    // árfolyamon átszámolt mása.
    $version = $this->catalogue->draftVersion($this->plan->id);
    $this->catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $this->catalogue->addPrice($version->id, $this->eur, 'month', PricingModel::Flat, Money::of(2_900, $this->eur));
    $this->catalogue->publish($version->id);

    expect($this->catalogue->priceFor($version->id, 'HUF', 'month')->amount->amountMinor)->toBe(11_900)
        ->and($this->catalogue->priceFor($version->id, 'EUR', 'month')->amount->amountMinor)->toBe(2_900);
});

it('nem létező devizára nincs ár, és ezt kimondja', function () {
    $version = $this->catalogue->draftVersion($this->plan->id);
    $this->catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $this->catalogue->publish($version->id);

    expect(fn () => $this->catalogue->priceFor($version->id, 'USD', 'month'))
        ->toThrow(InvalidArgumentException::class);
});

it('az új verzió a régit érintetlenül hagyja', function () {
    $first = $this->catalogue->draftVersion($this->plan->id);
    $this->catalogue->addPrice($first->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $this->catalogue->publish($first->id);

    $second = $this->catalogue->draftVersion($this->plan->id);
    $this->catalogue->addPrice($second->id, $this->huf, 'month', PricingModel::Flat, Money::of(14_900, $this->huf));
    $this->catalogue->publish($second->id);

    // Ez a grandfathering alapja: egy futó előfizetés a saját verzióazonosítóját
    // őrzi, és azon a verzión ugyanaz az ár áll, mint a megkötés napján.
    expect($this->catalogue->priceFor($first->id, 'HUF', 'month')->amount->amountMinor)->toBe(11_900)
        ->and($this->catalogue->priceFor($second->id, 'HUF', 'month')->amount->amountMinor)->toBe(14_900)
        ->and($second->version)->toBe($first->version + 1);
});

it('a plan aktuális verziója a legutóbb kiadott', function () {
    $first = $this->catalogue->draftVersion($this->plan->id);
    $this->catalogue->addPrice($first->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $this->catalogue->publish($first->id);

    $draft = $this->catalogue->draftVersion($this->plan->id);

    // A piszkozat nem aktuális verzió: amíg nincs kiadva, senki nem
    // fizethet rajta.
    expect($this->catalogue->currentVersion($this->plan->id)->id)->toBe($first->id)
        ->and($draft->publishedAt)->toBeNull();
});

it('kiadatlan verzióra nem lehet árat lekérdezni', function () {
    $draft = $this->catalogue->draftVersion($this->plan->id);
    $this->catalogue->addPrice($draft->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));

    expect(fn () => $this->catalogue->priceFor($draft->id, 'HUF', 'month'))
        ->toThrow(InvalidArgumentException::class);
});

it('ár nélküli verziót nem lehet kiadni', function () {
    // Egy ár nélküli kiadott verzióra elő lehetne fizetni, és a számlázási
    // futás állna meg rajta. Állapot-konfliktus, tehát 409 — a kérésben
    // semmi nem volt hibás.
    $version = $this->catalogue->draftVersion($this->plan->id);

    expect(fn () => $this->catalogue->publish($version->id))->toThrow(PlanVersionNotPublishable::class);
});

it('sáv nélküli sávos árral sem adható ki', function () {
    // A kiadás befagyaszt: egy sáv nélküli sávos ár onnantól minden
    // lekérdezésnél hibázna, és javítani sem lehetne.
    $version = $this->catalogue->draftVersion($this->plan->id);

    DB::table('prices')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'plan_version_id' => $version->id,
        'currency' => 'HUF',
        'billing_interval' => 'month',
        'interval_count' => 1,
        'model' => 'tiered_graduated',
        'amount_minor' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => $this->catalogue->publish($version->id))->toThrow(PlanVersionNotPublishable::class);
});

it('a feature javítása nem ad új azonosítót a sornak', function () {
    // Az M4 entitlement ezekre a sorokra fog hivatkozni; egy szerkesztésnél
    // cserélt azonosító csendes adatvesztés.
    $version = $this->catalogue->draftVersion($this->plan->id);
    $this->catalogue->setFeature($version->id, 'projects', 50);

    $before = DB::table('plan_features')->where('plan_version_id', $version->id)->first();

    $this->catalogue->setFeature($version->id, 'projects', 100);

    $after = DB::table('plan_features')->where('plan_version_id', $version->id)->first();

    expect($after->id)->toBe($before->id)
        ->and($after->created_at)->toBe($before->created_at)
        ->and((int) $after->limit_value)->toBe(100);
});

it('a feature-ök a verzióhoz tartoznak, és ők adják az entitlement alapját', function () {
    $version = $this->catalogue->draftVersion($this->plan->id);
    $this->catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $this->catalogue->setFeature($version->id, 'projects', 50);
    $this->catalogue->setFeature($version->id, 'storage_gb', 100);
    $this->catalogue->setFeature($version->id, 'ai_credits', null);
    $this->catalogue->publish($version->id);

    $features = $this->catalogue->featuresFor($version->id);

    expect($features)->toHaveCount(3)
        ->and($features['projects'])->toBe(50)
        // A null a korlátlan, nem a nulla. Nulla kvótával a funkció nem
        // használható, korlátlannal pedig szabadon — a kettő ellentét.
        ->and($features['ai_credits'])->toBeNull();
});

it('a kiadott verzió feature-ét sem lehet átírni', function () {
    $version = $this->catalogue->draftVersion($this->plan->id);
    $this->catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $this->catalogue->setFeature($version->id, 'projects', 50);
    $this->catalogue->publish($version->id);

    expect(fn () => DB::update('update plan_features set limit_value = 500 where plan_version_id = ?', [$version->id]))
        ->toThrow(QueryException::class);
});

it('a katalógus tenantonként külön áll', function () {
    $version = $this->catalogue->draftVersion($this->plan->id);
    $this->catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $this->catalogue->publish($version->id);

    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]), Mode::Test);

    $this->context->bind($beta->id, Mode::Test);

    expect(fn () => $this->catalogue->priceFor($version->id, 'HUF', 'month'))
        ->toThrow(InvalidArgumentException::class);
});

it('kiadott verzió alól nem lehet kimozdítani az ársort', function () {
    // A fagyasztás nem csak az összegről szól: ha az ársort át lehet írni egy
    // piszkozat verzióra, akkor a futó előfizetés verziójáról egyszerűen
    // eltűnik az ár — hibaüzenet nélkül, és a trigger csak az új verziót
    // nézve ezt engedte.
    $published = $this->catalogue->draftVersion($this->plan->id);
    $price = $this->catalogue->addPrice($published->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $this->catalogue->publish($published->id);

    $draft = $this->catalogue->draftVersion($this->plan->id);

    // Savepointon belül: egy elbukott állítás megmérgezi a tranzakciót, és a
    // teszt utána már semmit nem tudna lekérdezni.
    expect(fn () => DB::transaction(fn () => DB::update(
        'update prices set plan_version_id = ? where id = ?',
        [$draft->id, $price->id]
    )))->toThrow(QueryException::class);

    expect((int) DB::table('prices')->where('plan_version_id', $published->id)->count())->toBe(1);
});

it('piszkozat ársorát sem lehet kiadott verzió alá tolni', function () {
    $published = $this->catalogue->draftVersion($this->plan->id);
    $this->catalogue->addPrice($published->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $this->catalogue->publish($published->id);

    $draft = $this->catalogue->draftVersion($this->plan->id);
    $draftPrice = $this->catalogue->addPrice($draft->id, $this->eur, 'month', PricingModel::Flat, Money::of(2_900, $this->eur));

    expect(fn () => DB::update(
        'update prices set plan_version_id = ? where id = ?',
        [$published->id, $draftPrice->id]
    ))->toThrow(QueryException::class);
});

it('másik tenant nem írhat ársort a mi kiadott verziónk alá', function () {
    // A hivatkozás ellenőrzése megkerüli az RLS-t, a fagyasztó trigger viszont
    // — ha a hívó jogán fut — nem látja a verziót, nulla sort olvas, és
    // engedélyez. Két dolog zárja: a triggerfüggvény security definer, és a
    // gyerektábla összetett idegen kulccsal a saját tenantjához köti a verziót.
    $version = $this->catalogue->draftVersion($this->plan->id);
    $this->catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $this->catalogue->publish($version->id);

    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]), Mode::Test);

    $this->context->bind($beta->id, Mode::Test);

    expect(fn () => DB::transaction(fn () => DB::table('prices')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $beta->id,
        'plan_version_id' => $version->id,
        'currency' => 'EUR',
        'billing_interval' => 'month',
        'interval_count' => 1,
        'model' => 'flat',
        'amount_minor' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toThrow(QueryException::class);

    $this->context->bind($this->tenant->id, Mode::Test);

    expect(DB::table('prices')->where('plan_version_id', $version->id)->count())->toBe(1);
});

it('a kiadott ár sávjának összegét sem lehet átírni', function () {
    $version = $this->catalogue->draftVersion($this->plan->id);
    $tiered = $this->catalogue->addPrice(
        $version->id, $this->huf, 'month', PricingModel::TieredGraduated,
        definition: PriceDefinition::tiered(
            PricingModel::TieredGraduated,
            $this->huf,
            [new Tier(upTo: null, unitAmountMinor: 100)],
        ),
    );
    $this->catalogue->publish($version->id);

    expect(fn () => DB::update('update price_tiers set unit_amount_minor = 1 where price_id = ?', [$tiered->id]))
        ->toThrow(QueryException::class);
});

it('a sávot nem lehet másik ár alá mozgatni', function () {
    // A korábbi teszt neve ezt ígérte, a törzse viszont az összeget írta át.
    // A mozgatás volt az első review blokkolója az árak szintjén, tehát a
    // sávokon is bizonyítani kell.
    $version = $this->catalogue->draftVersion($this->plan->id);
    $first = $this->catalogue->addPrice(
        $version->id, $this->huf, 'month', PricingModel::TieredGraduated,
        definition: PriceDefinition::tiered(PricingModel::TieredGraduated, $this->huf, [
            new Tier(upTo: null, unitAmountMinor: 100),
        ]),
    );
    $second = $this->catalogue->addPrice(
        $version->id, $this->eur, 'month', PricingModel::TieredGraduated,
        definition: PriceDefinition::tiered(PricingModel::TieredGraduated, $this->eur, [
            new Tier(upTo: null, unitAmountMinor: 10),
        ]),
    );
    $this->catalogue->publish($version->id);

    expect(fn () => DB::transaction(fn () => DB::update(
        'update price_tiers set price_id = ? where price_id = ?',
        [$second->id, $first->id]
    )))->toThrow(QueryException::class);

    expect(DB::table('price_tiers')->where('price_id', $first->id)->count())->toBe(1);
});

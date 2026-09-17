<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\Contracts\UsageRecords;
use App\Modules\Metering\Domain\UnknownMeter;
use App\Modules\Metering\Domain\UsageReferenceReused;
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
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A mérés maga: mérők, aggregáció, és ami a fogyasztást bizonyítékká teszi.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $customer = app(Customers::class)->create('Mérő Kft.')->id;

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

    $this->usage = app(UsageRecords::class);
    $this->usage->defineMeter('api_calls', unit: 'hívás');

    $subscription = app(Subscriptions::class)->create(
        customerId: $customer,
        planVersionId: $version->id,
        currency: 'HUF',
    );

    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    $this->subscriptionId = $subscription->id;
});

afterEach(fn () => Carbon::setTestNow());

function report_usage(int $quantity, string $reference, ?string $meter = null, ?Carbon $at = null): object
{
    return test()->usage->record(
        subscriptionId: test()->subscriptionId,
        meterKey: $meter ?? 'api_calls',
        quantity: $quantity,
        occurredAt: $at ?? Carbon::now(),
        reference: $reference,
    );
}

it('a mérő definiálása IDEMPOTENS', function () {
    // Egy telepítési szkript így működik: minden futásnál kimondja, mi legyen.
    $this->usage->defineMeter('api_calls', unit: 'hívás');
    $this->usage->defineMeter('api_calls', unit: 'hívás');

    expect(DB::table('meters')->where('key', 'api_calls')->count())->toBe(1);
});

it('ISMERETLEN aggregációt nem talál ki', function () {
    expect(fn () => $this->usage->defineMeter('tarhely', unit: 'GB', aggregation: 'atlag'))
        ->toThrow(InvalidArgumentException::class);
});

it('KULCS nélküli mérő nincs', function () {
    expect(fn () => $this->usage->defineMeter('  ', unit: 'db'))->toThrow(InvalidArgumentException::class);
});

it('a SUM aggregáció összead', function () {
    report_usage(10, 'a');
    report_usage(15, 'b');

    expect($this->usage->unbilledFor($this->subscriptionId)['api_calls'])->toBe(25);
});

it('a MAX aggregáció a legnagyobb egyedi leolvasást veszi', function () {
    // Mérőóra, nem számláló: a vevő a legrosszabb pillanatért fizet, nem a
    // pillanatok összegéért — csúcs-férőhely, csúcs-tárhely.
    $this->usage->defineMeter('tarhely', unit: 'GB', aggregation: 'max');

    report_usage(120, 'nap-1', 'tarhely');
    report_usage(80, 'nap-2', 'tarhely');
    report_usage(95, 'nap-3', 'tarhely');

    expect($this->usage->unbilledFor($this->subscriptionId)['tarhely'])->toBe(120);
});

it('a LAST aggregáció az utolsó MEGTÖRTÉNT leolvasást veszi, nem az utoljára érkezettet', function () {
    // Szint, nem darabszám. És a sorrend a MEGTÖRTÉNÉSÉ: egy késve beérkező
    // régi leolvasás nem írhatja felül a frissebbet.
    $this->usage->defineMeter('felhasznalok', unit: 'fő', aggregation: 'last');

    report_usage(50, 'majus-1', 'felhasznalok', Carbon::parse('2026-05-01T10:00:00+02:00'));
    report_usage(70, 'majus-20', 'felhasznalok', Carbon::parse('2026-05-20T10:00:00+02:00'));
    // KÉSVE érkezik, de RÉGEBBI.
    report_usage(30, 'majus-10', 'felhasznalok', Carbon::parse('2026-05-10T10:00:00+02:00'));

    expect($this->usage->unbilledFor($this->subscriptionId)['felhasznalok'])->toBe(70);
});

it('ISMERETLEN mérőre nem fogad jelentést', function () {
    expect(fn () => report_usage(10, 'x', 'nincs_ilyen'))->toThrow(UnknownMeter::class);
});

it('NULLA vagy negatív mennyiséget nem fogad', function () {
    expect(fn () => report_usage(0, 'nulla'))->toThrow(InvalidArgumentException::class);
    expect(fn () => report_usage(-5, 'negativ'))->toThrow(InvalidArgumentException::class);
});

it('REFERENCIA nélkül nincs jelentés', function () {
    expect(fn () => report_usage(10, '   '))->toThrow(InvalidArgumentException::class);
});

it('UGYANAZ a referencia MÁS mennyiséggel elutasítva', function () {
    report_usage(10, 'batch-1');

    expect(fn () => report_usage(11, 'batch-1'))->toThrow(UsageReferenceReused::class);
});

it('UGYANAZ a referencia MÁSIK előfizetésre elutasítva', function () {
    // Ugyanannak a bérlőnek két előfizetése: a referencia névtere a MÉRŐ, nem
    // az előfizetés — a másik mozgását visszaadva ez az előfizetés nem lenne
    // megterhelve.
    report_usage(10, 'batch-1');

    $other = app(Subscriptions::class)->create(
        customerId: app(Customers::class)->create('Másik Kft.')->id,
        planVersionId: DB::table('prices')->value('plan_version_id'),
        currency: 'HUF',
    );

    expect(fn () => $this->usage->record(
        subscriptionId: $other->id,
        meterKey: 'api_calls',
        quantity: 10,
        occurredAt: Carbon::now(),
        reference: 'batch-1',
    ))->toThrow(UsageReferenceReused::class);
});

it('az ISMÉTELT jelentés a MEGLÉVŐ sort adja vissza, nem hibát', function () {
    $first = report_usage(10, 'batch-1');
    $again = report_usage(10, 'batch-1');

    expect($again->id)->toBe($first->id)
        ->and(DB::table('usage_records')->count())->toBe(1);
});

it('a jelentés BIZONYÍTÉK: a tényeit nem lehet átírni', function () {
    $record = report_usage(10, 'batch-1');

    // Csak a számlázási hivatkozás mozdulhat; minden más az adatbázis szerint
    // sem.
    expect(fn () => DB::table('usage_records')->where('id', $record->id)->update(['quantity' => 99]))
        ->toThrow(QueryException::class);

    expect(fn () => DB::table('usage_records')->where('id', $record->id)->delete())
        ->toThrow(QueryException::class);
});

it('MÁSIK bérlő jelentése nem látszik', function () {
    report_usage(10, 'batch-1');

    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC']);

    expect($this->context->runFor($beta->id, fn (): array => $this->usage->unbilledFor($this->subscriptionId)))
        ->toBe([]);
});

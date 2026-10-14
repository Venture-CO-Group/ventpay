<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\Coupons;
use App\Modules\Catalog\Domain\Coupons\CouponDuration;
use App\Modules\Catalog\Domain\Coupons\CouponNotApplicable;
use App\Modules\Catalog\Domain\DuplicateCatalogEntry;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->coupons = app(Coupons::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->huf = new Currency('HUF', 0);
    $this->subscriptionId = (string) Str::uuid();
    $this->periodStart = Date::parse('2026-09-01T00:00:00+00:00');
});

it('a kupon kódja tenantonként egyedi', function () {
    $this->coupons->create('WELCOME', percentage: Percentage::fromPercent(20), duration: CouponDuration::Once);

    expect(fn () => $this->coupons->create('WELCOME', percentage: Percentage::fromPercent(30), duration: CouponDuration::Once))
        ->toThrow(DuplicateCatalogEntry::class);
});

it('az alkalmazás befagyasztja a feltételeket — a kupon utólagos változása nem hat rá', function () {
    // Spec 8.4: az alkalmazott kedvezmény külön rekord, mert a kupon utólag
    // változhat, az alkalmazás nem. Enélkül egy kuponszerkesztés
    // visszamenőleg írná át, miben állapodtunk meg az ügyféllel.
    $this->coupons->create('WELCOME', percentage: Percentage::fromPercent(20), duration: CouponDuration::Forever);

    $discount = $this->coupons->redeem('WELCOME', $this->subscriptionId);

    DB::table('coupons')->where('code', 'WELCOME')->update(['percent_bp' => 100]);

    $terms = $this->coupons->termsFor($this->subscriptionId);

    expect($terms)->toHaveCount(1)
        ->and($terms[0]->percentage->basisPoints)->toBe(2_000)
        ->and($discount->id)->not->toBeEmpty();
});

it('a felhasználási limitet betartja', function () {
    $this->coupons->create(
        'LIMITED',
        percentage: Percentage::fromPercent(10),
        duration: CouponDuration::Once,
        maxRedemptions: 2,
    );

    $this->coupons->redeem('LIMITED', (string) Str::uuid());
    $this->coupons->redeem('LIMITED', (string) Str::uuid());

    expect(fn () => $this->coupons->redeem('LIMITED', (string) Str::uuid()))
        ->toThrow(CouponNotApplicable::class);
});

it('a limitet a DB is őrzi, nem csak az olvasás', function () {
    // Két párhuzamos beváltás ugyanarra az utolsó helyre: a számláló
    // feltételes update-tel nő, tehát a második nem talál sort.
    $this->coupons->create(
        'LASTONE',
        percentage: Percentage::fromPercent(10),
        duration: CouponDuration::Once,
        maxRedemptions: 1,
    );

    $this->coupons->redeem('LASTONE', (string) Str::uuid());

    expect((int) DB::table('coupons')->where('code', 'LASTONE')->value('times_redeemed'))->toBe(1);

    // A számlálót kézzel visszaállítva a limit még mindig fog: a feltétel a
    // sorban van, nem a memóriában.
    expect(fn () => $this->coupons->redeem('LASTONE', (string) Str::uuid()))
        ->toThrow(CouponNotApplicable::class);
});

it('a lejárt kupont nem lehet beváltani', function () {
    $this->coupons->create(
        'EXPIRED',
        percentage: Percentage::fromPercent(10),
        duration: CouponDuration::Once,
        redeemBy: Date::now()->subDay(),
    );

    expect(fn () => $this->coupons->redeem('EXPIRED', $this->subscriptionId))
        ->toThrow(CouponNotApplicable::class);
});

it('a kikapcsolt kupont sem', function () {
    $this->coupons->create('OFF', percentage: Percentage::fromPercent(10), duration: CouponDuration::Once);
    $this->coupons->deactivate('OFF');

    expect(fn () => $this->coupons->redeem('OFF', $this->subscriptionId))
        ->toThrow(CouponNotApplicable::class);
});

it('a plan-kötött kupon más planre nem váltható be', function () {
    // Valódi plan, mert a kötés idegen kulcs: egy nem létező planre szóló
    // kupon önmagában is hiba lenne.
    $catalogue = app(Catalogue::class);
    $planId = $catalogue->createPlan('ventstudio', 'pro', 'Pro')->id;
    $otherPlanId = $catalogue->createPlan('ventstudio', 'team', 'Team')->id;

    $this->coupons->create(
        'PROONLY',
        percentage: Percentage::fromPercent(10),
        duration: CouponDuration::Once,
        planId: $planId,
    );

    expect(fn () => $this->coupons->redeem('PROONLY', $this->subscriptionId, planId: $otherPlanId))
        ->toThrow(CouponNotApplicable::class);

    expect($this->coupons->redeem('PROONLY', $this->subscriptionId, planId: $planId)->id)->not->toBeEmpty();
});

it('az összegkupon devizája a beváltáskor is számít', function () {
    $this->coupons->create('EUR10', amount: Money::of(1_000, new Currency('EUR', 2)), duration: CouponDuration::Once);

    expect(fn () => $this->coupons->redeem('EUR10', $this->subscriptionId, currency: 'HUF'))
        ->toThrow(CouponNotApplicable::class);
    expect(fn () => $this->coupons->redeem('EUR10', $this->subscriptionId, currency: 'EUR'))
        ->not->toThrow(CouponNotApplicable::class);
});

it('ismeretlen kódra nem mond igent', function () {
    expect(fn () => $this->coupons->redeem('NINCSILYEN', $this->subscriptionId))
        ->toThrow(CouponNotApplicable::class);
});

it('ugyanaz a kupon ugyanarra az előfizetésre egyszer él', function () {
    $this->coupons->create('WELCOME', percentage: Percentage::fromPercent(20), duration: CouponDuration::Forever);

    $this->coupons->redeem('WELCOME', $this->subscriptionId);

    expect(fn () => $this->coupons->redeem('WELCOME', $this->subscriptionId))
        ->toThrow(CouponNotApplicable::class);
});

it('a repeating kupon hátralévő periódusai az alkalmazásban élnek', function () {
    $this->coupons->create(
        'THREE',
        percentage: Percentage::fromPercent(10),
        duration: CouponDuration::Repeating,
        durationInPeriods: 3,
    );

    $discount = $this->coupons->redeem('THREE', $this->subscriptionId);

    expect($discount->periodsRemaining)->toBe(2);
});

it('a forever kupon hátralévő periódusa nem szám', function () {
    $this->coupons->create('FOREVER', percentage: Percentage::fromPercent(10), duration: CouponDuration::Forever);

    expect($this->coupons->redeem('FOREVER', $this->subscriptionId)->periodsRemaining)->toBeNull();
});

it('a kupon másik tenant elől rejtve marad', function () {
    $this->coupons->create('WELCOME', percentage: Percentage::fromPercent(20), duration: CouponDuration::Once);

    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]), Mode::Test);

    $this->context->bind($beta->id, Mode::Test);

    expect(fn () => $this->coupons->redeem('WELCOME', $this->subscriptionId))
        ->toThrow(CouponNotApplicable::class);
});

it('a beváltás auditsort hagy', function () {
    $this->coupons->create('WELCOME', percentage: Percentage::fromPercent(20), duration: CouponDuration::Once);
    $this->coupons->redeem('WELCOME', $this->subscriptionId);

    expect(DB::table('audit_logs')->where('resource_type', 'discount')->count())->toBe(1);
});

it('a once kupon a periódus zárása után nem jár tovább', function () {
    // A hátralévő periódusokat valaki le kell hogy számolja, különben a
    // „once" és a „forever" ugyanaz: a kedvezmény örökké tart.
    $this->coupons->create('ONCE', percentage: Percentage::fromPercent(20), duration: CouponDuration::Once);
    $this->coupons->redeem('ONCE', $this->subscriptionId);

    expect($this->coupons->termsFor($this->subscriptionId))->toHaveCount(1);

    $this->coupons->consumePeriod($this->subscriptionId, $this->periodStart);

    expect($this->coupons->termsFor($this->subscriptionId))->toBe([]);
});

it('a repeating kupon annyi periódust él, amennyit ígért', function () {
    $this->coupons->create(
        'THREE',
        percentage: Percentage::fromPercent(10),
        duration: CouponDuration::Repeating,
        durationInPeriods: 3,
    );

    $this->coupons->redeem('THREE', $this->subscriptionId);

    // Három periódusra szól: az első a beváltásé, utána még kettő. Minden
    // ciklus a saját periódusával — ugyanaz a periódus kétszer szándékosan
    // nem fogyaszt.
    foreach ([2, 1, 0] as $index => $remaining) {
        expect($this->coupons->grantsFor($this->subscriptionId)[0]->periodsRemaining)->toBe($remaining);
        $this->coupons->consumePeriod($this->subscriptionId, $this->periodStart->copy()->addMonths($index));
    }

    expect($this->coupons->grantsFor($this->subscriptionId))->toBe([]);
});

it('a forever kupont a perióduszárás nem fogyasztja', function () {
    $this->coupons->create('FOREVER', percentage: Percentage::fromPercent(15), duration: CouponDuration::Forever);
    $this->coupons->redeem('FOREVER', $this->subscriptionId);

    foreach (range(1, 5) as $month) {
        $this->coupons->consumePeriod($this->subscriptionId, $this->periodStart->copy()->addMonths($month));
    }

    expect($this->coupons->grantsFor($this->subscriptionId))->toHaveCount(1)
        ->and($this->coupons->grantsFor($this->subscriptionId)[0]->periodsRemaining)->toBeNull();
});

it('az elhasznált kedvezmény sora megmarad', function () {
    // A sor törlése elvenné annak a bizonyítékát, amiből egy korábbi számla
    // készült.
    $this->coupons->create('ONCE', percentage: Percentage::fromPercent(20), duration: CouponDuration::Once);
    $this->coupons->redeem('ONCE', $this->subscriptionId);
    $this->coupons->consumePeriod($this->subscriptionId, $this->periodStart);

    expect(DB::table('discounts')->where('subscription_id', $this->subscriptionId)->count())->toBe(1);
});

it('a kupon létrehozása és kikapcsolása is auditsort hagy', function () {
    $this->coupons->create('WELCOME', percentage: Percentage::fromPercent(20), duration: CouponDuration::Once);
    $this->coupons->deactivate('WELCOME');

    // BY `sequence`, the trail's own order. Both rows are written in one
    // request, and `now()` is frozen for a request, so they share their
    // `created_at` to the microsecond — ordering by it (as a first attempt at
    // fixing this test did) still flips one run in five, on the random id.
    // `add_audit_log_sequence` exists for exactly this.
    expect(DB::table('audit_logs')->where('resource_type', 'coupon')
        ->orderBy('sequence')->pluck('action')->all())
        ->toBe(['coupon.created', 'coupon.deactivated']);
});

it('ugyanazt a kódot nem lehet kétszer felvenni — 409, nem 500', function () {
    $this->coupons->create('WELCOME', percentage: Percentage::fromPercent(20), duration: CouponDuration::Once);

    expect(fn () => $this->coupons->create('WELCOME', percentage: Percentage::fromPercent(30), duration: CouponDuration::Once))
        ->toThrow(DuplicateCatalogEntry::class);
});

it('a deviza-kötött kupon deviza megadása nélkül sem váltható be', function () {
    // Korábban a hiányzó paraméter átengedte, és a hiba csak a számlázási
    // futásban derült volna ki.
    $this->coupons->create('EUR10', amount: Money::of(1_000, new Currency('EUR', 2)), duration: CouponDuration::Once);

    expect(fn () => $this->coupons->redeem('EUR10', $this->subscriptionId))
        ->toThrow(CouponNotApplicable::class);
});

it('a sikertelen beváltás nem használ el egy helyet a limitből', function () {
    $this->coupons->create(
        'LIMITED',
        percentage: Percentage::fromPercent(10),
        duration: CouponDuration::Once,
        maxRedemptions: 2,
    );

    $this->coupons->redeem('LIMITED', $this->subscriptionId);

    // Ugyanarra az előfizetésre másodszor: elutasítva, és a számláló nem nő.
    expect(fn () => $this->coupons->redeem('LIMITED', $this->subscriptionId))
        ->toThrow(CouponNotApplicable::class);

    expect((int) DB::table('coupons')->where('code', 'LIMITED')->value('times_redeemed'))->toBe(1);
});

it('ugyanarra a periódusra kétszer futtatva egy periódus fogy', function () {
    // A számlázási futás tervezetten újraindítható. Ha a fogyasztás a hívás
    // tényéhez kötődne, egy megszakadt és újraindított futás elvenne egy
    // periódust abból, amit az ügyfél megvásárolt — csendben, és a sorból
    // utólag nem is lenne megállapítható.
    $this->coupons->create(
        'THREE',
        percentage: Percentage::fromPercent(10),
        duration: CouponDuration::Repeating,
        durationInPeriods: 3,
    );

    $this->coupons->redeem('THREE', $this->subscriptionId);

    $this->coupons->consumePeriod($this->subscriptionId, $this->periodStart);
    $this->coupons->consumePeriod($this->subscriptionId, $this->periodStart);
    $this->coupons->consumePeriod($this->subscriptionId, $this->periodStart);

    expect($this->coupons->grantsFor($this->subscriptionId)[0]->periodsRemaining)->toBe(1);

    // A következő periódus viszont fogyaszt.
    $this->coupons->consumePeriod($this->subscriptionId, $this->periodStart->copy()->addMonth());

    expect($this->coupons->grantsFor($this->subscriptionId)[0]->periodsRemaining)->toBe(0);
});

it('a megadott kedvezmény feltételeit a DB sem engedi átírni', function () {
    // A befagyasztás eddig alkalmazásszintű volt: a `discounts` teljes UPDATE
    // jogot kap, hogy a periódusszám mozoghasson, és ugyanazzal a joggal a
    // százalék is átírható lett volna.
    $this->coupons->create('WELCOME', percentage: Percentage::fromPercent(20), duration: CouponDuration::Forever);
    $this->coupons->redeem('WELCOME', $this->subscriptionId);

    expect(fn () => DB::transaction(fn () => DB::update(
        'update discounts set percent_bp = 9000 where subscription_id = ?',
        [$this->subscriptionId]
    )))->toThrow(QueryException::class);

    expect((int) DB::table('discounts')->where('subscription_id', $this->subscriptionId)->value('percent_bp'))
        ->toBe(2_000);
});

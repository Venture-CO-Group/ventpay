<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\ChangeReason;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\PlanOfAnotherProduct;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * One running subscription per product is the checkout's rule; a plan change
 * must not be the way round it.
 */
beforeEach(function () {
    $tenant = Tenant::create(['slug' => 'hub', 'name' => 'Hub Kft.', 'timezone' => 'UTC']);
    app(TenantContext::class)->bind($tenant->id, Mode::Test);
    $eur = new Currency('EUR', 2);
    $catalogue = app(Catalogue::class);
    $version = function (string $product, string $key, int $minor) use ($catalogue, $eur): string {
        $draft = $catalogue->draftVersion($catalogue->createPlan($product, $key, ucfirst($key))->id);
        $catalogue->addPrice($draft->id, $eur, 'month', PricingModel::Flat, Money::of($minor, $eur));
        $catalogue->publish($draft->id);

        return $draft->id;
    };
    $this->mailTeam = $version('ventmail', 'team', 1_000);
    $this->mailGrowth = $version('ventmail', 'growth', 2_000);
    $taskTeam = $version('venttask', 'team', 800);

    $this->subscriptions = app(Subscriptions::class);
    $customer = app(Customers::class)->create('Kovács Bt.', null, 'venthub:1');
    $this->mail = $this->subscriptions->create($customer->id, $this->mailTeam, 'EUR');
    $this->task = $this->subscriptions->create($customer->id, $taskTeam, 'EUR');
    foreach ([$this->mail, $this->task] as $s) {
        $this->subscriptions->transition($s->id, SubscriptionState::Active, 'fizetve');
    }
});

it('egy előfizetés nem vihető át másik termék csomagjára: sem előnézetben, sem azonnal, sem ütemezve', function () {
    $phases = DB::table('subscription_phases')->count();

    expect(fn () => app(ProrationPlanner::class)->preview($this->task->id, $this->mailGrowth))->toThrow(PlanOfAnotherProduct::class)
        ->and(fn () => $this->subscriptions->changeNow($this->task->id, $this->mailGrowth, ChangeReason::Upgrade))->toThrow(PlanOfAnotherProduct::class)
        ->and(fn () => $this->subscriptions->scheduleChange($this->task->id, $this->mailGrowth))->toThrow(PlanOfAnotherProduct::class)
        ->and(DB::table('subscription_phases')->count())->toBe($phases)
        ->and(DB::table('subscription_schedules')->count())->toBe(0);
});

it('ugyanazon a terméken belül a váltás továbbra is megy', function () {
    $this->subscriptions->changeNow($this->mail->id, $this->mailGrowth, ChangeReason::Upgrade);

    expect($this->subscriptions->find($this->mail->id)->planVersionId)->toBe($this->mailGrowth);
});

<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * HUMAN-QUEUE #172 data check (v1.34.1): which subscriptions already carry a
 * quantity above one on a flat or metered price — a phase, or a pending
 * schedule that would open one. Read-only, ids and counts, no names.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $catalogue = app(Catalogue::class);
    $subscriptions = app(Subscriptions::class);
    $huf = new Currency('HUF', 0);

    $this->alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta Kft.', 'timezone' => 'UTC']);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $this->found = [];

    foreach ([$this->alpha, $this->beta] as $tenant) {
        $this->context->bind($tenant->id, Mode::Test);

        $plan = $catalogue->createPlan('venttask', 'team', 'Team');
        $flat = $catalogue->draftVersion($plan->id);
        $catalogue->addPrice($flat->id, $huf, 'month', PricingModel::Flat, Money::of(5_990, $huf));
        $catalogue->publish($flat->id);
        $seat = $catalogue->draftVersion($plan->id);
        $catalogue->addPrice($seat->id, $huf, 'month', PricingModel::PerUnit, Money::of(2_000, $huf));
        $catalogue->publish($seat->id);
        $metered = $catalogue->draftVersion($plan->id);
        $catalogue->addPrice($metered->id, $huf, 'month', PricingModel::Metered, Money::of(26, $huf), PriceDefinition::metered(Money::of(26, $huf), 'api_calls'));
        $catalogue->publish($metered->id);

        $make = function (string $version, string $name) use ($subscriptions) {
            $s = $subscriptions->create(app(Customers::class)->create($name, null, 'venttask:'.Str::slug($name))->id, $version, 'HUF');
            $subscriptions->transition($s->id, SubscriptionState::Active, 'fizetve');

            return $s->id;
        };

        // A legacy flat phase with four seats: found.
        $legacy = $make($flat->id, "Titkos Ügyfél {$tenant->slug}");
        DB::table('subscription_phases')->where('subscription_id', $legacy)->update(['quantity' => 4]);
        $this->found[] = $legacy;

        // Per-unit with seats: fine. Flat with one: fine.
        $fine = $make($seat->id, "Rendben {$tenant->slug}");
        DB::table('subscription_phases')->where('subscription_id', $fine)->update(['quantity' => 9]);
        $make($flat->id, "Egyes {$tenant->slug}");

        if ($tenant->is($this->beta)) {
            // A pending schedule onto the metered price with three: found.
            $pending = $make($seat->id, 'Ütemezett Ügyfél');
            DB::table('subscription_schedules')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'subscription_id' => $pending,
                'plan_version_id' => $metered->id, 'quantity' => 3,
                'effective_at' => now()->addMonth(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->pending = $pending;
        }
    }
});

afterEach(fn () => Carbon::setTestNow());

it('kilistázza a flat vagy mért áron egynél több darabot hordozó előfizetéseket, bérlőn át, név nélkül', function () {
    $before = DB::table('subscription_phases')->count().'/'.DB::table('subscription_schedules')->count();

    $exit = Artisan::call('ventpay:list-seat-quantity-mismatches');
    $output = Artisan::output();

    expect($exit)->toBe(0);

    foreach ($this->found as $id) {
        expect($output)->toContain($id);
    }

    expect($output)->toContain($this->pending)
        ->toContain('flat')
        ->toContain('metered')
        ->toContain('3 subscription(s)')
        ->not->toContain('Titkos')
        ->not->toContain('Ügyfél')
        ->not->toContain('Rendben');

    // Read-only.
    expect(DB::table('subscription_phases')->count().'/'.DB::table('subscription_schedules')->count())->toBe($before);
});

it('egy bérlőre szűkíthető, és tiszta adatnál ezt mondja ki', function () {
    Artisan::call('ventpay:list-seat-quantity-mismatches', ['--tenant' => $this->alpha->id]);
    $output = Artisan::output();

    expect($output)->toContain($this->found[0])
        ->not->toContain($this->found[1])
        ->toContain('1 subscription(s)');

    $this->context->bind($this->alpha->id, Mode::Test);
    DB::table('subscription_phases')->update(['quantity' => 1]);

    Artisan::call('ventpay:list-seat-quantity-mismatches', ['--tenant' => $this->alpha->id]);

    expect(Artisan::output())->toContain('No subscription carries a quantity above one on a flat or metered price.');
});

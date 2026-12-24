<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\Coupons;
use App\Modules\Catalog\Domain\Coupons\CouponDuration;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationChannel;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationDraft;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationReason;
use App\Modules\Subscriptions\Domain\Contracts\CancellationFlow;
use App\Modules\Subscriptions\Domain\Contracts\SaveOffers;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * M7.5 (ADR 0009): the admin's retention screen — the save offer and the
 * cancellation statistics, per tenant and per world. Counts only: the
 * customer's own words never reach the screen.
 */
beforeEach(function () {
    Queue::fake();
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'ret-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->other = Tenant::create(['slug' => 'ret-beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);

    $this->context = app(TenantContext::class);
    $this->context->bind($this->tenant->id, Mode::Test);

    $catalogue = app(Catalogue::class);
    $huf = new Currency('HUF', 0);
    $plan = $catalogue->createPlan('vemoa', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(9_900, $huf));
    $catalogue->publish($version->id);
    $this->planId = $plan->id;
    $this->versionId = $version->id;
    $this->couponId = app(Coupons::class)->create('MARAD20', CouponDuration::Repeating, Percentage::fromPercent(20), durationInPeriods: 3);

    $this->context->forget();

    $this->sessionAs = fn (string $role, ?string $tenantId = null): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $tenantId ?? $this->tenant->id,
    ];
    $this->post = fn (string $uri, array $body = [], string $as = 'finance', ?string $key = null) => $this
        ->withSession(($this->sessionAs)($as))
        ->withHeaders(['Idempotency-Key' => $key ?? (string) Str::uuid()])
        ->post($uri, $body);
});

it('egy ajánlatot beállít és kikapcsol: auditálva, bérlőn belül', function () {
    ($this->post)('/admin/retention/offers', ['coupon_id' => $this->couponId, 'plan_id' => $this->planId])
        ->assertRedirect('/admin/retention');

    $offer = $this->context->runFor($this->tenant->id, fn () => DB::table('save_offers')->first(), Mode::Test);
    expect($offer->coupon_id)->toBe($this->couponId)
        ->and($offer->plan_id)->toBe($this->planId)
        ->and($offer->active)->toBeTrue();
    expect($this->context->runFor($this->other->id, fn () => DB::table('save_offers')->count(), Mode::Test))->toBe(0);

    $this->withSession(($this->sessionAs)('finance'))->get('/admin/retention')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Retention')
            ->has('offers', 1)
            ->where('offers.0.coupon', 'MARAD20')
            ->where('offers.0.plan', 'Pro')
            ->where('offers.0.active', true)
            ->where('coupons.0.discount', '20%')
            ->has('reasons', 8)
            ->etc());

    ($this->post)("/admin/retention/offers/{$offer->id}/deactivate")->assertRedirect('/admin/retention');

    expect($this->context->runFor($this->tenant->id, fn () => DB::table('save_offers')->value('active'), Mode::Test))->toBeFalse();
    $actions = $this->context->runFor($this->tenant->id, fn () => DB::table('audit_logs')->where('action', 'like', 'save_offer.%')->orderBy('id')->pluck('action')->all(), Mode::Test);
    sort($actions);
    expect($actions)->toBe(['save_offer.created', 'save_offer.deactivated']);
});

it('ismeretlen kuponra 422-t ad a formnak, írás nélkül; kulcs nélkül nem ír', function () {
    ($this->post)('/admin/retention/offers', ['coupon_id' => (string) Str::uuid()])
        ->assertSessionHasErrorsIn('retention', ['coupon_id']);

    $this->flushHeaders()->withSession(($this->sessionAs)('finance'))
        ->post('/admin/retention/offers', ['coupon_id' => $this->couponId])
        ->assertStatus(400);

    expect($this->context->runFor($this->tenant->id, fn () => DB::table('save_offers')->count(), Mode::Test))->toBe(0);
});

it('a képernyő a finance szerepkörtől érhető el; a support nem írhat', function () {
    $this->withSession(($this->sessionAs)('support'))->get('/admin/retention')->assertForbidden();
    ($this->post)('/admin/retention/offers', ['coupon_id' => $this->couponId], 'support')->assertForbidden();
});

it('a statisztika okonként és havonta számol, a szabad szöveg nélkül, csak a saját világban', function () {
    $this->context->bind($this->tenant->id, Mode::Test);
    app(SaveOffers::class)->create($this->couponId, null);
    $customers = app(Customers::class);
    $subs = app(Subscriptions::class);
    $flow = app(CancellationFlow::class);

    foreach (['a', 'b', 'c'] as $i => $suffix) {
        $id = $subs->create($customers->create("Ügyfél {$suffix}", null, "vemoa:ret_{$suffix}")->id, $this->versionId, 'HUF')->id;
        $subs->transition($id, SubscriptionState::Active, 'fizetve');
        $ids[$i] = $id;
    }

    $offerId = $flow->offerFor($ids[0])?->offerId;
    $flow->acceptOffer($ids[0], (string) $offerId, new CancellationDraft(CancellationChannel::Api, CancellationReason::TooExpensive, null));
    $flow->cancel($ids[1], false, new CancellationDraft(CancellationChannel::Api, CancellationReason::TooExpensive, 'Titkos szöveg'));
    $flow->cancel($ids[2], false, new CancellationDraft(CancellationChannel::Api, null, null));
    $this->context->forget();

    $this->withSession(($this->sessionAs)('finance'))->get('/admin/retention')
        ->assertOk()
        ->assertDontSee('Titkos szöveg')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Retention')
            ->where('reasons', fn ($reasons) => collect($reasons)->pluck('count', 'code')->only(['too_expensive', 'none'])->sortKeys()->all() === ['none' => 1, 'too_expensive' => 1])
            ->has('months', 1)
            ->where('months.0.plan', 'Pro')
            ->where('months.0.cancelled', 2)
            ->where('months.0.accepted', 0)
            ->where('months.0.acceptedViaApi', 1)
            ->etc());

    // The live world of the same tenant sees none of it.
    $this->withSession(($this->sessionAs)('finance') + [AdminScope::MODE_SESSION_KEY => 'live'])->get('/admin/retention')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('months', 0)->etc());
});

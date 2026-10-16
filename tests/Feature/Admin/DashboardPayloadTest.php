<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * U4: a dashboard-payload számai — mind a backendből, formázva.
 */
beforeEach(function () {
    $this->withoutVite();
    Queue::fake();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);

    Carbon::setTestNow(Carbon::parse('2026-05-01T10:00:00Z'));

    $this->tenant = Tenant::create(['slug' => 'dash-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->huf = new Currency('HUF', 0);
    $this->eur = new Currency('EUR', 2);
    $this->customer = app(Customers::class)->create('Teszt Kft.')->id;

    $this->sessionAs = fn (string $role, ?string $tenantId = null): array => [
        RequireAdminSession::SIGNED_IN_AT => time(),
        RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $tenantId ?? $this->tenant->id,
    ];

    $this->plan = function (string $key, Money $amount): string {
        $catalogue = app(Catalogue::class);
        $plan = $catalogue->createPlan('ventstudio', $key, ucfirst($key));
        $version = $catalogue->draftVersion($plan->id);
        $catalogue->addPrice($version->id, $amount->currency, 'month', PricingModel::Flat, $amount);
        $catalogue->publish($version->id);

        return $version->id;
    };

    $this->subscribe = function (Money $amount, SubscriptionState $final = SubscriptionState::Active): string {
        $subs = app(Subscriptions::class);
        $sub = $subs->create($this->customer, ($this->plan)('p'.Str::random(5), $amount), $amount->currency->code);
        $subs->transition($sub->id, SubscriptionState::Active, 'teszt');

        if ($final !== SubscriptionState::Active) {
            $subs->transition($sub->id, $final, 'teszt');
        }

        return $sub->id;
    };

    $this->quote = fn (string $date, string $rate) => DB::table('fx_rates')->insert([
        'id' => (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => $rate, 'quote_date' => $date,
        'source' => 'mnb', 'fetched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->fmt = fn (int $minor, ?Currency $c = null): string => Money::of($minor, $c ?? $this->huf)
        ->displayIn(MoneyDisplay::requestLocale());

    $this->props = fn (string $role = 'finance', ?string $tenantId = null): array => $this->withSession(($this->sessionAs)($role, $tenantId))
        ->get('/admin')->assertOk()->viewData('page')['props'];

    // Egy havi mozgás: 05-01-jén indul 3 előfizetés + 1 régi; az egyik 05-02-n lemond.
    $this->seedMovement = function (): void {
        Carbon::setTestNow(Carbon::parse('2026-03-01T10:00:00Z'));
        ($this->subscribe)(Money::of(10_000, $this->huf));                       // régi, ablakon kívül
        Carbon::setTestNow(Carbon::parse('2026-05-01T10:00:00Z'));
        ($this->subscribe)(Money::of(10_000, $this->huf));
        ($this->subscribe)(Money::of(2_500, $this->eur));
        $canceled = ($this->subscribe)(Money::of(4_000, $this->huf));
        Carbon::setTestNow(Carbon::parse('2026-05-02T10:00:00Z'));
        app(Subscriptions::class)->transition($canceled, SubscriptionState::Canceled, 'teszt');
        ($this->quote)('2026-05-03', '380.00000000');
        ($this->quote)('2026-05-04', '400.00000000');
        Carbon::setTestNow(Carbon::parse('2026-05-04T12:00:00Z'));
    };
});

afterEach(fn () => Carbon::setTestNow());

it('a hero az MRR-t, az éves értéket és a 30 napos mozgás százalékát FORMÁZVA adja', function () {
    ($this->seedMovement)();

    $hero = ($this->props)()['hero'];

    // régi 10 000 + új HUF 10 000 + 25,00 EUR × 400 = 10 000 → 30 000
    expect($hero['mrr'])->toBe(($this->fmt)(30_000))
        ->and($hero['annual'])->toBe(($this->fmt)(360_000))
        // új 24 000 (a lemondott is új volt), churn 4 000 → nettó 20 000; kezdő 10 000 → +200.0%
        ->and($hero['delta']['display'])->toBe('+200.0%')
        ->and($hero['delta']['direction'])->toBe('up')
        ->and($hero['delta']['amount'])->toBe(($this->fmt)(20_000));
});

it('az MRR-mozgás: új és churn, forintban, a jelenlegi áron', function () {
    ($this->seedMovement)();

    $movement = ($this->props)()['movement'];

    expect($movement['new']['formatted'])->toBe(($this->fmt)(24_000))
        ->and($movement['churn']['formatted'])->toBe(($this->fmt)(4_000))
        ->and($movement['net']['formatted'])->toBe(($this->fmt)(20_000))
        ->and($movement['unconvertible'])->toBe([])
        ->and($movement)->not->toHaveKeys(['expansion', 'contraction']);
});

it('az üres bérlőn nincs százalék — null, nem kitalált nulla', function () {
    $props = ($this->props)();

    expect($props['hero']['delta'])->toBeNull()
        ->and($props['currencies'])->toBe([])
        ->and($props['fx']['alerts'])->toBe([]);
});

it('a devizakártya a forint-egyenértéket és a jegyzés dátumát adja', function () {
    ($this->seedMovement)();

    $cards = collect(($this->props)()['currencies'])->keyBy('currency');

    expect($cards['EUR']['amount'])->toBe(($this->fmt)(2_500, $this->eur))
        ->and($cards['EUR']['hufEquivalent'])->toBe('≈ '.($this->fmt)(10_000))
        ->and($cards['EUR']['quoteDate'])->toBe('2026-05-04')
        ->and($cards['EUR']['stale'])->toBeFalse()
        ->and($cards['HUF']['hufEquivalent'])->toBeNull();
});

it('a napi mozgás a küszöb felett FX-riasztás, alatta nincs', function () {
    ($this->seedMovement)();

    config()->set('ventpay.fx.alert_step_basis_points', 1_000);
    expect(($this->props)()['fx']['alerts'])->toBe([]);

    config()->set('ventpay.fx.alert_step_basis_points', 500);
    $fx = ($this->props)()['fx'];

    expect($fx['stepPercent'])->toBe('5')
        ->and($fx['alerts'])->toHaveCount(1)
        ->and($fx['alerts'][0])->toMatchArray(['type' => 'move', 'currency' => 'EUR', 'movePercent' => '+5.3']);
});

it('a riasztási küszöb alapértéke 1,5% — tizedes, bázispontban, és nem a visszautasító korlát', function () {
    ($this->seedMovement)();

    // The shipped default, not a value the test sets.
    expect(config('ventpay.fx.alert_step_basis_points'))->toBe(150)
        ->and(config('ventpay.fx.max_step_percent'))->toBe(10);

    $fx = ($this->props)()['fx'];

    expect($fx['stepPercent'])->toBe('1.5')
        ->and($fx['alerts'])->toHaveCount(1);

    // 1,2% is under 1,5%: strict, integer comparison.
    config()->set('ventpay.fx.alert_step_basis_points', 600);
    expect(($this->props)()['fx']['alerts'])->toBe([]);
    config()->set('ventpay.fx.alert_step_basis_points', 530);
    expect(($this->props)()['fx']['stepPercent'])->toBe('5.3');
});

it('az ELAVULT jegyzés riasztás, a kártya jelzi, és a forint-egyenérték nincs', function () {
    ($this->seedMovement)();
    config()->set('ventpay.fx.max_stale_days', 3);
    Carbon::setTestNow(Carbon::parse('2026-05-10T12:00:00Z'));

    $props = ($this->props)();
    $card = collect($props['currencies'])->firstWhere('currency', 'EUR');

    expect($props['fx']['alerts'][0])->toMatchArray(['type' => 'stale', 'currency' => 'EUR', 'quoteDate' => '2026-05-04', 'ageDays' => 6])
        ->and($props['fx']['maxStaleDays'])->toBe(3)
        ->and($card['stale'])->toBeTrue()
        ->and($card['hufEquivalent'])->toBeNull()
        ->and($props['revenue']['unconvertible'])->toBe(['EUR']);
});

it('a jegyzés NÉLKÜLI deviza is elavultnak számít', function () {
    ($this->subscribe)(Money::of(2_500, $this->eur));

    $alerts = ($this->props)()['fx']['alerts'];

    expect($alerts)->toHaveCount(1)->and($alerts[0])->toMatchArray(['type' => 'stale', 'currency' => 'EUR', 'quoteDate' => null]);
});

it('a dunning-tölcsér az ablakon belül indult folyamatokat számolja, állapotonként', function () {
    $insert = function (string $state, Carbon $startedAt, bool $attempt) {
        $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
        $document = DB::table('billing_documents')->where('id', $documentId)->first();
        $id = (string) Str::uuid();
        $open = in_array($state, ['active', 'awaiting_customer'], true);

        DB::table('dunning_processes')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
            'subscription_id' => $document->subscription_id, 'customer_id' => $document->customer_id,
            'state' => $state, 'attempts' => $attempt ? 2 : 0, 'started_at' => $startedAt,
            'next_attempt_at' => $state === 'active' ? $startedAt->copy()->addDays(5) : null,
            'ended_at' => $open ? null : $startedAt->copy()->addDays(3), 'ended_reason' => $open ? null : 'schedule_spent',
            'created_at' => $startedAt, 'updated_at' => $startedAt,
        ]);

        if ($attempt) {
            foreach ([1, 2] as $n) {
                DB::table('dunning_attempts')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'dunning_process_id' => $id,
                    'attempt' => $n, 'scheduled_for' => $startedAt, 'attempted_at' => $startedAt, 'outcome' => 'failed',
                    'failure_code' => 'declined', 'created_at' => $startedAt, 'updated_at' => $startedAt,
                ]);
            }
        }
    };

    Carbon::setTestNow(Carbon::parse('2026-05-20T12:00:00Z'));
    $in = Carbon::parse('2026-05-10T10:00:00Z');
    $insert('recovered', $in, true);
    $insert('exhausted', $in, true);
    $insert('active', $in, false);
    $insert('active', Carbon::parse('2026-03-01T10:00:00Z'), true); // ablakon kívül

    $dunning = ($this->props)()['dunning'];
    $stages = collect($dunning['stages'])->pluck('count', 'key');

    expect($stages->all())->toBe(['entered' => 3, 'retried' => 2, 'recovered' => 1, 'inProgress' => 1, 'exhausted' => 1])
        ->and($dunning['recoveryPercent'])->toBe(33);
});

it('a bevétel-vonal 30 napos, nullákkal kitöltve, és a könyvelt bevételt adja', function () {
    Carbon::setTestNow(Carbon::parse('2026-05-04T08:00:00Z'));
    $money = Money::of(5_000, $this->huf);
    app(Ledger::class)->post(new JournalEntryDraft(
        description: 'bevetel',
        currency: $this->huf,
        lines: [JournalLineDraft::debit('1100', $money, $money), JournalLineDraft::credit('4100', $money, $money)],
    ));

    $revenue = ($this->props)()['hero']['revenue'];

    expect($revenue['days'])->toHaveCount(30)
        ->and($revenue['days'][29])->toBe('2026-05-04')
        ->and($revenue['points'][29])->toBe(5_000)
        ->and(array_sum(array_slice($revenue['points'], 0, 29)))->toBe(0)
        ->and($revenue['total'])->toBe(($this->fmt)(5_000));
});

it('BÉRLŐ-scope: a másik bérlő adata sem a számokban, sem a tölcsérben nincs', function () {
    ($this->seedMovement)();

    $other = Tenant::create(['slug' => 'dash-beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);
    $props = ($this->props)('finance', $other->id);

    expect($props['hero']['mrr'])->toBe(($this->fmt)(0))
        ->and($props['movement']['new']['formatted'])->toBe(($this->fmt)(0))
        ->and($props['currencies'])->toBe([])
        ->and($props['dunning']['stages'][0]['count'])->toBe(0);
});

it('a gyorsműveletek a szerepkör szerint szűrtek — nincs link, ami 403-ra vezet', function () {
    $readonly = array_column(($this->props)('readonly')['quickActions'], 'id');
    $finance = array_column(($this->props)('finance')['quickActions'], 'id');

    expect($readonly)->toBe(['subscriptions'])
        ->and($finance)->toContain('subscriptions', 'customers', 'payments', 'coupons', 'dunning')
        ->and(collect(($this->props)('finance')['quickActions'])->every(fn ($a) => str_starts_with($a['href'], '/admin/')))->toBeTrue();
});

it('a lekérdezések száma NEM nő az adatmennyiséggel (nincs N+1)', function () {
    $count = function (): int {
        $n = 0;
        DB::listen(function () use (&$n) {
            $n++;
        });
        $this->withSession(($this->sessionAs)('finance'))->get('/admin')->assertOk();

        return $n;
    };

    ($this->subscribe)(Money::of(1_000, $this->huf));
    ($this->quote)('2026-05-01', '400.00000000');
    ($this->subscribe)(Money::of(1_000, $this->eur));
    $few = $count();

    foreach (range(1, 8) as $i) {
        ($this->subscribe)(Money::of(1_000 * $i, $this->huf));
        ($this->subscribe)(Money::of(100 * $i, $this->eur), SubscriptionState::PastDue);
    }
    $many = $count();

    expect($many)->toBe($few)->and($many)->toBeLessThan(80);
});

<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Specifikáció 18.1: a három reporting végpont, `reporting.read` scope mögött.
 *
 * Ez a felület a ventOS-é: konszolidált, csak olvasható, és minden válasza
 * megmondja, hogy a szám VÉGLEGES-e. Amíg a ledger nem hivatalos forrás, a
 * számok az üzemi táblákból jönnek — hasznosak, de nem a könyvek —, és ezt
 * olcsóbb minden válaszon kimondani, mint utólag elmagyarázni annak, aki
 * döntést hozott egyre.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    active_service_client([
        'client_id' => 'ventos',
        'name' => 'ventOS',
        'scopes' => ['reporting.read'],
    ]);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $customer = app(Customers::class)->create('Teszt Kft.')->id;

    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(11_900, $huf));
    $catalogue->publish($version->id);

    $subscription = app(Subscriptions::class)->create(
        customerId: $customer,
        planVersionId: $version->id,
        currency: 'HUF',
    );

    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'teszt');

    $this->context->forget();
});

afterEach(fn () => Carbon::setTestNow());

function reporting_token(string $tenantId, string $scope = 'reporting.read'): string
{
    return 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay',
        'azp' => 'ventos',
        'tenant_id' => $tenantId,
        'scope' => $scope,
    ]));
}

function get_report(string $uri, string $tenantId, string $scope = 'reporting.read'): TestResponse
{
    // The fixtures live in the test world, and a report reads live unless asked
    // (ADR 0004 §8) — so these ask, unless a test names the world itself.
    if (! str_contains($uri, 'livemode=')) {
        $uri .= (str_contains($uri, '?') ? '&' : '?').'livemode=false';
    }

    return test()->withHeaders(['Authorization' => 'Bearer '.reporting_token($tenantId, $scope)])
        ->getJson($uri);
}

it('a bevételi riport MRR-t és ARR-t ad', function () {
    get_report('/v1/reporting/revenue', $this->tenant->id)
        ->assertOk()
        ->assertJsonPath('monthly.HUF.amount_minor', 11_900)
        ->assertJsonPath('monthly.HUF.currency', 'HUF')
        ->assertJsonPath('annual.HUF.amount_minor', 142_800);
});

it('MINDEN válasz megmondja, hogy ELŐZETES-e', function () {
    // `LEDGER_AUTHORITATIVE=false` mellett a szám nem a könyvekből jön. Aki
    // ezt nem tudja, azt hiszi, a főkönyvet olvassa.
    expect(config('ventpay.live.ledger_authoritative'))->toBeFalse();

    foreach (['revenue', 'subscriptions', 'ledger'] as $report) {
        get_report("/v1/reporting/{$report}", $this->tenant->id)
            ->assertOk()
            ->assertJsonPath('provisional', true);
    }
});

it('az előfizetés-riport ÁLLAPOTONKÉNT számol, a nullát is kiírva', function () {
    $response = get_report('/v1/reporting/subscriptions', $this->tenant->id)->assertOk();

    expect($response->json('counts_by_state.active'))->toBe(1)
        // A nulla is ott van: egy elhagyott mező azt is jelenthetné, hogy az
        // állapot nem létezik.
        ->and($response->json('counts_by_state.canceled'))->toBe(0)
        ->and($response->json('counts_by_state'))->toHaveKey('trialing');
});

it('a ledger-riport KURZORRAL lapoz, nem offsettel', function () {
    $this->context->bind($this->tenant->id, Mode::Test);

    $money = Money::of(1_000, new Currency('HUF', 0));

    foreach (range(1, 3) as $i) {
        app(Ledger::class)->post(new JournalEntryDraft(
            description: 'tetel-'.$i,
            currency: new Currency('HUF', 0),
            lines: [
                JournalLineDraft::debit('1100', $money, $money),
                JournalLineDraft::credit('4100', $money, $money),
            ],
        ));
    }

    $this->context->forget();

    $first = get_report('/v1/reporting/ledger?limit=2', $this->tenant->id)->assertOk();

    expect($first->json())->toHaveKeys(['entries', 'next_cursor', 'trial_balance', 'balances', 'provisional'])
        ->and($first->json('entries'))->toHaveCount(2)
        ->and($first->json('entries.0.description'))->toBe('tetel-1')
        ->and($first->json('entries.0.lines.0.account'))->toBe('1100')
        ->and($first->json('entries.0.lines.0.huf_amount_minor'))->toBe(1_000)
        // A kivonat az ABLAKRA vonatkozik, nem a lapra: a három tétel
        // mindegyike benne van, pedig a lapon csak kettő van.
        ->and($first->json('trial_balance.1100.debit'))->toBe(3_000)
        ->and($first->json('balances'))->toBeTrue()
        ->and($first->json('next_cursor'))->not->toBeNull();

    $second = get_report('/v1/reporting/ledger?limit=2&cursor='.$first->json('next_cursor'), $this->tenant->id)
        ->assertOk();

    expect($second->json('entries'))->toHaveCount(1)
        ->and($second->json('entries.0.description'))->toBe('tetel-3')
        ->and($second->json('next_cursor'))->toBeNull();
});

it('IDEGEN kurzorra hibás kérés a válasz, nem 500', function () {
    // A kurzor átlátszatlan, és a lapozás helyessége azon áll, hogy innen
    // jött. Egy kitalált kurzor nem lapozhat véletlenszerű helyre, és nem is
    // dobhat 500-at: az azt üzenné, hogy nálunk romlott el valami.
    get_report('/v1/reporting/ledger?cursor=nem-innen-jott', $this->tenant->id)
        ->assertStatus(400)
        ->assertJsonPath('type', 'https://ventpay.app/problems/invalid-request');
});

it('ÍRÁSI kísérlet 405, nem 404', function () {
    // A megkülönböztetés számít: a 404 azt mondaná, „nincs ilyen végpont", és
    // egy hívó ebből azt olvassa, hogy elgépelte. A 405 azt mondja, amit
    // gondolunk: ez az erőforrás létezik, és nem írható.
    foreach (['revenue', 'subscriptions', 'ledger'] as $report) {
        test()->withHeaders(['Authorization' => 'Bearer '.reporting_token($this->tenant->id)])
            ->postJson("/v1/reporting/{$report}", [])
            ->assertStatus(405);
    }
});

it('scope NÉLKÜL nem ad riportot', function () {
    get_report('/v1/reporting/revenue', $this->tenant->id, 'entitlements.read')->assertStatus(403);
});

it('MÁSIK bérlő nem látja ezeket a számokat', function () {
    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC']);

    app(TenantContext::class)->runFor($beta->id, fn () => active_service_client([
        'client_id' => 'ventos',
        'name' => 'ventOS',
        'scopes' => ['reporting.read'],
    ]), Mode::Test);

    get_report('/v1/reporting/revenue', $beta->id)
        ->assertOk()
        ->assertJsonPath('monthly_huf.amount_minor', 0);
});

it('a riport-olvasás SEMMIT nem ír', function () {
    // Egy riport, ami ír, előbb-utóbb azt a számot mutatja, amit ő okozott.
    // A modulhatár-teszt a táblákat őrzi; ez magát a kérést méri.
    $writes = [];

    DB::listen(function ($query) use (&$writes): void {
        foreach (['insert into', 'update ', 'delete from', 'truncate'] as $verb) {
            if (str_starts_with(strtolower(trim($query->sql)), trim($verb))) {
                $writes[] = $query->sql;
            }
        }
    });

    foreach (['revenue', 'subscriptions', 'ledger'] as $report) {
        get_report("/v1/reporting/{$report}", $this->tenant->id)->assertOk();
    }

    expect($writes)->toBe([]);

    // A `DB::listen` csak a SZINKRON SQL-t látja. Egy job, ami ír — audit,
    // outbox, mérés —, `Queue::fake()` mellett zölden átmenne, élesben pedig
    // írna. A sorba tett munka is írás, csak később.
    Queue::assertNothingPushed();
});

it('a MEGFORDULT ablak 422, nem 200 nullákkal', function () {
    // Az `after:from` szabály csak a MEGADOTT `to`-t védi. Egy magányos,
    // jövőbeli `from` mellett az ablak megfordul, és minden szám szerkezetileg
    // nulla lesz — a 200 azt üzenné, hogy nem történt semmi.
    get_report('/v1/reporting/subscriptions?from=2099-01-01T00:00:00Z', $this->tenant->id)
        ->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/invalid-window');

    // A megadott, fordított pár a validáción bukik el — az is 422.
    get_report('/v1/reporting/subscriptions?from=2026-05-01T00:00:00Z&to=2026-04-01T00:00:00Z', $this->tenant->id)
        ->assertStatus(422);
});

it('a naplótétel NEM adja ki a globális sorszámot', function () {
    // A sorszám egyetlen globális számlálóból jön: két saját tétel közti rés
    // megmondja, hány tételt könyvelt közben az ÖSSZES többi bérlő. Napi
    // lekérdezéssel felrajzolható a platform teljes forgalma.
    $this->context->bind($this->tenant->id, Mode::Test);

    $money = Money::of(1_000, new Currency('HUF', 0));

    app(Ledger::class)->post(new JournalEntryDraft(
        description: 'tetel',
        currency: new Currency('HUF', 0),
        lines: [
            JournalLineDraft::debit('1100', $money, $money),
            JournalLineDraft::credit('4100', $money, $money),
        ],
    ));

    $this->context->forget();

    $entry = get_report('/v1/reporting/ledger', $this->tenant->id)->assertOk()->json('entries.0');

    expect($entry)->not->toHaveKey('sequence')
        ->and($entry)->toHaveKeys(['id', 'occurred_at', 'description', 'lines']);
});

function live_reporting_client(string $tenantId): string
{
    app(TenantContext::class)->runFor($tenantId, fn () => active_service_client([
        'client_id' => 'ventos-live', 'name' => 'ventOS (éles)', 'scopes' => ['reporting.read'], 'livemode' => true,
    ]), Mode::Test);

    return 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'ventos-live', 'tenant_id' => $tenantId, 'scope' => 'reporting.read',
    ]));
}

it('a teszt credential paraméter nélkül a saját, teszt világát kapja — a régi hívó ugyanazt látja (ADR 0004 §7, §8)', function () {
    test()->withHeaders(['Authorization' => 'Bearer '.reporting_token($this->tenant->id)])
        ->getJson('/v1/reporting/revenue')
        ->assertOk()
        ->assertHeader('Ventpay-Livemode', 'false')
        ->assertJsonPath('monthly.HUF.amount_minor', 11_900);
});

it('a teszt credential az éles riportot nem kérheti: 403', function (string $uri) {
    get_report($uri.'?livemode=true', $this->tenant->id)->assertForbidden();
})->with(['/v1/reporting/revenue', '/v1/reporting/subscriptions', '/v1/reporting/ledger']);

it('az éles credential alapból az éles világot olvassa, kérésre a tesztet', function () {
    $token = live_reporting_client($this->tenant->id);

    test()->withHeaders(['Authorization' => 'Bearer '.$token])
        ->getJson('/v1/reporting/revenue')
        ->assertOk()
        ->assertHeader('Ventpay-Livemode', 'true')
        ->assertJsonMissingPath('monthly.HUF');

    test()->withHeaders(['Authorization' => 'Bearer '.$token])
        ->getJson('/v1/reporting/revenue?livemode=false')
        ->assertOk()
        ->assertHeader('Ventpay-Livemode', 'false')
        ->assertJsonPath('monthly.HUF.amount_minor', 11_900);
});

it('értelmetlen livemode 422, nem csendes alapérték', function () {
    get_report('/v1/reporting/revenue?livemode=talan', $this->tenant->id)->assertStatus(422);
});

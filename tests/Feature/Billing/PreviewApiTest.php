<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\Coupons;
use App\Modules\Catalog\Domain\Coupons\CouponDuration;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);

    $this->alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta Kft.', 'timezone' => 'UTC']);

    foreach ([$this->alpha, $this->beta] as $tenant) {
        $this->context->bind($tenant->id, Mode::Test);
        active_service_client([
            'customer_ref_prefix' => 'ventstudio', 'client_id' => 'admin',
            'name' => 'Admin console',
            'scopes' => ['subscriptions.read', 'subscriptions.write', 'catalog.read'],
        ]);
    }

    $this->context->bind($this->alpha->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');

    $pro = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($pro->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($pro->id);

    $business = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($business->id, $huf, 'month', PricingModel::Flat, Money::of(62_000, $huf));
    $catalogue->publish($business->id);

    $this->pro = $pro->id;
    $this->business = $business->id;

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Kovács Bt.', null, 'ventstudio:kovacs')->id;
    $this->subscription = $this->subscriptions->create($customerId, $pro->id, 'HUF');
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
});

afterEach(fn () => Carbon::setTestNow());

function subscription_token(string $tenantId): string
{
    return 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay',
        'azp' => 'admin',
        'tenant_id' => $tenantId,
        'scope' => 'subscriptions.read subscriptions.write catalog.read',
    ]));
}

it('a preview végpont a két sort adja vissza, minor unitban', function () {
    $response = test()->withHeaders([
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->subscription->id}/preview", [
        'plan_version_id' => $this->business,
    ]);

    $response->assertOk()
        ->assertJsonPath('data.lines.0.kind', 'proration_credit')
        ->assertJsonPath('data.lines.0.amount.amount_minor', -16_000)
        ->assertJsonPath('data.lines.1.kind', 'proration_debit')
        ->assertJsonPath('data.lines.1.amount.amount_minor', 32_000)
        ->assertJsonPath('data.period_net.amount_minor', 16_000)
        ->assertJsonPath('data.period_net.currency', 'HUF');
});

it('a preview nem hoz létre és nem módosít semmit', function () {
    $phases = DB::table('subscription_phases')->count();
    $events = DB::table('subscription_events')->count();

    test()->withHeaders([
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->subscription->id}/preview", [
        'plan_version_id' => $this->business,
    ])->assertOk();

    // A kérés a végén elengedi a tenant-kötést, tehát innen minden lekérdezés
    // nulla sort látna — az RLS pont ezt csinálja. Vissza kell kötni ahhoz,
    // hogy a teszt egyáltalán lásson valamit.
    $this->context->bind($this->alpha->id, Mode::Test);

    expect(DB::table('subscription_phases')->count())->toBe($phases)
        ->and(DB::table('subscription_events')->count())->toBe($events);
});

it('a preview és a végrehajtott váltás ugyanazt az összeget adja', function () {
    // A packet elfogadási kritériuma: a visszaadott összeg bitre egyezik
    // azzal, amit később ténylegesen kiszámlázunk.
    $preview = test()->withHeaders([
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->subscription->id}/preview", [
        'plan_version_id' => $this->business,
    ]);

    $applied = test()->withHeaders([
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->subscription->id}/change", [
        'plan_version_id' => $this->business,
        'reason' => 'upgrade',
    ]);

    $applied->assertOk();

    expect($applied->json('data.proration'))->toBe($preview->json('data'));
});

it('idempotencia-kulcs nélkül nem fut le a váltás', function () {
    test()->withHeaders(['Authorization' => 'Bearer '.subscription_token($this->alpha->id)])
        ->postJson("/v1/subscriptions/{$this->subscription->id}/change", [
            'plan_version_id' => $this->business,
            'reason' => 'upgrade',
        ])->assertStatus(400);
});

it('másik tenant előfizetésére 404', function () {
    test()->withHeaders([
        'Authorization' => 'Bearer '.subscription_token($this->beta->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->subscription->id}/preview", [
        'plan_version_id' => $this->business,
    ])->assertNotFound();
});

it('írási jog nélkül nem lehet váltani, olvasni viszont lehet previewt', function () {
    $readOnly = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'admin', 'tenant_id' => $this->alpha->id,
        'scope' => 'subscriptions.read',
    ]));

    test()->withHeaders(['Authorization' => 'Bearer '.$readOnly, 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/v1/subscriptions/{$this->subscription->id}/change", [
            'plan_version_id' => $this->business, 'reason' => 'upgrade',
        ])->assertStatus(403);

    test()->withHeaders(['Authorization' => 'Bearer '.$readOnly, 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/v1/subscriptions/{$this->subscription->id}/preview", [
            'plan_version_id' => $this->business,
        ])->assertOk();
});

it('ismeretlen plan verzióra 400-at ad, nem 500-at', function () {
    test()->withHeaders([
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->subscription->id}/preview", [
        'plan_version_id' => (string) Str::uuid(),
    ])->assertStatus(400);
});

it('a válasz sosem tartalmaz tizedes összeget', function () {
    $response = test()->withHeaders([
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->subscription->id}/preview", [
        'plan_version_id' => $this->business,
    ]);

    expect(json_encode($response->json()))->not->toContain('.00')
        ->and($response->json('data.lines.0.amount'))->toHaveKeys(['amount_minor', 'currency']);
});

it('a válasz mezőnevei megmondják, mit jelentenek — a /v1 befagy', function () {
    // A `net` és a `days` két különböző dolgot is jelenthetett, és a
    // fogyasztó app a rosszabbikat választotta volna: „most ennyit vonunk le"
    // a periódus egészének nettója helyett, és eltelt napok a hátralévők
    // helyett. Átnevezni később nem lehet, tehát most kell.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $response = test()->withHeaders([
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->subscription->id}/preview", [
        'plan_version_id' => $this->business,
    ]);

    $response->assertOk()
        ->assertJsonStructure(['data' => ['lines' => [['remaining_days']], 'period_net']])
        ->assertJsonMissingPath('data.net')
        ->assertJsonMissingPath('data.lines.0.days');
});

it('a válasz kimondja, hogy listaáron számol, és hogy vonatkozik-e rá kedvezmény', function () {
    // Az arányosítás a katalógus listaárából dolgozik — a spec 10.3 szerint a
    // kedvezmény külön dokumentumsor, nem módosított egységár. Ez így helyes,
    // de egy 50%-os kuponnal élő előfizetésnél a `period_net` kétszerese
    // annak, amit a vevő ténylegesen fizet. A válasznak ezt ki kell mondania,
    // különben a fogyasztó app a rossz számot írja ki a vevőnek.
    $response = test()->withHeaders([
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->subscription->id}/preview", [
        'plan_version_id' => $this->business,
    ]);

    $response->assertOk()
        ->assertJsonPath('data.amount_basis', 'list_price_before_discounts')
        ->assertJsonPath('data.discounts_apply', false);
});

it('rossz alakú azonosítóra 404, nem 500 — és a lekérdezés nem kerül logba', function () {
    // A uuid-oszlopra írt szemét a Postgresnél `QueryException`, ami 500-ként
    // ér a hívóhoz, és a statementet a behelyettesített paraméterekkel viszi
    // a logba. A helyes válasz ugyanaz a 404, amit egy idegen tenant valódi
    // azonosítója kap — így a válasz nem árulja el, mi létezik máshol.
    $response = test()->withHeaders([
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson('/v1/subscriptions/not-a-uuid/preview', [
        'plan_version_id' => $this->business,
    ]);

    $response->assertNotFound();
});

it('a rossz alakú azonosító a /change végponton is 404', function () {
    $response = test()->withHeaders([
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson('/v1/subscriptions/../../etc/passwd/change', [
        'plan_version_id' => $this->business,
        'reason' => 'customer_request',
    ]);

    expect($response->status())->toBeIn([404, 405]);
});

it('élő kedvezménynél kimondja, hogy a period_net nem a fizetendő összeg', function () {
    // Az arányosítás listaárból számol (spec 10.3: a kedvezmény külön sor).
    // Egy 50%-os kuponnál a `period_net` kétszerese a valóban fizetendőnek —
    // és ma nincs végpont, ahonnan a helyes összeg megkapható lenne. A válasz
    // ezért csak annyit mond, hogy ne ezt írja ki a fogyasztó app.
    app(Coupons::class)->create(
        code: 'FELE',
        duration: CouponDuration::Forever,
        percentage: Percentage::ofBasisPoints(5_000),
    );

    app(Coupons::class)->redeem('FELE', $this->subscription->id);

    $response = test()->withHeaders([
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->subscription->id}/preview", [
        'plan_version_id' => $this->business,
    ]);

    $response->assertOk()
        ->assertJsonPath('data.discounts_apply', true)
        ->assertJsonPath('data.amount_basis', 'list_price_before_discounts');
});

it('mennyiség nélkül a preview és a /change ugyanazt a négy számot adja — tíz licencen', function () {
    // Az elhagyott `quantity` a preview-n „amennyi most van"-t jelentett, a
    // `/change`-en „egy"-et. Egy tízfős előfizetés Business-re váltásakor a
    // preview +160 000 nettót mutatott, a `/change` −128 000-et rögzített —
    // 288 000 HUF elmozdulás —, és a vevő kilenc licencet némán elvesztett.
    //
    // Férőhelyes árakon (v1.34.1, HUMAN-QUEUE #172): flat ár nem hordoz tíz
    // licencet, a váltás oda darabszám nélkül 422. Ugyanazok az összegek.
    $catalogue = app(Catalogue::class);
    $huf = new Currency('HUF', 0);
    $seatPlan = $catalogue->createPlan('ventstudio', 'team', 'Team');
    $seatPro = $catalogue->draftVersion($seatPlan->id);
    $catalogue->addPrice($seatPro->id, $huf, 'month', PricingModel::PerUnit, Money::of(31_000, $huf));
    $catalogue->publish($seatPro->id);
    $seatBusiness = $catalogue->draftVersion($seatPlan->id);
    $catalogue->addPrice($seatBusiness->id, $huf, 'month', PricingModel::PerUnit, Money::of(62_000, $huf));
    $catalogue->publish($seatBusiness->id);
    $this->business = $seatBusiness->id;

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
    $this->subscription = $this->subscriptions->create(
        app(Customers::class)->create('Tízfős Bt.', null, 'ventstudio:tizfos')->id, $seatPro->id, 'HUF', quantity: 10,
    );
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'fizetve');
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $headers = fn (): array => [
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ];

    $preview = test()->withHeaders($headers())
        ->postJson("/v1/subscriptions/{$this->subscription->id}/preview", [
            'plan_version_id' => $this->business,
        ]);

    $changed = test()->withHeaders($headers())
        ->postJson("/v1/subscriptions/{$this->subscription->id}/change", [
            'plan_version_id' => $this->business,
            'reason' => 'upgrade',
            'note' => 'váltás mennyiség megadása nélkül',
        ]);

    $preview->assertOk();
    $changed->assertOk();

    // A kérés a `finally` ágban elengedi a tenant kötést, tehát utána az RLS
    // mögött nulla sort látnánk.
    app(TenantContext::class)->bind($this->alpha->id, Mode::Test);

    $amounts = fn (array $lines): array => array_map(fn (array $line): int => $line['amount']['amount_minor'], $lines);

    expect($amounts($preview->json('data.lines')))
        ->toBe($amounts($changed->json('data.proration.lines')))
        ->toBe([-160_000, 320_000])
        // És a licencek megmaradtak.
        ->and((int) DB::table('subscription_items')
            ->where('subscription_id', $this->subscription->id)
            ->value('quantity'))->toBe(10);
});

it('a válasz a rögzítés periódusáról felel, akkor is, ha közben gördül a periódus', function () {
    // A `/change` a választ az írás UTÁN olvassa vissza. Periódus nélkül egy
    // közbeeső `advancePeriod()` azt eredményezné, hogy a válasz a KÖVETKEZŐ
    // periódusról felel — üres sorlistával, egy épp rögzített, pénzbe kerülő
    // váltásra.
    $rolled = false;

    DB::beforeExecuting(function (string $query) use (&$rolled): void {
        // A váltás megírása után, a visszaolvasás előtt.
        if ($rolled || ! str_contains($query, 'insert into "subscription_phases"')) {
            return;
        }

        $rolled = true;
    });

    DB::listen(function ($query) use (&$rolled): void {
        if (! $rolled || ! str_contains($query->sql, 'insert into "subscription_phases"')) {
            return;
        }

        $rolled = false;
        app(Subscriptions::class)->advancePeriod($this->subscription->id);
    });

    $response = test()->withHeaders([
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->subscription->id}/change", [
        'plan_version_id' => $this->business,
        'reason' => 'upgrade',
        'note' => 'félidei váltás, közben gördül a periódus',
    ]);

    $response->assertOk();

    $amounts = array_map(
        fn (array $line): int => $line['amount']['amount_minor'],
        $response->json('data.proration.lines')
    );

    // A rögzítés periódusának arányosítása, nem a következőé.
    expect($amounts)->toBe([-16_000, 32_000]);
});

it('a tiszta darabszám-váltást a preview sem árazza be, ha a /change elutasítja', function () {
    // A preview nem nézte, hogy a verzió változik-e: egy jelenlegi verzióra
    // küldött, csak darabszámot módosító kérésre 200-at és valódi összeget
    // adott, a `/change` ugyanarra 400-at. A vevő kapott egy számot, amire
    // nem tud rákattintani — pontosan az a szétcsúszás, ami ellen ez a
    // packet készült. A férőhely-váltás külön packet (BACKLOG).
    $headers = fn (): array => [
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ];

    $preview = test()->withHeaders($headers())
        ->postJson("/v1/subscriptions/{$this->subscription->id}/preview", [
            'plan_version_id' => $this->pro,
            'quantity' => 20,
        ]);

    $changed = test()->withHeaders($headers())
        ->postJson("/v1/subscriptions/{$this->subscription->id}/change", [
            'plan_version_id' => $this->pro,
            'quantity' => 20,
            'reason' => 'quantity_change',
        ]);

    // Ugyanaz a válasz mindkét végponton, nem ár az egyiken és elutasítás a
    // másikon.
    expect($preview->status())->toBe($changed->status())
        ->and($preview->status())->toBeIn([400, 422]);
});

it('kétszeri periódusgördülés mellett is 200-at ad a rögzített váltásra', function () {
    // A rögzítés utáni visszaolvasásnak soha nem szabad elutasításként
    // érkeznie egy már véglegesített váltásra. Ez a forgatókönyv méri, hogy
    // két, a kérés alatt bekövetkező periódusgördülés sem billenti át — a
    // kontroller `PeriodNotOnBoundary`-ágát maga NEM éri el (a fázis ilyenkor
    // is az őr által elfogadott ablakban marad), ezért az az ág védekező
    // redundanciaként van megjelölve, nem tesztelve.
    $rolls = 0;

    DB::listen(function ($query) use (&$rolls): void {
        if ($rolls >= 2 || ! str_contains($query->sql, 'insert into "subscription_phases"')) {
            return;
        }

        $rolls = 2;

        $subscriptions = app(Subscriptions::class);
        $subscriptions->advancePeriod($this->subscription->id);
        $subscriptions->advancePeriod($this->subscription->id);
    });

    $response = test()->withHeaders([
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->subscription->id}/change", [
        'plan_version_id' => $this->business,
        'reason' => 'upgrade',
        'note' => 'váltás két periódusgördülés közben',
    ]);

    // A váltás megtörtént, tehát a válasz nem lehet elutasítás.
    $response->assertOk()
        ->assertJsonPath('data.plan_version_id', $this->business);

    expect($rolls)->toBe(2);
});

it('az indoklás zárt listából jön, a szabad szöveg külön mezőbe', function () {
    // Tulajdonosi döntés (2026-09-13). A `reason` az előfizetés
    // eseménytörténetébe kerül, ami append-only és évekig őrzött — a szabad
    // szöveg ott nyitott csatorna a személyes adatnak, törlési út nélkül. A
    // `/v1` befagy, tehát ezt most kellett eldönteni.
    $headers = fn (): array => [
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ];

    // Szabad szöveg a `reason`-ben: elutasítva.
    test()->withHeaders($headers())
        ->postJson("/v1/subscriptions/{$this->subscription->id}/change", [
            'plan_version_id' => $this->business,
            'reason' => 'Kovács Anna telefonon kérte',
        ])
        ->assertStatus(422);

    expect(DB::table('billing_documents')->count())->toBe(0);

    // Kódolt indoklás + megjegyzés: rendben.
    test()->withHeaders($headers())
        ->postJson("/v1/subscriptions/{$this->subscription->id}/change", [
            'plan_version_id' => $this->business,
            'reason' => 'upgrade',
            'note' => 'telefonos egyeztetés után',
        ])
        ->assertOk();

    app(TenantContext::class)->bind($this->alpha->id, Mode::Test);

    $event = DB::table('subscription_events')
        ->where('subscription_id', $this->subscription->id)
        ->orderByDesc('sequence')
        ->first();

    expect($event->reason_code)->toBe('upgrade')
        ->and($event->note)->toBe('telefonos egyeztetés után');

    // És az auditsor a KÓDOT viszi, nem a megjegyzést: annak nincs törlési
    // útja, a megjegyzésnek van.
    $audit = DB::table('audit_logs')
        ->where('action', 'subscription.changed_now')
        ->where('resource_id', $this->subscription->id)
        ->first();

    expect($audit->changes)->toContain('upgrade')
        ->and($audit->changes)->not->toContain('telefonos egyeztetés');
});

it('a hívó nem mondhatja a saját váltására, hogy a rendszer csinálta', function () {
    // A `system` a rendszer saját műveleteié: az ütemezés esedékessé válása, a
    // próbaidő vége. Ha a kliens is választhatná, hamis attribúciót írna egy
    // olyan táblába, aminek nincs UPDATE joga — vagyis örökre hamisat, épp
    // abban a rekordban, ami azért van, hogy megmondja, mi történt. És a
    // `/v1` befagy: egy enum-értéket utólag kivenni breaking change.
    $response = test()->withHeaders([
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->subscription->id}/change", [
        'plan_version_id' => $this->business,
        'reason' => 'system',
    ]);

    $response->assertStatus(422);

    app(TenantContext::class)->bind($this->alpha->id, Mode::Test);

    expect(DB::table('billing_documents')->count())->toBe(0)
        ->and(DB::table('subscription_events')->where('reason_code', 'system')
            ->where('reason', 'like', 'plan changed%')->count())->toBe(0);
});

it('a megjegyzés nem szökik meg az outboxra és nem másolódik a megőrzés nélküli oszlopba', function () {
    // A zárat két mutáció is kinyitotta úgy, hogy egyetlen teszt sem mozdult:
    // a megjegyzést az outbox payloadjába írva (ami külső fogyasztóknak megy
    // ki), és a `subscription_events.reason` oszlopba fűzve (aminek NINCS
    // megőrzési szabálya). A `note` szétválasztása csak akkor ér valamit, ha
    // a szöveg tényleg ott marad, ahol a megőrzés eléri.
    test()->withHeaders([
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->subscription->id}/change", [
        'plan_version_id' => $this->business,
        'reason' => 'upgrade',
        'note' => 'Kovács Anna telefonon kérte',
    ])->assertOk();

    app(TenantContext::class)->bind($this->alpha->id, Mode::Test);

    foreach (DB::table('outbox_events')->pluck('payload') as $payload) {
        expect((string) $payload)->not->toContain('Kovács Anna');
    }

    foreach (DB::table('audit_logs')->pluck('changes') as $changes) {
        expect((string) $changes)->not->toContain('Kovács Anna');
    }

    foreach (DB::table('subscription_events')->pluck('reason') as $reason) {
        expect((string) $reason)->not->toContain('Kovács Anna');
    }

    // És pontosan egy helyen van meg — ott, ahol a megőrzés kiüríti.
    expect(DB::table('subscription_events')->where('note', 'Kovács Anna telefonon kérte')->count())
        ->toBe(1);
});

it('szünetelő előfizetésre mindkét végpont 409-et ad, ugyanazzal a problématípussal', function () {
    // A vevő ezt itt látja, és csak itt. Két különböző válasz ugyanarra a
    // helyzetre — a preview árat mond, a /change elutasít — az az alakzat,
    // amiből ennek a packetnek a hibái sorra kikerültek.
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    $headers = [
        'Authorization' => 'Bearer '.subscription_token($this->alpha->id),
        'Idempotency-Key' => (string) Str::uuid(),
    ];

    test()->withHeaders($headers)
        ->postJson("/v1/subscriptions/{$this->subscription->id}/preview", [
            'plan_version_id' => $this->business,
        ])
        ->assertStatus(409)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('type', 'https://ventpay.app/problems/subscription-paused');

    test()->withHeaders($headers)
        ->postJson("/v1/subscriptions/{$this->subscription->id}/change", [
            'plan_version_id' => $this->business,
            'reason' => 'upgrade',
        ])
        ->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/subscription-paused');
});

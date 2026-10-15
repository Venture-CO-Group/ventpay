<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\SubscriptionBrowse;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Az előfizetés-lista és a money rail (specifikáció 20.1, 20.2).
 *
 * A rail állapota az ELŐFIZETÉS állapotából származik, nem külön logikából —
 * ezt a szabály kimondja (`.claude/rules/frontend.md`), és ez a fájl az, ami
 * betartatja. Egy rail, aminek saját véleménye van, második igazságforrás
 * pont arra az egy dologra, amiért valaki ezt a képernyőt megnyitotta.
 */
beforeEach(function () {
    $this->withoutVite();

    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create([
        'slug' => 'subs-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest',
    ]);

    // A fixtúrák az alkalmazás-kapcsolaton írnak, ahol a policy él — kötetlen
    // bérlő mellett a `products` beszúrása is elhasal. Ez az RLS dolga, nem a
    // teszté: a kötés itt a valós út utánzása, nem kerülőút.
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->session = [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['admin']),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];
});

/**
 * Egy előfizetés, megadott állapotban.
 */
function subscription_in(string $tenantId, SubscriptionState $state, ?Carbon $createdAt = null): string
{
    return subscriptions_in($tenantId, $state, 1, $createdAt)[0];
}

/**
 * Több előfizetés EGY katalógus-láncon.
 *
 * A lánc (termék → plan → verzió → vevő) előfizetésenként újra felépítve
 * százas nagyságrendnél már a teszt idejének nagy részét viszi — és amit
 * mérünk, az a lapozás, nem a katalógus.
 *
 * @return list<string>
 */
function subscriptions_in(
    string $tenantId,
    SubscriptionState $state,
    int $count,
    ?Carbon $createdAt = null,
): array {
    $now = $createdAt ?? now();
    $productId = (string) Str::uuid();
    DB::table('products')->insert([
        'id' => $productId, 'tenant_id' => $tenantId, 'key' => 'p-'.Str::random(6),
        'name' => 'Teszt', 'active' => true, 'created_at' => $now, 'updated_at' => $now,
    ]);

    $planId = (string) Str::uuid();
    DB::table('plans')->insert([
        'id' => $planId, 'tenant_id' => $tenantId, 'product_id' => $productId,
        'key' => 'pl-'.Str::random(6), 'name' => 'Teszt', 'active' => true,
        'created_at' => $now, 'updated_at' => $now,
    ]);

    $versionId = (string) Str::uuid();
    DB::table('plan_versions')->insert([
        'id' => $versionId, 'tenant_id' => $tenantId, 'plan_id' => $planId, 'version' => 1,
        'effective_from' => $now, 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);

    $customerId = (string) Str::uuid();
    DB::table('customers')->insert([
        'id' => $customerId, 'tenant_id' => $tenantId, 'external_ref' => 'c-'.Str::random(6),
        'name' => 'Teszt Ügyfél', 'created_at' => $now, 'updated_at' => $now,
    ]);

    $ids = [];
    $rows = [];

    for ($i = 0; $i < $count; $i++) {
        $id = (string) Str::uuid();
        $ids[] = $id;
        $rows[] = [
            'id' => $id, 'tenant_id' => $tenantId, 'customer_id' => $customerId,
            'plan_version_id' => $versionId, 'state' => $state->value, 'currency' => 'HUF',
            'billing_interval' => 'month', 'interval_count' => 1, 'anchor_at' => $now,
            'current_period_start' => $now, 'current_period_end' => $now->copy()->addMonth(),
            // UGYANAZ a pillanat mindegyiken, ha egy hívásban jönnek: ez az,
            // ami a holtverseny-törést mérhetővé teszi.
            'created_at' => $now, 'updated_at' => $now,
        ];
    }

    DB::table('subscriptions')->insert($rows);

    return $ids;
}

it('a rail állapota az ELŐFIZETÉS állapota — nem számolt, nem küszöbölt', function () {
    // A képernyő azt küldi ki, ami a soron van. Ha valaha egy feltétel
    // kerülne közé — „past_due ÉS több mint N napja" —, ez a teszt pirosra
    // váltana, és pont ez a dolga.
    $id = subscription_in($this->tenant->id, SubscriptionState::PastDue);

    $this->withSession($this->session)
        ->get('/admin/subscriptions')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Subscriptions')
            ->where('subscriptions.0.id', $id)
            ->where('subscriptions.0.state', 'past_due')
        );
});

it('a PERIÓDUS VÉGÉN megszűnő nem külön ÁLLAPOT — a kettő külön tény', function () {
    // Egy előfizetés, ami a periódus végén megszűnik, MA MÉG AKTÍV. A kettőt
    // egy állapotba olvasztva pont az a különbség veszne el, amit valaki a
    // listán keres.
    $id = subscription_in($this->tenant->id, SubscriptionState::Active);

    DB::table('subscriptions')->where('id', $id)->update(['cancel_at_period_end' => true]);

    $this->withSession($this->session)
        ->get('/admin/subscriptions')
        ->assertInertia(fn ($page) => $page
            ->where('subscriptions.0.state', 'active')
            ->where('subscriptions.0.cancelAtPeriodEnd', true)
        );
});

it('az ÁLLAPOTRA szűrés tényleg szűr', function () {
    subscription_in($this->tenant->id, SubscriptionState::Active);
    subscription_in($this->tenant->id, SubscriptionState::Canceled);

    $this->withSession($this->session)
        ->get('/admin/subscriptions?state=canceled')
        ->assertInertia(fn ($page) => $page
            ->where('state', 'canceled')
            ->has('subscriptions', 1)
            ->where('subscriptions.0.state', 'canceled')
        );
});

it('az ISMERETLEN szűrő (U5) a sima listára visz, hibával — nem találgat', function () {
    // Az U5 óta az URL validált bemenet: az ismeretlen állapot nem „mindet
    // mutat" (az elrejtette, hogy a link rossz), hanem a sima listára irányít,
    // a hibával. Egy elavult könyvjelzőből így sem lesz megnyithatatlan képernyő.
    subscription_in($this->tenant->id, SubscriptionState::Active);

    $this->withSession($this->session)
        ->get('/admin/subscriptions?state=nincs-ilyen')
        ->assertRedirect('/admin/subscriptions')
        ->assertSessionHasErrors('state');
});

it('a lapozás KURZOROS, és nem hagy ki sort, ha közben új érkezik', function () {
    // Az offset-lapozás pont ezt veszíti el: egy közben létrejött előfizetés
    // eltolja a sorokat, és az egyik soha nem jelenik meg. Egy listánál, ami
    // azért van, hogy valaki ÉSZREVEGYEN egy előfizetést, ez az egyetlen
    // hiba, ami számít.
    $ids = [];
    for ($i = 0; $i < 3; $i++) {
        $ids[] = subscription_in(
            $this->tenant->id,
            SubscriptionState::Active,
            now()->copy()->addSeconds($i),
        );
    }

    $browse = app(SubscriptionBrowse::class);

    $first = app(TenantContext::class)->runFor(
        $this->tenant->id,
        fn () => $browse->page(limit: 2),
        Mode::Test,
    );

    expect($first->subscriptions)->toHaveCount(2)
        ->and($first->nextCursor)->not->toBeNull();

    // ÚJ ELŐFIZETÉS a két lapozás KÖZÖTT, a lista elejére.
    subscription_in($this->tenant->id, SubscriptionState::Active, now()->copy()->subHour());

    $second = app(TenantContext::class)->runFor(
        $this->tenant->id,
        fn () => $browse->page(cursor: $first->nextCursor, limit: 2),
        Mode::Test,
    );

    $firstIds = array_map(fn ($s): string => $s->id, $first->subscriptions);
    $secondIds = array_map(fn ($s): string => $s->id, $second->subscriptions);

    // NINCS ÁTFEDÉS a két lap között, és a harmadik eredeti sor MEGVAN.
    //
    // Ez a két állítás együtt az, ami az offsetet kizárja: a közbeszúrt sor
    // eltolja a számozást, tehát a második lap ISMÉTELNÉ az elsőnek egy
    // sorát. Az első alakom csak azt nézte, hogy a harmadik sor ott van-e —
    // és az offsettel is ott volt. *Egy teszt, ami mindkét megvalósításon
    // zöld, nem a megvalósítást méri.*
    expect(array_intersect($firstIds, $secondIds))->toBe(
        [],
        'Ugyanaz a sor két lapon jelent meg — ez az offset-lapozás jele.'
    );

    expect(array_merge($firstIds, $secondIds))->toContain($ids[2]);
});

it('az ELROMLOTT kurzor az elejéről kezd, nem hasal el', function (string $cursor) {
    // A kurzor egy átlátszatlan token egy URL-ben: egy csonkolt másolás vagy
    // egy elavult könyvjelző hétköznapi. Amit soha nem tehet, az az, hogy egy
    // MÁSIK lapot ad, és valaki elhiszi, hogy látta a listát.
    //
    // AZ ELSŐ ALAKJA EGYETLEN ÉRTÉKKEL MÉRT: `'ez-nem-kurzor'`. Abban `-` van,
    // ami nincs a base64 ábécében, tehát a szigorú dekódolás elbukott rajta —
    // és a teszt SOHA NEM ÉRTE EL azt az ágat, ahol a dekódolt érték tovább
    // megy az adatbázisig. Az az ág pont akkor hasalt el, és nemcsak 500-zal:
    // a Laravel a KÖTÉSEKET beleírja a kivétel üzenetébe, tehát egy újsort
    // tartalmazó kurzor idegen sorokat írt volna a production logba, amit a
    // ventSec SIEM-je olvas.
    //
    // Ezért az eset-lista mostantól VÉGIGJÁRJA a dekódolót: ami nem base64,
    // ami base64 de nem uuid, ami uuid de értelmezhetetlen időbélyeg, ami
    // újsort próbál becsempészni, és ami egyszerűen túl hosszú.
    subscription_in($this->tenant->id, SubscriptionState::Active);

    $page = app(TenantContext::class)->runFor(
        $this->tenant->id,
        fn () => app(SubscriptionBrowse::class)->page(cursor: $cursor),
        Mode::Test,
    );

    expect($page->subscriptions)->toHaveCount(1);
})->with([
    'nem base64' => 'ez-nem-kurzor',
    'base64, de se időbélyeg se uuid' => base64_encode('foo|bar'),
    'jó időbélyeg, rossz uuid' => base64_encode('2026-01-01 00:00:00|nem-uuid'),
    'jó uuid, rossz időbélyeg' => base64_encode('tegnap|0192f4a0-0000-7000-8000-000000000001'),
    'újsor a kötésben' => base64_encode(
        "2026-01-01 00:00:00\nproduction.CRITICAL: hamis sor|0192f4a0-0000-7000-8000-000000000001"
    ),
    'pipe nélkül' => base64_encode('nincs benne elvalaszto'),
    'hosszabb a plafonnál' => 'QQ'.str_repeat('A', 300),

    // AZ ELSŐ JAVÍTÁSOM EZEKET ÁTENGEDTE, és ez a sor a lecke. Csak annyit
    // kértem, hogy a `Carbon::parse` fogadja el az értéket — a `parse`
    // viszont elfogadja a `now`-t, a `tomorrow`-t, a `@0`-t és az üres
    // sztringet is, és utána a NYERS érték ment tovább az adatbázisba.
    // A Postgres a `now`-t és a `tomorrow`-t időbélyegként elfogadja (tehát
    // MÁS lapot ad, némán), a `@0`-t és az üreset pedig eldobja (tehát
    // visszajön az 500 és a logsor). Mindkét kimenetel pont az, amit a
    // blokkoló leírt, csak szűkebb bemenettel.
    'relatív időpont' => base64_encode('now|0192f4a0-0000-7000-8000-000000000001'),
    'holnap' => base64_encode('tomorrow|0192f4a0-0000-7000-8000-000000000001'),
    'unix epoch jelölés' => base64_encode('@0|0192f4a0-0000-7000-8000-000000000001'),
    'üres időbélyeg' => base64_encode('|0192f4a0-0000-7000-8000-000000000001'),
    // Az itt eredetileg álló eset a Postgres saját időbélyeg-alakja volt —
    // amit MINDKÉT implementáció helyesen kezelt, tehát a tesztsorban nem
    // mért semmit. Ez a kettő viszont pont a rést méri: a Carbon elfogadja
    // őket, a Postgres eldobja.
    'relatív kifejezés' => base64_encode(
        'first day of next month|0192f4a0-0000-7000-8000-000000000001'
    ),
    'időköz időpont helyett' => base64_encode(
        '+1 week|0192f4a0-0000-7000-8000-000000000001'
    ),

    // A MÁSODIK JAVÍTÁS IS ÁTENGEDETT KETTŐT. Mindkettő pontosan a saját
    // formátumunkban van, és a Carbon bájtra visszaadja — a Postgres viszont
    // eldobja: nulladik év nincs, és ±15:59-nél nagyobb eltolás sincs.
    'nulladik év' => base64_encode('0000-01-01T00:00:00.000000+00:00|0192f4a0-0000-7000-8000-000000000001'),
    'képtelen időzóna-eltolás' => base64_encode('2026-01-01T00:00:00.000000+99:00|0192f4a0-0000-7000-8000-000000000001'),
    'épp a határon túli eltolás' => base64_encode('2026-01-01T00:00:00.000000+16:00|0192f4a0-0000-7000-8000-000000000001'),
]);

it('a lapméret KORLÁTOZOTT — egy URL nem kérheti el az egész bázist', function () {
    // SZÁZNÉL TÖBB SOR, mert a plafon csak akkor mérhető, ha van mit levágni.
    // Az első alakom hármat hozott létre és tízezret kért — amire a plafonnal
    // és nélküle is ugyanaz a három érkezett.
    subscriptions_in($this->tenant->id, SubscriptionState::Active, 105);

    $page = app(TenantContext::class)->runFor(
        $this->tenant->id,
        fn () => app(SubscriptionBrowse::class)->page(limit: 10_000),
        Mode::Test,
    );

    // A fizetési út ugyanazon az adatbázison fut (spec 22): egy kérés nem
    // kérheti el az egész bázist.
    expect($page->subscriptions)->toHaveCount(100)
        ->and($page->nextCursor)->not->toBeNull();
});

it('AZONOS pillanatban létrejött sorok is végiglapozhatók', function () {
    // A holtverseny-törés. Két előfizetés ugyanabban a mikroszekundumban —
    // egy import, egy fixtúra, egy újrapróbálás — `created_at` szerint
    // eldönthetetlen sorrendben áll, és a kurzor vagy MEGISMÉTELNE egy sort,
    // vagy ÁTUGRANÁ. Az `id` az, ami eldönti.
    $ids = subscriptions_in($this->tenant->id, SubscriptionState::Active, 3);

    $browse = app(SubscriptionBrowse::class);
    $context = app(TenantContext::class);

    $seen = [];
    $cursor = null;

    // Egyesével, hogy minden lapváltás a holtversenyen menjen át.
    for ($i = 0; $i < 3; $i++) {
        $page = $context->runFor($this->tenant->id, fn () => $browse->page(cursor: $cursor, limit: 1), Mode::Test);

        foreach ($page->subscriptions as $subscription) {
            $seen[] = $subscription->id;
        }

        $cursor = $page->nextCursor;
    }

    sort($seen);
    sort($ids);

    expect($seen)->toBe($ids, 'Egy azonos pillanatú sor kimaradt vagy megismétlődött.');
});

it('BÉRLŐ NÉLKÜL a lista sem nullát mutat, hanem a választást kéri', function () {
    $session = [RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['admin'])];

    $this->withSession($session)
        ->get('/admin/subscriptions')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('tenant', null)->has('subscriptions', 0));
});

it('egy MÁSIK bérlő előfizetése nem jelenik meg', function () {
    subscription_in($this->tenant->id, SubscriptionState::Active);

    $beta = Tenant::create(['slug' => 'subs-beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    app(TenantContext::class)->runFor(
        $beta->id,
        fn () => subscription_in($beta->id, SubscriptionState::Active),
        Mode::Test,
    );

    $this->withSession($this->session)
        ->get('/admin/subscriptions')
        ->assertInertia(fn ($page) => $page->has('subscriptions', 1));
});

it('a kurzor VÉGIGMEGY egy query stringen, nem csak egy metódushíváson', function () {
    // A lapozást eddig CSAK a kontraktuson mértem, közvetlen hívással. Egy
    // kurzor élete viszont egy query stringben telik, és a sima base64 `+`-t
    // és `/`-t használ — egy query stringben a `+` SZÓKÖZZÉ dekódolódik.
    // Nagyjából minden tizenhatodik kurzor így csonkán érkezett volna vissza,
    // az időbélyeg nem parse-olt volna, és az olvasó némán az első lapra
    // került volna abban a hitben, hogy a másodikon jár.
    //
    // Ez a teszt azt méri, amit az a hiba elrontott volna: a második lap
    // MÁSIK sorokat hoz, HTTP-n át, ugyanúgy, ahogy egy böngésző kéri.
    subscriptions_in($this->tenant->id, SubscriptionState::Active, 3);

    $first = $this->withSession($this->session)->get('/admin/subscriptions?limit=2');
    $first->assertOk();

    $props = $first->viewData('page')['props'];
    $cursor = $props['nextCursor'];

    expect($cursor)->not->toBeNull()
        ->and($cursor)->toMatch('/^[A-Za-z0-9_-]+$/', 'A kurzor nem URL-biztos ábécében van.');

    $second = $this->withSession($this->session)
        ->get('/admin/subscriptions?limit=2&cursor='.$cursor);
    $second->assertOk();

    $firstIds = array_column($props['subscriptions'], 'id');
    $secondIds = array_column($second->viewData('page')['props']['subscriptions'], 'id');

    expect($firstIds)->toHaveCount(2)
        ->and($secondIds)->toHaveCount(1)
        ->and(array_intersect($firstIds, $secondIds))->toBe(
            [],
            'Ugyanaz a sor két lapon jelent meg — a kurzor nem élte túl a query stringet.'
        );
});

it('a kontraktus KÖTETLEN bérlő mellett semmit nem ad vissza', function () {
    // A `DatabaseSubscriptionBrowse` doksija azt mondja, hogy nincs benne
    // tenant-predikátum, MERT az alkalmazás-kapcsolaton az RLS elvégzi. Ha ez
    // egyszer nem igaz — mert valaki `BYPASSRLS`-t ad a role-nak, vagy mert a
    // policy lemarad egy migrációban —, akkor ez az osztály csendben MINDEN
    // bérlő előfizetéseit adja, és semmi más nem venné észre.
    subscriptions_in($this->tenant->id, SubscriptionState::Active, 2);

    app(TenantContext::class)->forget();

    $page = app(SubscriptionBrowse::class)->page();

    expect($page->subscriptions)->toBe([], 'Kötetlen bérlő mellett is jöttek sorok — az RLS nem fogta meg.');
});

it('az intervallum SZERKEZETKÉNT megy, nem angol mondatként', function () {
    // Az első alak `'1 month'`-ot küldött — szerveren összefűzött angol
    // szöveget egy hat nyelvre lokalizált felületre.
    subscription_in($this->tenant->id, SubscriptionState::Active);

    $row = $this->withSession($this->session)->get('/admin/subscriptions')
        ->viewData('page')['props']['subscriptions'][0];

    expect($row)->toHaveKey('intervalCount', 1)
        ->toHaveKey('intervalUnit', 'month')
        ->not->toHaveKey('interval');
});

it('egy értelmetlen lapméret az ALAPÉRTELMEZÉS, nem egysoros lap', function () {
    // `is_numeric('1e999')` igaz, `(int)` nullát ad, a padló egyre emeli —
    // egy elgépelt limit így csendben egyesével csepegtette a listát.
    subscriptions_in($this->tenant->id, SubscriptionState::Active, 3);

    $rows = $this->withSession($this->session)->get('/admin/subscriptions?limit=1e999')
        ->viewData('page')['props']['subscriptions'];

    expect($rows)->toHaveCount(3);
});

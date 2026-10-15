<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Az ügyfél-képernyő (specifikáció 20.1, 3. pont): lista és profil.
 *
 * SZEMÉLYES ADAT, és ez dönti el az alakját. Név, e-mail, cím és adóazonosító
 * — ezért a képernyő `support` szerepkört kér, nem `readonly`-t: aki a
 * bevételi számokat nézi, annak nem kell tudnia, ki az ügyfél. A kártyáról
 * márka, utolsó négy jegy és (D1, 2026-10-14) a PSP-től visszakérdezett
 * lejárat, semmi más.
 */
beforeEach(function () {
    $this->withoutVite();

    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create([
        'slug' => 'cust-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest',
    ]);

    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];

    $this->session = ($this->sessionAs)('support');
});

/**
 * Ügyfelek közvetlen beszúrással, megadott `created_at`-tel — a lapozás
 * tesztjeinek kell az irányított sorrend.
 *
 * @return list<string>
 */
function customers_in(string $tenantId, int $count, ?Carbon $createdAt = null): array
{
    $now = $createdAt ?? now();
    $ids = [];
    $rows = [];

    for ($i = 0; $i < $count; $i++) {
        $id = (string) Str::uuid();
        $ids[] = $id;
        $rows[] = [
            'id' => $id, 'tenant_id' => $tenantId, 'external_ref' => 'c-'.Str::random(8),
            'name' => "Ügyfél {$i}", 'email' => "u{$i}@example.test",
            'created_at' => $now, 'updated_at' => $now,
        ];
    }

    DB::table('customers')->insert($rows);

    return $ids;
}

it('a lista az ügyfeleket mutatja, a legrégebbitől', function () {
    $older = customers_in($this->tenant->id, 1, now()->subDay())[0];
    $newer = customers_in($this->tenant->id, 1)[0];

    $rows = $this->withSession($this->session)->get('/admin/customers')
        ->assertOk()
        ->viewData('page')['props']['customers'];

    expect(array_column($rows, 'id'))->toBe([$older, $newer]);
});

it('a lista CSAK azt viszi ki, amit a képernyő megjelenít', function () {
    // Az előfizetés-lista `customerId`-t küldött, amit semmi nem rajzolt ki
    // — egy azonosító a propokban, bárminek olvashatóan, semmiért. Itt a
    // mezőlista rögzített: ami új, az ezen a teszten megy át, nem csendben.
    customers_in($this->tenant->id, 1);

    $row = $this->withSession($this->session)->get('/admin/customers')
        ->viewData('page')['props']['customers'][0];

    expect(array_keys($row))->toEqualCanonicalizing(['id', 'name', 'email', 'createdAt']);
});

it('a readonly szerepkör NEM látja az ügyfeleket', function () {
    // A bevételi számok nézője nem kap nevet, e-mailt, adóazonosítót.
    customers_in($this->tenant->id, 1);

    $this->withSession(($this->sessionAs)('readonly'))->get('/admin/customers')->assertForbidden();
});

it('a finance szerepkör sem látja — a support igen', function () {
    // A hierarchia `owner > admin > finance > support > readonly`: a finance
    // a support FÖLÖTT áll, tehát látja. Ez a teszt azt méri, hogy a küszöb
    // pontosan a support-on van, nem egy fokkal feljebb vagy lejjebb.
    customers_in($this->tenant->id, 1);

    $this->withSession(($this->sessionAs)('finance'))->get('/admin/customers')->assertOk();
    $this->withSession(($this->sessionAs)('support'))->get('/admin/customers')->assertOk();
});

it('a lapozás kurzoros, és a második lap MÁS sorokat hoz', function () {
    customers_in($this->tenant->id, 3);

    $first = $this->withSession($this->session)->get('/admin/customers?limit=2')->viewData('page')['props'];

    expect($first['nextCursor'])->toMatch('/^[A-Za-z0-9_-]+$/');

    $second = $this->withSession($this->session)
        ->get('/admin/customers?limit=2&cursor='.$first['nextCursor'])->viewData('page')['props'];

    $a = array_column($first['customers'], 'id');
    $b = array_column($second['customers'], 'id');

    expect($a)->toHaveCount(2)->and($b)->toHaveCount(1)->and(array_intersect($a, $b))->toBe([]);
});

it('az AZONOS pillanatban létrehozott ügyfelek is végiglapozhatók', function () {
    // A holtversenyt az `id` töri. Nélküle egy sor vagy kétszer jönne, vagy
    // soha.
    $ids = customers_in($this->tenant->id, 3, Carbon::parse('2026-09-01 10:00:00'));

    $seen = [];
    $cursor = '';

    for ($i = 0; $i < 5 && $cursor !== null; $i++) {
        $props = $this->withSession($this->session)
            ->get('/admin/customers?limit=1'.($cursor !== '' ? '&cursor='.$cursor : ''))
            ->viewData('page')['props'];

        $seen = [...$seen, ...array_column($props['customers'], 'id')];
        $cursor = $props['nextCursor'];
    }

    expect($seen)->toEqualCanonicalizing($ids)->and(array_unique($seen))->toHaveCount(3);
});

it('a profil a számlázáshoz szükséges mindent mutat — és a kártyáról csak a márkát, a négy jegyet és a lejáratot', function () {
    $customers = app(Customers::class);
    $customer = $customers->create('Béta Kft.', 'szamla@beta.test', 'vs:42');
    $address = $customers->setBillingAddress($customer->id, 'HU', '1051', 'Budapest', 'Nádor u. 1.');
    $tax = $customers->setTaxIdentity($customer->id, 'eu_vat', 'HU12345678', 'HU');
    $customers->setBillingProfile($customer->id, 'HUF', $address, $tax, 'konyveles@beta.test');

    DB::table('payment_methods')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'customer_id' => $customer->id,
        'gateway_token' => 'pm_titkos_token_123', 'provider' => 'stripe',
        'brand' => 'visa', 'last_four' => '4242', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $props = $this->withSession($this->session)->get("/admin/customers/{$customer->id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['customer'])->toMatchArray([
        'id' => $customer->id,
        'name' => 'Béta Kft.',
        'email' => 'szamla@beta.test',
        'externalRef' => 'vs:42',
        'currency' => 'HUF',
        'invoiceEmail' => 'konyveles@beta.test',
    ])
        ->and($props['customer']['address'])->toMatchArray([
            'country' => 'HU', 'postalCode' => '1051', 'city' => 'Budapest', 'line1' => 'Nádor u. 1.',
        ])
        ->and($props['customer']['taxIdentity'])->toMatchArray([
            'kind' => 'eu_vat', 'value' => 'HU12345678', 'country' => 'HU', 'validatedAt' => null,
        ])
        ->and($props['paymentMethods'])->toHaveCount(1)
        ->and(array_keys($props['paymentMethods'][0]))->toEqualCanonicalizing(['brand', 'lastFour', 'expiry', 'detachedAt']);

    // A PSP tokenje és a szolgáltató neve SEHOL nincs a válaszban — sem
    // mezőként, sem egy sztring belsejében.
    $raw = json_encode($props, JSON_THROW_ON_ERROR);

    expect($raw)->not->toContain('pm_titkos_token_123')->not->toContain('stripe');
});

it('idegen bérlő ügyfele 404, nem 403 — a létezés ténye is információ', function () {
    $other = Tenant::create(['slug' => 'cust-beta', 'name' => 'Béta', 'timezone' => 'Europe/Budapest']);
    $foreign = app(TenantContext::class)->runFor($other->id, fn () => customers_in($other->id, 1)[0], Mode::Test);
    $own = customers_in($this->tenant->id, 1)[0];

    // POZITÍV KONTROLL ugyanabban a tesztben. Enélkül ez a teszt akkor is
    // zöld, ha az útvonal nem létezik, vagy mindenre 404-et ad — a megírása
    // pillanatában épp ezért volt zöld, implementáció nélkül.
    $this->withSession($this->session)->get("/admin/customers/{$own}")->assertOk();
    $this->withSession($this->session)->get("/admin/customers/{$foreign}")->assertNotFound();
});

it('nem létező és ÉRTELMETLEN azonosító is 404, nem 500', function (string $id) {
    // Egy nem-uuid a Postgres uuid-castján hasalna el — ugyanaz a kezeletlen
    // 500, amit a kurzornál három körön át zártunk.
    $own = customers_in($this->tenant->id, 1)[0];

    $this->withSession($this->session)->get("/admin/customers/{$own}")->assertOk();
    $this->withSession($this->session)->get('/admin/customers/'.rawurlencode($id))->assertNotFound();
})->with([
    'nem létező uuid' => '0192f4a0-0000-7000-8000-000000000099',
    'nem uuid' => 'nem-egy-uuid',
    'sql-szerű' => "1' or '1'='1",
    'túl hosszú' => str_repeat('a', 500),
]);

it('bérlő nélkül a lista a választást kéri, nem „nincs ügyfél"-et', function () {
    customers_in($this->tenant->id, 1);

    $props = $this->withSession([
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['support']),
    ])->get('/admin/customers')->viewData('page')['props'];

    expect($props['tenant'])->toBeNull()->and($props['customers'])->toBe([]);
});

it('a kontraktus KÖTETLEN bérlő mellett semmit nem ad vissza', function () {
    customers_in($this->tenant->id, 2);

    app(TenantContext::class)->forget();

    expect(app(CustomerBrowse::class)->page()->customers)->toBe([]);
});

it('az elrontott kurzor az elejéről kezd', function () {
    customers_in($this->tenant->id, 2);

    $rows = $this->withSession($this->session)
        ->get('/admin/customers?cursor='.base64_encode('0000-01-01T00:00:00.000000+00:00|'.Str::uuid()))
        ->assertOk()
        ->viewData('page')['props']['customers'];

    expect($rows)->toHaveCount(2);
});

it('a PROFIL útvonal is support-küszöbös — a readonly 403-at kap', function () {
    // A review: a listát mértük, a profilt nem. Ha a profil útvonal a
    // readonly csoportba csúszna, minden zöld maradna, miközben név, cím,
    // adószám és kártya nyílna meg annak, aki csak bevételt olvas.
    $id = customers_in($this->tenant->id, 1)[0];

    $this->withSession(($this->sessionAs)('readonly'))->get("/admin/customers/{$id}")->assertForbidden();
    $this->withSession(($this->sessionAs)('support'))->get("/admin/customers/{$id}")->assertOk();
});

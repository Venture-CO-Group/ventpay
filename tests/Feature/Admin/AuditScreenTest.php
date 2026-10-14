<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\AuditTrail;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Az audit-képernyő (specifikáció 20.1, 11): minden írás, ki, mikor, miből
 * mi lett.
 *
 * `admin` SZEREPKÖR, mert ez a legszélesebb rálátás a rendszerben: ügyféladat
 * változásai, connector-változások, minden. A LEGÚJABB ELÖL, mert egy audit
 * naplót az olvas, aki épp azt keresi, mi történt az imént.
 */
beforeEach(function () {
    $this->withoutVite();

    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create([
        'slug' => 'audit-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest',
    ]);

    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];

    $this->session = ($this->sessionAs)('admin');
});

/**
 * Egy auditsor KÖZVETLEN beszúrással — irányított időponttal, és olyan
 * tartalommal is, amit a mai író út már nem engedne át (mintha a tiltólista
 * bővülése előtt íródott volna).
 *
 * @param  array<string, mixed>|null  $changes
 */
function audit_row(string $tenantId, Carbon $at, string $resourceType = 'customer', ?string $resourceId = null, ?array $changes = null, ?string $id = null): string
{
    $id ??= (string) Str::uuid();

    DB::table('audit_logs')->insert([
        'id' => $id, 'tenant_id' => $tenantId, 'actor_type' => 'member', 'actor_id' => 'sso-bela',
        'action' => 'customer.updated', 'resource_type' => $resourceType,
        'resource_id' => $resourceId ?? (string) Str::uuid(),
        'changes' => $changes === null ? null : json_encode($changes, JSON_THROW_ON_ERROR),
        'actor_country' => 'HU', 'trace_id' => (string) Str::uuid(), 'created_at' => $at,
    ]);

    return $id;
}

it('a LEGÚJABB írás áll elöl', function () {
    $old = audit_row($this->tenant->id, now()->subHour());
    $new = audit_row($this->tenant->id, now());

    $rows = $this->withSession($this->session)->get('/admin/audit')
        ->assertOk()->viewData('page')['props']['entries'];

    expect(array_column($rows, 'id'))->toBe([$new, $old]);
});

it('egy kérés írásai ÍRÁSI sorrendben jönnek, nem az időbélyeg és az uuid szerint', function () {
    // Egy kérés minden auditsora UGYANAZT az időbélyeget kapja — a `now()` a
    // kérésre befagy. Az első alakom `(created_at, id)` szerint lapozott, és
    // az ilyen sorokat az uuid rendezte: véletlenszerűen. Itt az azonosítók
    // úgy vannak választva, hogy az uuid-sorrend az írási sorrend FORDÍTOTTJA
    // legyen — így a hibás lapozás nem néha, hanem mindig elbukik.
    $at = Carbon::parse('2026-09-01 10:00:00');
    $first = audit_row($this->tenant->id, $at, id: 'ffffffff-0000-7000-8000-000000000001');
    $second = audit_row($this->tenant->id, $at, id: '00000000-0000-7000-8000-000000000002');

    $rows = $this->withSession($this->session)->get('/admin/audit')->viewData('page')['props']['entries'];

    // A legújabb elöl: a MÁSODIK írás, aztán az első.
    expect(array_column($rows, 'id'))->toBe([$second, $first]);
});

it('a valódi író úton rögzített változás megjelenik, ki és miből mi lett', function () {
    app(AuditLog::class)->recordChange(
        'customer.updated', 'customer', 'c-1', AuditActor::member('sso-cecil', 'HU'),
        ['email' => 'regi@example.test'], ['email' => 'uj@example.test'],
    );

    $entry = $this->withSession($this->session)->get('/admin/audit')
        ->viewData('page')['props']['entries'][0];

    expect($entry)->toMatchArray([
        'action' => 'customer.updated',
        'resourceType' => 'customer',
        'resourceId' => 'c-1',
        'actorType' => 'member',
        'actorId' => 'sso-cecil',
        'actorCountry' => 'HU',
    ])->and($entry['changes'])->not->toBeNull();
});

it('egy reason_ref hivatkozás szövegét feloldva adja vissza a képernyőnek, a refs mezőben (HUMAN-QUEUE #72, #95 c)', function () {
    $reasonRef = app(Reasons::class)->store('dunning_process', (string) Str::uuid(), 'dunning.stopped_by_admin', 'Részletfizetésben állapodtunk meg.');

    app(AuditLog::class)->record(
        'dunning.stopped_by_admin', 'dunning_process', 'p-1', AuditActor::member('sso-cecil', 'HU'),
        ['reason_ref' => $reasonRef, 'state_before' => 'active'],
    );

    $entry = $this->withSession($this->session)->get('/admin/audit')->viewData('page')['props']['entries'][0];

    expect($entry['changes']['reason_ref'])->toBe($reasonRef)
        // THE RAW CHANGES STAY AS RECORDED — no text injected into `changes`
        // itself, only a sibling field the screen reads beside it.
        ->and($entry['changes'])->not->toHaveKey('reason')
        ->and($entry['refs'])->toBe(['reason_ref' => 'Részletfizetésben állapodtunk meg.']);
});

it('MINDEN *_ref kulcsot feloldja egy bejegyzésen — nem csak a reason_ref-et (koordinátori SHOULD 4)', function () {
    $requestedByRef = app(Reasons::class)->store('webhook_endpoint', (string) Str::uuid(), 'webhook_endpoint.customer_ref_prefix_set', 'ops-anna');

    app(AuditLog::class)->record(
        'webhook_endpoint.customer_ref_prefix_set', 'webhook_endpoint', 'e-1', AuditActor::member('sso-cecil', 'HU'),
        ['from' => 'ventcookie', 'to' => 'ventsign', 'requested_by_ref' => $requestedByRef],
    );

    $entry = $this->withSession($this->session)->get('/admin/audit')->viewData('page')['props']['entries'][0];

    expect($entry['refs'])->toBe(['requested_by_ref' => 'ops-anna']);
});

it('egy MÁR TÖRÖLT indoklásra null jön a refs-ben — a képernyő mondja ki, hogy törölve van', function () {
    // `ventpay:prune-kernel` DELETES an expired `reasons` row outright
    // (`PruneKernelTest` proves that); the audit row — and its `reason_ref`
    // — stands exactly as it was written. A reference that was never stored
    // answers `Reasons::findMany()` identically to one that was and got
    // pruned, so a random id stands in for "pruned" here without needing the
    // owner-connection machinery that test already covers.
    $reasonRef = (string) Str::uuid();

    app(AuditLog::class)->record(
        'gateway_account.new_charges_stopped', 'gateway_account', 'g-1', AuditActor::member('sso-cecil', 'HU'),
        ['reason_ref' => $reasonRef],
    );

    $entry = $this->withSession($this->session)->get('/admin/audit')->viewData('page')['props']['entries'][0];

    expect($entry['changes']['reason_ref'])->toBe($reasonRef)
        ->and($entry['refs'])->toBe(['reason_ref' => null]);
});

it('egy *_ref nélküli bejegyzésnél a refs üres', function () {
    audit_row($this->tenant->id, now(), changes: ['plan' => 'pro']);

    $entry = $this->withSession($this->session)->get('/admin/audit')->viewData('page')['props']['entries'][0];

    expect($entry['refs'])->toBe([]);
});

it('a customer.created external_ref mezője NEM feloldási hivatkozás — a refs üres marad (BLOKKOLÓ, biztonsági review)', function () {
    // `str_ends_with($field, '_ref')` önmagában `external_ref`-re is illeszkedik
    // — a `Customers` modul saját, sosem a `reasons` táblába mutató mezője —,
    // tehát minden ügyfél-auditsoron hamisan "Az indoklás törölve" jelent meg
    // volna. A zárt lista (`Reasons::REF_KEYS`) ez ellen véd.
    app(AuditLog::class)->record(
        'customer.created', 'customer', 'c-1', AuditActor::member('sso-cecil', 'HU'),
        ['external_ref' => 'app:user-42'],
    );

    $entry = $this->withSession($this->session)->get('/admin/audit')->viewData('page')['props']['entries'][0];

    expect($entry['changes']['external_ref'])->toBe('app:user-42')
        ->and($entry['refs'])->toBe([]);
});

it('egy oldalnyi bejegyzés feloldása EGYETLEN lekérdezéssel történik — nincs N+1 (koordinátori SHOULD 4)', function () {
    $ids = [];

    foreach (range(1, 5) as $i) {
        $ids[] = app(Reasons::class)->store('dunning_process', (string) Str::uuid(), 'dunning.stopped_by_admin', "Indoklás {$i}.");
    }

    foreach ($ids as $i => $reasonRef) {
        app(AuditLog::class)->record('dunning.stopped_by_admin', 'dunning_process', "p-{$i}", AuditActor::member('sso-cecil', 'HU'), ['reason_ref' => $reasonRef]);
    }

    $reasonsQueries = 0;
    DB::listen(function ($query) use (&$reasonsQueries): void {
        if (str_contains($query->sql, 'reasons')) {
            $reasonsQueries++;
        }
    });

    $entries = $this->withSession($this->session)->get('/admin/audit')->viewData('page')['props']['entries'];

    // One query resolves every `reason_ref` on the page, however many
    // entries carry one — `Reasons::findMany()`, not `find()` per entry.
    $resolved = array_filter(array_column($entries, 'refs'), fn (array $refs): bool => $refs !== []);
    expect($resolved)->toHaveCount(5)
        ->and($reasonsQueries)->toBe(1);
});

it('OLVASÁSKOR is kitakar — egy régebben kiírt titok sem jelenik meg', function () {
    // Az audit append-only, nyolc évig: egy egyszer kiírt értéket ventPayen
    // belülről nem lehet eltávolítani. Ha a tiltólista bővül, a MÁR kiírt
    // sorokra a képernyő az egyetlen hely, ahol még hatni tud.
    audit_row($this->tenant->id, now(), changes: [
        'api_key' => ['before' => null, 'after' => 'titkos-ertek-ami-nem-latszhat'],
        'nested' => ['client_secret' => 'masik_titok'],
        'plan' => 'pro',
    ]);

    $props = $this->withSession($this->session)->get('/admin/audit')->viewData('page')['props'];
    $raw = json_encode($props, JSON_THROW_ON_ERROR);

    expect($raw)->not->toContain('titkos-ertek-ami-nem-latszhat')
        ->not->toContain('masik_titok')
        ->toContain('[redacted]')
        // És ami nem titok, az olvasható marad — a kitakarás nem vakítja el
        // a naplót.
        ->toContain('pro');
});

it('egy erőforrásra szűrhető — ebből lesz az objektumok előzménye', function () {
    $target = (string) Str::uuid();
    $mine = audit_row($this->tenant->id, now(), 'customer', $target);
    audit_row($this->tenant->id, now(), 'customer');
    audit_row($this->tenant->id, now(), 'subscription', $target);

    $rows = $this->withSession($this->session)
        ->get("/admin/audit?resourceType=customer&resourceId={$target}")
        ->viewData('page')['props']['entries'];

    expect(array_column($rows, 'id'))->toBe([$mine]);
});

it('a lapozás csökkenő, és a második lap a RÉGEBBI sorokat hozza, átfedés nélkül', function () {
    $a = audit_row($this->tenant->id, Carbon::parse('2026-09-01 10:00:00'));
    $b = audit_row($this->tenant->id, Carbon::parse('2026-09-01 11:00:00'));
    $c = audit_row($this->tenant->id, Carbon::parse('2026-09-01 12:00:00'));

    $first = $this->withSession($this->session)->get('/admin/audit?limit=2')->viewData('page')['props'];
    $second = $this->withSession($this->session)
        ->get('/admin/audit?limit=2&cursor='.$first['nextCursor'])->viewData('page')['props'];

    expect(array_column($first['entries'], 'id'))->toBe([$c, $b])
        ->and(array_column($second['entries'], 'id'))->toBe([$a])
        ->and($second['nextCursor'])->toBeNull();
});

it('azonos pillanatú sorok is végiglapozhatók, pontosan fordított írási sorrendben', function () {
    $at = Carbon::parse('2026-09-01 10:00:00');
    $ids = [audit_row($this->tenant->id, $at), audit_row($this->tenant->id, $at), audit_row($this->tenant->id, $at)];

    $seen = [];
    $cursor = '';

    for ($i = 0; $i < 5 && $cursor !== null; $i++) {
        $props = $this->withSession($this->session)
            ->get('/admin/audit?limit=1'.($cursor !== '' ? '&cursor='.$cursor : ''))->viewData('page')['props'];
        $seen = [...$seen, ...array_column($props['entries'], 'id')];
        $cursor = $props['nextCursor'];
    }

    expect($seen)->toBe(array_reverse($ids));
});

it('a finance szerepkör NEM látja az auditot — az admin igen', function () {
    audit_row($this->tenant->id, now());

    $this->withSession(($this->sessionAs)('finance'))->get('/admin/audit')->assertForbidden();
    $this->withSession(($this->sessionAs)('admin'))->get('/admin/audit')->assertOk();
});

it('idegen bérlő auditsorai nem jelennek meg', function () {
    $other = Tenant::create(['slug' => 'audit-beta', 'name' => 'Béta', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->runFor($other->id, fn () => audit_row($other->id, now()), Mode::Test);
    $mine = audit_row($this->tenant->id, now());

    $rows = $this->withSession($this->session)->get('/admin/audit')->viewData('page')['props']['entries'];

    expect(array_column($rows, 'id'))->toBe([$mine]);
});

it('a kontraktus KÖTETLEN bérlő mellett semmit nem ad vissza', function () {
    audit_row($this->tenant->id, now());

    app(TenantContext::class)->forget();

    expect(app(AuditTrail::class)->page()->entries)->toBe([]);
});

it('az elrontott kurzor az elejéről kezd, nem hasal el', function () {
    audit_row($this->tenant->id, now());

    $this->withSession($this->session)
        ->get('/admin/audit?cursor='.base64_encode('now|'.Str::uuid()))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('entries', 1));
});

it('bérlő nélkül a választást kéri', function () {
    audit_row($this->tenant->id, now());

    $props = $this->withSession([
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['admin']),
    ])->get('/admin/audit')->viewData('page')['props'];

    expect($props['tenant'])->toBeNull()->and($props['entries'])->toBe([]);
});

it('az ÉRVÉNYTELEN szűrő nem ér el az adatbázisig — se 500, se idegen logsor', function (string $query) {
    // A review mérte meg: `resourceId=%FF%0A…` a Postgres UTF-8-ellenőrzésén
    // hasalt el, és a Laravel a kötött értéket — sortöréssel együtt — beleírta
    // a kivétel üzenetébe, tehát a ventSec SIEM által olvasott logba. A kurzor
    // hibája, egy paraméterrel arrébb. És mert GET, egy külső linkre kattintó
    // admin böngészője is elküldi.
    $mine = audit_row($this->tenant->id, now());

    $rows = $this->withSession($this->session)->get('/admin/audit?'.$query)
        ->assertOk()
        ->viewData('page')['props'];

    // Szűrő nélküli kérésként kezelve, és a képernyő NEM állítja, hogy szűr.
    expect(array_column($rows['entries'], 'id'))->toBe([$mine])
        ->and($rows['filter'])->toBeNull();
})->with([
    'érvénytelen UTF-8 és sortörés' => 'resourceType=customer&resourceId=%FF%0Aproduction.CRITICAL:%20forged',
    'sortörés a típusban' => 'resourceType=customer%0Aforged&resourceId=abc',
    'NUL bájt' => 'resourceType=customer&resourceId=abc%00def',
    'túl hosszú' => 'resourceType=customer&resourceId='.str_repeat('a', 300),
    'tömb paraméter' => 'resourceType[]=customer&resourceId=abc',
]);

it('egy HOSSZÚ, ékezetes érték nem üríti ki az egész audit-lapot', function () {
    // Az írás bájtra vágott 500-nál, egy karakter közepén; az olvasás
    // ugyanazt a vágást másodszor is lefuttatta, most a helyettesítő karakter
    // közepén — érvénytelen UTF-8, az Inertia `json_encode`-ja elbukott, és a
    // lap ÜRESEN jött vissza, 200-zal, a másik huszonnégy bejegyzéssel és a
    // lapozással együtt. Egy hosszú magyar indoklás elég volt hozzá.
    app(AuditLog::class)->record(
        'subscription.canceled', 'subscription', 's-1', AuditActor::system(),
        ['reason' => str_repeat('a', 499).str_repeat('é', 10)],
    );
    $other = audit_row($this->tenant->id, now()->subMinute());

    $response = $this->withSession($this->session)->get('/admin/audit')->assertOk();
    $props = $response->viewData('page')['props'];

    expect($props['entries'])->toHaveCount(2)
        ->and(array_column($props['entries'], 'id'))->toContain($other)
        ->and(json_encode($props))->not->toBeFalse();

    // By action, not by position: `$other` was inserted second, so its
    // `sequence` is higher and it stands first — the trail orders by write,
    // not by the timestamp it was given.
    $canceled = array_values(array_filter($props['entries'], fn (array $e): bool => $e['action'] === 'subscription.canceled'));
    $reason = $canceled[0]['changes']['reason'];

    expect(mb_check_encoding($reason, 'UTF-8'))->toBeTrue()
        // Egyszer vágva, nem kétszer: egy olvasás nem rövidíthet tovább egy
        // már rögzített értéket.
        ->and(substr_count($reason, '…'))->toBe(1);
});

it('az olvasás NEM rövidíti meg azt, amit egy régebbi író vágás nélkül rögzített', function () {
    // Egy olvasás többet takarhat el, mint az írás — de a rögzítettet nem
    // írhatja át. Egy hatszáz karakteres indoklás, amit egy korábbi író
    // egészben tett el, a képernyőn is egészben áll.
    $reason = str_repeat('é', 600);
    audit_row($this->tenant->id, now(), changes: ['reason' => $reason]);

    $entry = $this->withSession($this->session)->get('/admin/audit')->viewData('page')['props']['entries'][0];

    expect($entry['changes']['reason'])->toBe($reason);
});

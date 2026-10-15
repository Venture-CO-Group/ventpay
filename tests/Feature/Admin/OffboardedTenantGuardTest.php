<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Http\Problem\Problem;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

uses(RebuildsSchemaWithoutTransaction::class, CreatesBillingDocuments::class);

/**
 * HUMAN-QUEUE #80 (a): az admin pénzmozgató műveletei tagadnak egy kivezetett
 * bérlőn — EGY központi őr, nem öt másolt ellenőrzés.
 *
 * A RÁCSOZOTT ÚTVONALAK, ma, az `app/Modules/Admin` alatt:
 *  - `/admin/dunning/{process}/reschedule` (finance);
 *  - `/admin/connectors/gateways/{account}/resume` (owner);
 *  - `/admin/connectors/invoicers/{account}/activate` (owner).
 *
 * A KIVÉTEL — a PR #100 review nyomán ez az implementáció OLVASATA a
 * HUMAN-QUEUE #80-on, nem kimondott tulajdonosi döntés — a tulajdonos
 * felülírhatja — a LEÁLLÍTÁS: `/admin/dunning/{process}/stop` és
 * `/admin/connectors/gateways/{account}/stop` csak pénzt ÁLLÍT MEG, soha
 * nem indít és nem mozgat — vészkapcsoló, nem pénzmozgató írás. Ugyanez az
 * ok tartja nyitva a wizard `abandon` lépését (lásd
 * `OffboardedTenantWizardGuardTest.php`): az is csak visszavon.
 *
 * Visszatérítés, kézi terhelés és helyesbítő admin-POST-ja ma nem létezik —
 * amikor megépül, ugyanide, a központi őr alá kerül, nem újra bekötve.
 *
 * Az olvasó képernyők (dashboard, dunning lista/részlet, connectors) NEM
 * esnek az őr alá — egy kivezetett bérlő figyeléséhez senkinek nem kell
 * pénzt mozgatnia.
 *
 * `RebuildsSchemaWithoutTransaction`, nem `RefreshesSchema`: a kivezetés
 * jelzőjét csak az OWNER kapcsolat írhatja (`offboarded_at`-ra az alkalmazás-
 * szerep csak SELECT-et és INSERT-et kap — `enable_row_level_security`
 * migráció), és egy másik kapcsolat nem látja a jelen teszt tranzakciójában
 * még el nem köteleződött bérlő-sort. Tranzakció nélkül mindkét kapcsolat
 * ugyanazt a, valóban elkötelezett, sort látja.
 */
beforeEach(function () {
    Queue::fake();
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.invoicing.driver', 'null');
    config()->set('ventpay.dunning.schedule_days', [1, 3, 5, 7]);
    Carbon::setTestNow(Carbon::parse('2026-09-03T09:00:00+02:00'));

    $this->tenant = Tenant::create(['slug' => 'off-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];

    $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    $document = DB::table('billing_documents')->where('id', $documentId)->first();
    $this->processId = (string) Str::uuid();
    DB::table('dunning_processes')->insert([
        'id' => $this->processId, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
        'subscription_id' => $document->subscription_id, 'customer_id' => $document->customer_id,
        'state' => 'active', 'attempts' => 1, 'started_at' => Carbon::parse('2026-09-01T08:00:00Z'),
        'next_attempt_at' => Carbon::parse('2026-09-06T08:00:00Z'), 'last_failure_code' => 'insufficient_funds',
        'created_at' => Carbon::parse('2026-09-01T08:00:00Z'), 'updated_at' => Carbon::parse('2026-09-01T08:00:00Z'),
    ]);

    $this->gatewayId = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $this->gatewayId, 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_1Oq1aB2eZvKYlo2C', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Alpha sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->invoicerOld = (string) Str::uuid();
    $this->invoicerNew = (string) Str::uuid();
    foreach ([$this->invoicerOld => true, $this->invoicerNew => false] as $id => $active) {
        DB::table('invoicer_accounts')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'provider' => 'null',
            'active' => $active, 'display_name' => 'Számlázó '.$id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $this->offboard = fn (?string $tenantId = null) => DB::connection('pgsql_owner')
        ->table('tenants')->where('id', $tenantId ?? $this->tenant->id)->update(['offboarded_at' => now()]);

    $this->post = fn (string $path, string $role, array $body = ['reason' => 'Rutin adminisztrációs indok, tíz karakternél hosszabb.'], ?string $key = null) => $this
        ->withSession(($this->sessionAs)($role))
        ->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
        ->post($path, $body);
});

afterEach(fn () => Carbon::setTestNow());

it('kivezetett bérlőn minden pénzmozgató admin-írás RFC 7807 problémával tagad, és semmit nem ír', function (string $route, string $role, array $body) {
    if ($route === 'gateway.resume') {
        // VALÓDI állítás, nem üres: a fiók MÁR leállítva indul, és a
        // tagadott visszaengedés után is pontosan ott kell maradnia — a
        // korábbi alak nullán indult és nullát is várt vissza, ami a
        // visszaengedés tagadása NÉLKÜL is igaz lett volna.
        DB::table('gateway_accounts')->where('id', $this->gatewayId)->update([
            'new_charges_stopped_at' => now(), 'new_charges_stopped_reason_ref' => (string) Str::uuid(),
        ]);
    }

    ($this->offboard)();

    $path = match ($route) {
        'dunning.reschedule' => "/admin/dunning/{$this->processId}/reschedule",
        'gateway.resume' => "/admin/connectors/gateways/{$this->gatewayId}/resume",
        'invoicer.activate' => "/admin/connectors/invoicers/{$this->invoicerNew}/activate",
    };

    $response = ($this->post)($path, $role, $body);

    $response->assertStatus(409)
        ->assertHeader('Content-Type', Problem::CONTENT_TYPE);

    expect($response->json('type'))->toContain('tenant-offboarded')
        ->and($response->json('status'))->toBe(409)
        ->and($response->json('title'))->not->toBeEmpty()
        ->and($response->json('detail'))->not->toBeEmpty()
        ->and($response->json('trace_id'))->not->toBeEmpty();

    // Semmi nem mozdult — sem a célzott sor, sem az audit. A gateway-fiók
    // kapcsolója a `gateway.resume` esetben SZÁNDÉKOSAN leállítva indult
    // (fent) — ez az állítás így valódi: a tagadott visszaengedés nem
    // mozdította vissza.
    $gatewayStoppedAt = DB::table('gateway_accounts')->where('id', $this->gatewayId)->value('new_charges_stopped_at');

    if ($route === 'gateway.resume') {
        expect($gatewayStoppedAt)->not->toBeNull();
    } else {
        expect($gatewayStoppedAt)->toBeNull();
    }

    expect(DB::table('dunning_processes')->where('id', $this->processId)->value('state'))->toBe('active')
        ->and(DB::table('invoicer_accounts')->where('id', $this->invoicerNew)->value('active'))->toBeFalse()
        ->and(DB::table('audit_logs')->count())->toBe(0);
})->with([
    'dunning átütemezés' => ['route' => 'dunning.reschedule', 'role' => 'finance', 'body' => ['when' => 'now', 'reason' => 'Rutin adminisztrációs indok, tíz karakternél hosszabb.']],
    'gateway visszaengedés' => ['route' => 'gateway.resume', 'role' => 'owner', 'body' => ['reason' => 'Rutin adminisztrációs indok.']],
    'számlázófiók váltás' => ['route' => 'invoicer.activate', 'role' => 'owner', 'body' => ['reason' => 'Rutin adminisztrációs indok.']],
]);

it('nem kivezetett bérlőn ugyanezek az írások a szokásos módon mennek át', function () {
    ($this->post)("/admin/dunning/{$this->processId}/reschedule", 'finance', ['when' => 'now', 'reason' => 'Rutin adminisztrációs indok, tíz karakternél hosszabb.'])
        ->assertRedirect("/admin/dunning/{$this->processId}");

    expect(DB::table('dunning_processes')->where('id', $this->processId)->value('state'))->toBe('active')
        ->and(Carbon::parse((string) DB::table('dunning_processes')->where('id', $this->processId)->value('next_attempt_at'))->equalTo(Carbon::now()))->toBeTrue();
});

it('kivezetett bérlőn a LEÁLLÍTÁS (stop) továbbra is elérhető — csak pénzt mozgató írásokat tagad', function () {
    ($this->offboard)();

    ($this->post)("/admin/dunning/{$this->processId}/stop", 'finance')->assertRedirect("/admin/dunning/{$this->processId}");
    expect(DB::table('dunning_processes')->where('id', $this->processId)->value('state'))->toBe('stopped');

    ($this->post)("/admin/connectors/gateways/{$this->gatewayId}/stop", 'owner')->assertRedirect('/admin/connectors');
    expect(DB::table('gateway_accounts')->where('id', $this->gatewayId)->value('new_charges_stopped_at'))->not->toBeNull();
});

it('a kivezetés UTÁN beállítva is tagad — nem csak a kérés pillanatában ellenőrzött egyszeri állapot', function () {
    ($this->post)("/admin/connectors/gateways/{$this->gatewayId}/stop", 'owner')->assertRedirect('/admin/connectors');
    expect(DB::table('gateway_accounts')->where('id', $this->gatewayId)->value('new_charges_stopped_at'))->not->toBeNull();

    ($this->offboard)();

    ($this->post)("/admin/connectors/gateways/{$this->gatewayId}/resume", 'owner')->assertStatus(409);
    expect(DB::table('gateway_accounts')->where('id', $this->gatewayId)->value('new_charges_stopped_at'))->not->toBeNull();
});

it('a kivezetés ELŐTT tárolt idempotencia-kulcs újrajátszása a kivezetés UTÁN is tagad — az őr az idempotencia előtt fut', function () {
    $key = (string) Str::uuid();
    $body = ['when' => 'now', 'reason' => 'Rutin adminisztrációs indok, tíz karakternél hosszabb.'];

    ($this->post)("/admin/dunning/{$this->processId}/reschedule", 'finance', $body, $key)
        ->assertRedirect("/admin/dunning/{$this->processId}");

    ($this->offboard)();

    // Ugyanaz a kulcs, ugyanaz a test — ha az idempotencia-tár válaszolna
    // elsőként, ez a korábbi SIKERES választ adná vissza. Az őr előbb fut.
    ($this->post)("/admin/dunning/{$this->processId}/reschedule", 'finance', $body, $key)
        ->assertStatus(409);
});

it('kivezetett bérlőn az olvasó képernyők tovább működnek', function () {
    ($this->offboard)();

    $this->withSession(($this->sessionAs)('finance'))->get('/admin/dunning')->assertOk();
    $this->withSession(($this->sessionAs)('finance'))->get("/admin/dunning/{$this->processId}")->assertOk();
    $this->withSession(($this->sessionAs)('owner'))->get('/admin/connectors')->assertOk();
    $this->withSession(($this->sessionAs)('readonly'))->get('/admin')->assertOk();
});

/**
 * HUMAN-QUEUE #80 review (PR #100), (4): a valódi kliens Inertián át küld
 * — a `DunningProcess` és a `Connectors` képernyő előre jelzi a kivezetést,
 * hogy a formák ki se menjenek próbálkozni.
 */
it('a DunningProcess és a Connectors képernyő saját tenantOffboarded propot kap', function () {
    ($this->offboard)();

    $this->withSession(($this->sessionAs)('finance'))
        ->get("/admin/dunning/{$this->processId}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('tenantOffboarded', true));

    $this->withSession(($this->sessionAs)('owner'))
        ->get('/admin/connectors')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('tenantOffboarded', true));
});

it('nem kivezetett bérlőn a tenantOffboarded prop false', function () {
    $this->withSession(($this->sessionAs)('finance'))
        ->get("/admin/dunning/{$this->processId}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('tenantOffboarded', false));

    $this->withSession(($this->sessionAs)('owner'))
        ->get('/admin/connectors')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('tenantOffboarded', false));
});

it('a választó a kivezetett bérlőt megjelöli, a nem kivezetettet nem', function () {
    // HUMAN-QUEUE #80 (a): a tulajdonosi döntés szerint a választó jelöli a
    // kivezetett bérlőt — nem rejti el, és nem tiltja a kiválasztását, csak
    // megmondja, mi a helyzet.
    $other = Tenant::create(['slug' => 'off-beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    ($this->offboard)();

    // NO session tenant bound — this is the selector branch
    // (`DashboardController` renders the list only while none is chosen).
    $session = [RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['readonly'])];

    $tenants = collect(
        $this->withSession($session)->get('/admin')->assertOk()->viewData('page')['props']['tenants']
    )->keyBy('id');

    expect($tenants[$this->tenant->id]['offboarded'])->toBeTrue()
        ->and($tenants[$other->id]['offboarded'])->toBeFalse();
});

it('X-Inertia kéréssel az őr a forma saját hibazsákjába válaszol — nem nyers problem+json, ami az Inertia kliens hibamodálját nyitná', function () {
    ($this->offboard)();

    $response = $this
        ->withSession(($this->sessionAs)('finance'))
        ->withHeader('Idempotency-Key', (string) Str::uuid())
        ->withHeader('X-Inertia', 'true')
        ->withHeader('Referer', "/admin/dunning/{$this->processId}")
        ->post("/admin/dunning/{$this->processId}/reschedule", ['when' => 'now', 'reason' => 'Rutin adminisztrációs indok, tíz karakternél hosszabb.']);

    $response->assertRedirect("/admin/dunning/{$this->processId}");
    expect($response->headers->get('Content-Type'))->not->toBe(Problem::CONTENT_TYPE);

    /** @var ViewErrorBag $errors */
    $errors = session('errors');
    expect($errors)->not->toBeNull()
        ->and($errors->getBag('default')->has('tenant_offboarded'))->toBeTrue();

    // Semmi nem mozdult, pontosan mint a JSON-úton.
    expect(DB::table('dunning_processes')->where('id', $this->processId)->value('state'))->toBe('active');
});

/**
 * HUMAN-QUEUE #80 review (PR #100) NIT: `Referer` nélkül a csupasz
 * `redirect()->back()` a `/`-re esne vissza (`UrlGenerator::previous()`),
 * ami a markéting-oldal, nem az admin felület — egy valódi kliens mindig
 * küld Refererert, de a fallbacknek is biztonságosnak kell lennie.
 */
it('X-Inertia kéréssel, Referer fejléc NÉLKÜL, az irányítópultra esik vissza, nem a gyökérre', function () {
    ($this->offboard)();

    $response = $this
        ->withSession(($this->sessionAs)('finance'))
        ->withHeader('Idempotency-Key', (string) Str::uuid())
        ->withHeader('X-Inertia', 'true')
        ->post("/admin/dunning/{$this->processId}/reschedule", ['when' => 'now', 'reason' => 'Rutin adminisztrációs indok, tíz karakternél hosszabb.']);

    $response->assertRedirect('/admin');
});

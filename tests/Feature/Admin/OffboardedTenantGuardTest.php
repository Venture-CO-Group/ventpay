<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Http\Problem\Problem;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

uses(RebuildsSchemaWithoutTransaction::class, CreatesBillingDocuments::class);

/**
 * HUMAN-QUEUE #80 (a): az admin pénzmozgató műveletei tagadnak egy kivezetett
 * bérlőn — EGY központi őr, nem öt másolt ellenőrzés.
 *
 * A RÁCSOZOTT ÚTVONALAK, ma, az `app/Modules/Admin` alatt:
 *  - `/admin/dunning/{process}/reschedule`, `/stop` (finance, a behajtás
 *    felülbírálása — a HUMAN-QUEUE #80 szövegében „override and retry");
 *  - `/admin/connectors/gateways/{account}/stop`, `/resume` (owner, a
 *    gateway-fiók kapcsolója);
 *  - `/admin/connectors/invoicers/{account}/activate` (owner, a számlázófiók
 *    váltása).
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
    app(TenantContext::class)->bind($this->tenant->id);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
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

    $this->post = fn (string $path, string $role, array $body = ['reason' => 'Rutin adminisztrációs indok, tíz karakternél hosszabb.']) => $this
        ->withSession(($this->sessionAs)($role))
        ->withHeader('Idempotency-Key', (string) Str::uuid())
        ->post($path, $body);
});

afterEach(fn () => Carbon::setTestNow());

it('kivezetett bérlőn minden pénzmozgató admin-írás RFC 7807 problémával tagad, és semmit nem ír', function (string $route, string $role, array $body) {
    ($this->offboard)();

    $path = match ($route) {
        'dunning.reschedule' => "/admin/dunning/{$this->processId}/reschedule",
        'dunning.stop' => "/admin/dunning/{$this->processId}/stop",
        'gateway.stop' => "/admin/connectors/gateways/{$this->gatewayId}/stop",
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

    // Semmi nem mozdult — sem a célzott sor, sem az audit.
    expect(DB::table('dunning_processes')->where('id', $this->processId)->value('state'))->toBe('active')
        ->and(DB::table('gateway_accounts')->where('id', $this->gatewayId)->value('new_charges_stopped_at'))->toBeNull()
        ->and(DB::table('invoicer_accounts')->where('id', $this->invoicerNew)->value('active'))->toBeFalse()
        ->and(DB::table('audit_logs')->count())->toBe(0);
})->with([
    'dunning átütemezés' => ['route' => 'dunning.reschedule', 'role' => 'finance', 'body' => ['when' => 'now', 'reason' => 'Rutin adminisztrációs indok, tíz karakternél hosszabb.']],
    'dunning leállítás' => ['route' => 'dunning.stop', 'role' => 'finance', 'body' => ['reason' => 'Rutin adminisztrációs indok, tíz karakternél hosszabb.']],
    'gateway leállítás' => ['route' => 'gateway.stop', 'role' => 'owner', 'body' => ['reason' => 'Rutin adminisztrációs indok.']],
    'gateway visszaengedés' => ['route' => 'gateway.resume', 'role' => 'owner', 'body' => ['reason' => 'Rutin adminisztrációs indok.']],
    'számlázófiók váltás' => ['route' => 'invoicer.activate', 'role' => 'owner', 'body' => ['reason' => 'Rutin adminisztrációs indok.']],
]);

it('nem kivezetett bérlőn ugyanezek az írások a szokásos módon mennek át', function () {
    ($this->post)("/admin/dunning/{$this->processId}/stop", 'finance')->assertRedirect("/admin/dunning/{$this->processId}");

    expect(DB::table('dunning_processes')->where('id', $this->processId)->value('state'))->toBe('stopped');
});

it('a kivezetés UTÁN beállítva is tagad — nem csak a kérés pillanatában ellenőrzött egyszeri állapot', function () {
    ($this->post)("/admin/connectors/gateways/{$this->gatewayId}/stop", 'owner')->assertRedirect('/admin/connectors');
    expect(DB::table('gateway_accounts')->where('id', $this->gatewayId)->value('new_charges_stopped_at'))->not->toBeNull();

    ($this->offboard)();

    ($this->post)("/admin/connectors/gateways/{$this->gatewayId}/resume", 'owner')->assertStatus(409);
    expect(DB::table('gateway_accounts')->where('id', $this->gatewayId)->value('new_charges_stopped_at'))->not->toBeNull();
});

it('kivezetett bérlőn az olvasó képernyők tovább működnek', function () {
    ($this->offboard)();

    $this->withSession(($this->sessionAs)('finance'))->get('/admin/dunning')->assertOk();
    $this->withSession(($this->sessionAs)('finance'))->get("/admin/dunning/{$this->processId}")->assertOk();
    $this->withSession(($this->sessionAs)('owner'))->get('/admin/connectors')->assertOk();
    $this->withSession(($this->sessionAs)('readonly'))->get('/admin')->assertOk();
});

it('a választó a kivezetett bérlőt megjelöli, a nem kivezetettet nem', function () {
    // HUMAN-QUEUE #80 (a): a tulajdonosi döntés szerint a választó jelöli a
    // kivezetett bérlőt — nem rejti el, és nem tiltja a kiválasztását, csak
    // megmondja, mi a helyzet.
    $other = Tenant::create(['slug' => 'off-beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    ($this->offboard)();

    // NO session tenant bound — this is the selector branch
    // (`DashboardController` renders the list only while none is chosen).
    $session = [RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['readonly'])];

    $tenants = collect(
        $this->withSession($session)->get('/admin')->assertOk()->viewData('page')['props']['tenants']
    )->keyBy('id');

    expect($tenants[$this->tenant->id]['offboarded'])->toBeTrue()
        ->and($tenants[$other->id]['offboarded'])->toBeFalse();
});

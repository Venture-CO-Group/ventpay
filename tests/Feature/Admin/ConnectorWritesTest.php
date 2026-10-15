<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * A connector-képernyő tulajdonosi írásai (HUMAN-QUEUE #71 b, c; tulajdonosi
 * döntés 2026-09-28): a gateway-fiók új terhelései leállíthatók és
 * visszaengedhetők, a számlázófiók váltható — indoklással, audittal,
 * Idempotency-Key-jel, csak tulajdonosnak.
 */
beforeEach(function () {
    Queue::fake();
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.invoicing.driver', 'null');

    $this->tenant = Tenant::create(['slug' => 'conw-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];

    $this->gatewayId = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $this->gatewayId, 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_1Oq1aB2eZvKYlo2C', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Alpha sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->invoicer = function (bool $active, string $provider = 'null'): string {
        $id = (string) Str::uuid();
        DB::table('invoicer_accounts')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'provider' => $provider,
            'active' => $active, 'display_name' => 'Számlázó '.$id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    };

    $this->post = fn (string $path, string $role, array $body = ['reason' => 'A kártyás szolgáltató karbantartás miatt szünetel.']) => $this
        ->withSession(($this->sessionAs)($role))
        ->withHeader('Idempotency-Key', (string) Str::uuid())
        ->post($path, $body);
});

it('a tulajdonos leállítja a gateway új terheléseit — indokkal, auditálva', function () {
    ($this->post)("/admin/connectors/gateways/{$this->gatewayId}/stop", 'owner')->assertRedirect('/admin/connectors');

    $row = DB::table('gateway_accounts')->where('id', $this->gatewayId)->first();

    // The row keeps a reference, never the text (#108 (a)); the text is in
    // `reasons`, on its own retention.
    expect($row->new_charges_stopped_at)->not->toBeNull()
        ->and($row->new_charges_stopped_reason)->toBeNull()
        ->and(app(Reasons::class)->find((string) $row->new_charges_stopped_reason_ref))->toBe('A kártyás szolgáltató karbantartás miatt szünetel.')
        ->and(DB::table('audit_logs')->where('action', 'gateway_account.new_charges_stopped')->count())->toBe(1);

    // The audit keeps only the reference (HUMAN-QUEUE #95 c) — never the
    // text, which lives in `reasons` and is pruned on its own retention.
    $stopChanges = json_decode((string) DB::table('audit_logs')->where('action', 'gateway_account.new_charges_stopped')->value('changes'), true);
    expect($stopChanges)->not->toHaveKey('reason')
        ->and($stopChanges['reason_ref'])->toBeString()
        ->and(app(Reasons::class)->find($stopChanges['reason_ref']))->toBe('A kártyás szolgáltató karbantartás miatt szünetel.');

    ($this->post)("/admin/connectors/gateways/{$this->gatewayId}/resume", 'owner', ['reason' => 'Vége a karbantartásnak.'])->assertRedirect('/admin/connectors');

    expect(DB::table('gateway_accounts')->where('id', $this->gatewayId)->value('new_charges_stopped_at'))->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'gateway_account.new_charges_resumed')->count())->toBe(1);

    // The resume reason has nowhere else to live — `new_charges_stopped_reason`
    // is already cleared by the resume itself — so `reasons` is its only
    // record, referenced the same way.
    $resumeChanges = json_decode((string) DB::table('audit_logs')->where('action', 'gateway_account.new_charges_resumed')->value('changes'), true);
    expect($resumeChanges)->not->toHaveKey('reason')
        ->and(app(Reasons::class)->find($resumeChanges['reason_ref']))->toBe('Vége a karbantartásnak.');
});

it('a hivatkozás ELŐTTI, szöveges leállítás is visszaengedhető — a régi oszlopot csak kiüríti (#108)', function () {
    // A régi szöveges oszlop törlésre megy (tulajdonosi jóváhagyás,
    // 2026-10-15). Ez a kiadás nem olvassa, és csak akkor írja, ha egy régi
    // leállítás még szöveget tart: a sor CHECK-je együtt üresnek akarja őket.
    DB::table('gateway_accounts')->where('id', $this->gatewayId)->update([
        'new_charges_stopped_at' => now(), 'new_charges_stopped_reason' => 'régi, szöveges leállítás',
    ]);

    ($this->post)("/admin/connectors/gateways/{$this->gatewayId}/resume", 'owner', ['reason' => 'Vége.'])->assertRedirect('/admin/connectors');

    $row = DB::table('gateway_accounts')->where('id', $this->gatewayId)->first();

    expect($row->new_charges_stopped_at)->toBeNull()
        ->and($row->new_charges_stopped_reason)->toBeNull();
});

it('indok nélkül nem kapcsol, és az ismétlés nem auditál kétszer', function () {
    ($this->post)("/admin/connectors/gateways/{$this->gatewayId}/stop", 'owner', ['reason' => ''])
        ->assertSessionHasErrorsIn('gateway-'.$this->gatewayId, 'reason');

    expect(DB::table('gateway_accounts')->where('id', $this->gatewayId)->value('new_charges_stopped_at'))->toBeNull();

    ($this->post)("/admin/connectors/gateways/{$this->gatewayId}/stop", 'owner');
    ($this->post)("/admin/connectors/gateways/{$this->gatewayId}/stop", 'owner');

    expect(DB::table('audit_logs')->where('action', 'gateway_account.new_charges_stopped')->count())->toBe(1);
});

it('csak a tulajdonos kapcsolhat — az admin sem', function (string $role) {
    ($this->post)("/admin/connectors/gateways/{$this->gatewayId}/stop", $role)->assertForbidden();

    expect(DB::table('gateway_accounts')->where('id', $this->gatewayId)->value('new_charges_stopped_at'))->toBeNull();
})->with(['admin', 'finance', 'support']);

it('Idempotency-Key nélkül nincs írás', function () {
    $this->withSession(($this->sessionAs)('owner'))
        ->post("/admin/connectors/gateways/{$this->gatewayId}/stop", ['reason' => 'x'])
        ->assertStatus(400);
});

it('a számlázófiók váltható: az új aktív, a régi nem, a függő bizonylat a régin marad', function () {
    $old = ($this->invoicer)(true);
    $new = ($this->invoicer)(false);

    // Egy fiskális bizonylat, ami a régi fiókon még kiállításra vár.
    $pending = (string) Str::uuid();
    DB::table('fiscal_documents')->insert([
        'id' => $pending, 'tenant_id' => $this->tenant->id,
        'billing_document_id' => $this->createBillingDocument($this->tenant->id, 'HUF'),
        'invoicer_account_id' => $old, 'kind' => 'invoice', 'state' => 'pending',
        'idempotency_key' => 'fiscal-'.$pending, 'created_at' => now(), 'updated_at' => now(),
    ]);

    ($this->post)("/admin/connectors/invoicers/{$new}/activate", 'owner', ['reason' => 'Új sorszámtartomány januártól.'])
        ->assertRedirect('/admin/connectors');

    // Ami már létrejött, a régi fiókon fejeződik be — és a KÖVETKEZŐ az újon
    // indul: a kiállítás a valódi úton, nem egy kézzel írt sor.
    $next = app(FiscalIssuance::class)
        ->issueFor($this->createBillingDocument($this->tenant->id, withTaxDetermination: true));

    expect(DB::table('fiscal_documents')->where('id', $pending)->value('invoicer_account_id'))->toBe($old)
        ->and(DB::table('fiscal_documents')->where('id', $next)->value('invoicer_account_id'))->toBe($new);

    expect(DB::table('invoicer_accounts')->where('id', $new)->value('active'))->toBeTrue()
        ->and(DB::table('invoicer_accounts')->where('id', $old)->value('active'))->toBeFalse()
        ->and(DB::table('audit_logs')->where('action', 'invoicer_account.activated')->count())->toBe(1);

    $changes = json_decode((string) DB::table('audit_logs')->where('action', 'invoicer_account.activated')->value('changes'), true);

    expect($changes['previous'])->toBe($old)
        ->and($changes)->not->toHaveKey('reason')
        ->and(app(Reasons::class)->find($changes['reason_ref']))->toBe('Új sorszámtartomány januártól.');
});

it('másik szolgáltató fiókjára nem vált — ahhoz konfiguráció és fiókonkénti hitelesítő kell (#22)', function () {
    $old = ($this->invoicer)(true);
    $other = ($this->invoicer)(false, 'szamlazz');

    ($this->post)("/admin/connectors/invoicers/{$other}/activate", 'owner')
        ->assertSessionHasErrorsIn('invoicer-'.$other, 'connector');

    expect(DB::table('invoicer_accounts')->where('id', $old)->value('active'))->toBeTrue()
        ->and(DB::table('invoicer_accounts')->where('id', $other)->value('active'))->toBeFalse();
});

it('valódi szolgáltatónál a számlázófiók-váltás TILTOTT a #22-ig — a null driver a kivétel (HUMAN-QUEUE #95 a, tulajdonosi döntés 2026-10-01)', function () {
    config()->set('ventpay.invoicing.driver', 'szamlazz');
    // The admin session is in the test world: its driver is the Számlázz.hu
    // test account once that key is set (A3).
    config()->set('ventpay.invoicing.szamlazz.test_agent_key', 'teszt-fiok-kulcs');

    $old = ($this->invoicer)(true, 'szamlazz');
    $other = ($this->invoicer)(false, 'szamlazz');

    ($this->post)("/admin/connectors/invoicers/{$other}/activate", 'owner', ['reason' => 'Újra akarom osztani a sorszámtartományt.'])
        ->assertSessionHasErrorsIn('invoicer-'.$other, 'connector');

    /** @var ViewErrorBag $errors */
    $errors = session('errors');
    expect($errors->getBag('invoicer-'.$other)->first('connector'))->toBe('invoicer_switch_forbidden')
        ->and(DB::table('invoicer_accounts')->where('id', $old)->value('active'))->toBeTrue()
        ->and(DB::table('invoicer_accounts')->where('id', $other)->value('active'))->toBeFalse()
        ->and(DB::table('audit_logs')->where('action', 'invoicer_account.activated')->count())->toBe(0);
});

it('az ELSŐ számlázófiók-aktiválás valódi szolgáltatónál is engedett — nincs mitől váltani (HUMAN-QUEUE #95 a, PR #101 review SHOULD 6)', function () {
    config()->set('ventpay.invoicing.driver', 'szamlazz');
    // The admin session is in the test world: its driver is the Számlázz.hu
    // test account once that key is set (A3).
    config()->set('ventpay.invoicing.szamlazz.test_agent_key', 'teszt-fiok-kulcs');

    // Egyetlen fiók sincs AKTÍVVÁ jelölve — ez nem váltás, hanem az első
    // kijelölés, tehát valódi szolgáltatónál is engedett.
    $first = ($this->invoicer)(false, 'szamlazz');

    ($this->post)("/admin/connectors/invoicers/{$first}/activate", 'owner', ['reason' => 'Az első kiállító fiók beállítása.'])
        ->assertRedirect('/admin/connectors');

    expect(DB::table('invoicer_accounts')->where('id', $first)->value('active'))->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'invoicer_account.activated')->count())->toBe(1);
});

it('a képernyő mutatja a leállítást és az okát', function () {
    ($this->post)("/admin/connectors/gateways/{$this->gatewayId}/stop", 'owner');

    $gateway = $this->withSession(($this->sessionAs)('owner'))->get('/admin/connectors')
        ->assertOk()->viewData('page')['props']['gateways'][0];

    expect($gateway['newChargesStoppedAt'])->not->toBeNull()
        ->and($gateway['newChargesStoppedReason'])->toBe('A kártyás szolgáltató karbantartás miatt szünetel.');
});

it('nem UUID azonosítóra 404, nem 500 — és a sikeres írást a képernyő visszaigazolja', function () {
    ($this->post)('/admin/connectors/gateways/nem-uuid/stop', 'owner')->assertNotFound();

    ($this->post)("/admin/connectors/gateways/{$this->gatewayId}/stop", 'owner')->assertSessionHas('connectorWritten', 'gateway_stopped');
});

it('NULL fiókról az első valódi fiókra vált — az nem két sor ugyanazzal a hitelesítővel (A3)', function () {
    config()->set('ventpay.invoicing.szamlazz.test_agent_key', 'teszt-fiok-kulcs');

    $old = ($this->invoicer)(true, 'null');
    $first = ($this->invoicer)(false, 'szamlazz');

    ($this->post)("/admin/connectors/invoicers/{$first}/activate", 'owner', ['reason' => 'A Számlázz.hu teszt fiók átveszi a null helyét.'])
        ->assertRedirect('/admin/connectors');

    expect(DB::table('invoicer_accounts')->where('id', $first)->value('active'))->toBeTrue()
        ->and(DB::table('invoicer_accounts')->where('id', $old)->value('active'))->toBeFalse();
});

it('a teszt világból az éles gateway-fiók nem érhető el az azonosítójával (ADR 0004 §11, U2c review)', function () {
    $live = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $live, 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_1LiveAccount', 'livemode' => true, 'credential_source' => 'env',
        'display_name' => 'Alpha éles', 'created_at' => now(), 'updated_at' => now(),
    ]);

    ($this->post)("/admin/connectors/gateways/{$live}/stop", 'owner')->assertSessionHasErrors();

    expect(DB::table('gateway_accounts')->where('id', $live)->value('new_charges_stopped_at'))->toBeNull();
});

<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * A parancspaletta keresője (ADR 0010): `POST /admin/search`.
 *
 * A kötött tenant és mód alatt fut, ezért az RLS szűr — a teszt azt méri,
 * hogy más tenant és a másik mód sora nem jön vissza, és hogy a szerepkör
 * pontosan azt engedi, amit a listaképernyők is.
 */
beforeEach(function () {
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'srch-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role, ?string $tenantId = null, ?string $mode = null): array => array_filter([
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $tenantId ?? $this->tenant->id,
        AdminScope::MODE_SESSION_KEY => $mode,
    ], fn ($v) => $v !== null);

    $this->customer = function (string $name, ?string $email, ?string $ref = null, ?string $tenantId = null): string {
        $id = (string) Str::uuid();
        DB::table('customers')->insert([
            'id' => $id, 'tenant_id' => $tenantId ?? $this->tenant->id, 'external_ref' => $ref ?? 'c-'.Str::random(8),
            'name' => $name, 'email' => $email, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    };

    $this->search = fn (string $q, string $role = 'finance', array $extra = []) => $this
        ->withSession(array_merge(($this->sessionAs)($role), $extra))
        ->postJson('/admin/search', ['q' => $q]);

    $this->hits = fn (string $q, string $role = 'finance') => ($this->search)($q, $role)->assertOk()->json('results');
});

it('név-prefixre megtalálja az ügyfelet, kis- és nagybetűtől függetlenül', function () {
    $id = ($this->customer)('Kovács Anna', 'anna@example.test');
    ($this->customer)('Nagy Béla', 'bela@example.test');

    $hits = ($this->hits)('kov');

    expect($hits)->toHaveCount(1)
        ->and($hits[0])->toMatchArray([
            'type' => 'customer', 'id' => $id, 'label' => 'Kovács Anna', 'sublabel' => 'anna@example.test',
            'href' => "/admin/customers/{$id}",
        ]);
});

it('@-ot tartalmazó kifejezésre e-mail-prefixet keres', function () {
    $id = ($this->customer)('Valaki', 'anna.kovacs@example.test');
    ($this->customer)('Anna Másik', 'masik@example.test');

    expect(array_column(($this->hits)('anna.k@'), 'id'))->toBe([])
        ->and(array_column(($this->hits)('anna.kovacs@exa'), 'id'))->toBe([$id]);
});

it('a külső azonosítóra (external_ref) pontos egyezéssel keres', function () {
    $id = ($this->customer)('Valaki', null, 'ext-0042');

    expect(array_column(($this->hits)('ext-0042'), 'id'))->toBe([$id])
        ->and(($this->hits)('ext-004'))->toBe([]);
});

it('négy számjegyre a kártya utolsó négy jegyéhez tartozó ügyfelet adja, márkával', function () {
    $id = ($this->customer)('Kártyás Kata', 'kata@example.test');
    DB::table('payment_methods')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'customer_id' => $id,
        'gateway_token' => 'pm_titkos', 'provider' => 'stripe', 'brand' => 'visa', 'last_four' => '4242',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $hits = ($this->hits)('4242');

    expect($hits)->toHaveCount(1)
        ->and($hits[0])->toMatchArray(['type' => 'customer', 'id' => $id, 'href' => "/admin/customers/{$id}"])
        ->and($hits[0]['label'])->toContain('•••• 4242')->toContain('visa')
        ->and(json_encode($hits))->not->toContain('pm_titkos');
});

it('UUID-ra pontos azonosító-keresés minden típusban', function () {
    $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
    $paymentId = (string) Str::uuid();
    DB::table('payments')->insert([
        'id' => $paymentId, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
        'customer_id' => $customerId, 'state' => 'succeeded', 'amount_minor' => 1000, 'currency' => 'HUF',
        'gateway_reference' => 'pi_x', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $byType = fn (string $q) => collect(($this->hits)($q))->pluck('id', 'type')->all();

    expect($byType($paymentId))->toBe(['payment' => $paymentId])
        ->and($byType($documentId))->toBe(['document' => $documentId])
        ->and($byType($customerId))->toBe(['customer' => $customerId]);
});

it('a gateway-referenciára a tárolt értékkel egyezik, és a találat nem viszi ki', function () {
    $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    $paymentId = (string) Str::uuid();
    DB::table('payments')->insert([
        'id' => $paymentId, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
        'customer_id' => DB::table('billing_documents')->where('id', $documentId)->value('customer_id'),
        'state' => 'succeeded', 'amount_minor' => 1000, 'currency' => 'HUF',
        'gateway_reference' => 'pi_3Qabc', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $hits = ($this->hits)('pi_3Qabc');

    expect($hits)->toHaveCount(1)
        ->and($hits[0])->toMatchArray(['type' => 'payment', 'id' => $paymentId, 'href' => "/admin/payments/{$paymentId}"])
        ->and(json_encode($hits))->not->toContain('pi_3Qabc');
});

it('a fiskális bizonylatszámra a bizonylatot adja', function () {
    $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    $accountId = (string) Str::uuid();
    DB::table('invoicer_accounts')->insert([
        'id' => $accountId, 'tenant_id' => $this->tenant->id, 'provider' => 'null', 'active' => false,
        'display_name' => 'Számlázó', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $fiscalId = (string) Str::uuid();
    DB::table('fiscal_documents')->insert([
        'id' => $fiscalId, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
        'invoicer_account_id' => $accountId, 'kind' => 'invoice', 'state' => 'issued', 'number' => 'VP-2026-00001', 'external_id' => 'sz-77', 'issued_at' => now(),
        'idempotency_key' => 'fiscal-'.$fiscalId, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $hits = ($this->hits)('VP-2026-00001');

    expect($hits)->toHaveCount(1)
        ->and($hits[0])->toMatchArray(['type' => 'document', 'id' => $documentId, 'label' => 'VP-2026-00001', 'href' => "/admin/documents/{$documentId}"])
        ->and(array_column(($this->hits)('sz-77'), 'id'))->toBe([$documentId]);
});

it('két karakternél rövidebb kifejezésre üres, és a %/_ nem helyettesítő karakter', function () {
    ($this->customer)('Kovács Anna', 'anna@example.test');

    expect(($this->hits)('k'))->toBe([])
        ->and(($this->hits)('%%'))->toBe([])
        ->and(($this->hits)('__'))->toBe([]);
});

it('típusonként legfeljebb öt találat', function () {
    foreach (range(1, 8) as $i) {
        ($this->customer)("Sorozat {$i}", "s{$i}@example.test");
    }

    expect(($this->hits)('sorozat'))->toHaveCount(5);
});

it('másik tenant sora nem jön vissza — sem név, sem azonosító szerint', function () {
    $other = Tenant::create(['slug' => 'srch-beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    $foreign = app(TenantContext::class)->runFor(
        $other->id,
        fn () => ($this->customer)('Idegen Ida', 'ida@example.test', null, $other->id),
        Mode::Test,
    );

    expect(($this->hits)('idegen'))->toBe([])
        ->and(($this->hits)($foreign))->toBe([])
        ->and(($this->hits)('ida@'))->toBe([]);
});

it('a másik világ (élő) sora nem jön vissza teszt módban, és fordítva sem', function () {
    $live = app(TenantContext::class)->runFor(
        $this->tenant->id,
        fn () => ($this->customer)('Élő Elemér', 'elemer@example.test'),
        Mode::Live,
    );

    expect(($this->hits)('élő'))->toBe([]);

    $inLive = ($this->search)('élő', 'finance', [AdminScope::MODE_SESSION_KEY => 'live'])->assertOk()->json('results');

    expect(array_column($inLive, 'id'))->toBe([$live]);
});

it('tenant nélküli munkamenetre üres találatlista, nem hiba', function () {
    ($this->customer)('Kovács Anna', 'anna@example.test');

    $this->withSession([
        RequireAdminSession::SIGNED_IN_AT => time(),
        RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['finance']),
    ])->postJson('/admin/search', ['q' => 'kov'])->assertOk()->assertExactJson(['results' => []]);
});

it('szerepkör szerint szűr: readonly semmit, support csak ügyfelet, finance mindent', function () {
    $customerId = ($this->customer)('Kovács Anna', 'anna@example.test');
    $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    $paymentId = (string) Str::uuid();
    DB::table('payments')->insert([
        'id' => $paymentId, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
        'customer_id' => $customerId, 'state' => 'succeeded', 'amount_minor' => 1000, 'currency' => 'HUF',
        'gateway_reference' => 'pi_z', 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(($this->hits)('kov', 'readonly'))->toBe([])
        ->and(array_column(($this->hits)('kov', 'support'), 'type'))->toBe(['customer'])
        ->and(($this->hits)($paymentId, 'support'))->toBe([])
        ->and(array_column(($this->hits)($paymentId, 'finance'), 'type'))->toBe(['payment']);
});

it('nem hagy nyomot: a keresés nem kerül auditba', function () {
    ($this->customer)('Kovács Anna', 'anna@example.test');
    $before = DB::table('audit_logs')->count();

    ($this->hits)('kov');

    expect(DB::table('audit_logs')->count())->toBe($before);
});

it('munkamenet nélkül nem fér hozzá', function () {
    $this->postJson('/admin/search', ['q' => 'kov'])->assertStatus(401);
});

it('a keresésnek saját, szűkebb sebességkorlátja van', function () {
    config()->set('ventpay.api.admin_search_rate_limit_per_minute', 3);

    foreach (range(1, 3) as $_) {
        ($this->search)('kov')->assertOk();
    }

    ($this->search)('kov')->assertStatus(429);
});

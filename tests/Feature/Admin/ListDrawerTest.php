<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * A lista oldalsó fiókja, `?open=<id>` (UI v2 U5): az URL tartja, mély link
 * is nyitja, az idővonalat a Domain lekérdezései adják, és csak a bérlő és a
 * világ sorát mutatja — egy idegen azonosító ugyanaz a „nincs", mint egy kitalált.
 */
beforeEach(function () {
    Queue::fake();
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'drw-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role = 'finance'): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];

    $this->drawer = fn (string $list, ?string $id, string $role = 'finance') => $this->withSession(($this->sessionAs)($role))
        ->get("/admin/{$list}".($id === null ? '' : "?open={$id}"))->assertOk()->viewData('page')['props']['drawer'];

    $this->payment = function (): array {
        $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
        $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
        $id = (string) Str::uuid();
        DB::table('payments')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId, 'customer_id' => $customerId,
            'state' => 'failed', 'amount_minor' => 16_510, 'currency' => 'HUF',
            'gateway_reference' => 'pi_titkos_szolgaltatoi_azonosito', 'failure_code' => 'declined',
            'created_at' => now()->subHour(), 'updated_at' => now(),
        ]);

        return [$id, $documentId];
    };
});

it('nyitott azonosító nélkül nincs fiók; az azonosítóval az URL nyitja, mély linkről is', function () {
    [$id] = ($this->payment)();

    expect(($this->drawer)('payments', null))->toBeNull();

    $drawer = ($this->drawer)('payments', $id);

    expect($drawer['id'])->toBe($id)->and($drawer['kind'])->toBe('payments');
});

it('a fizetés fiókja: mezők, formázott összeg, idővonal a kísérletekből, visszatérítésből, vitából — szolgáltatói azonosító nélkül', function () {
    [$id] = ($this->payment)();

    DB::table('payment_attempts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'payment_id' => $id, 'ordinal' => 1,
        'idempotency_key' => 'idem-titkos-kulcs', 'off_session' => true, 'state' => 'failed', 'failure_code' => 'declined',
        'gateway_reference' => 'pi_titkos_kiserlet', 'attempted_at' => now()->subMinutes(50), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('refunds')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'payment_id' => $id, 'amount_minor' => 1_000,
        'currency' => 'HUF', 'state' => 'succeeded', 'reason_code' => 'requested_by_customer',
        'gateway_reference' => 're_titkos_visszaterites', 'refunded_at' => now()->subMinutes(20), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('disputes')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'payment_id' => $id,
        'gateway_reference' => 'dp_titkos_vita', 'state' => 'needs_response', 'reason' => 'fraudulent',
        'amount_minor' => 16_510, 'currency' => 'HUF', 'opened_at' => now()->subMinutes(10), 'respond_by' => now()->addDays(7),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $drawer = ($this->drawer)('payments', $id);
    $fields = array_column($drawer['fields'], 'value', 'key');

    expect($fields['state'])->toBe('failed')
        ->and($fields['amount'])->not->toContain('16510')->and($fields['amount'])->toBeString()
        ->and(array_column($drawer['timeline'], 'kind'))->toBe(['payment.created', 'payment.attempt', 'payment.refund', 'payment.dispute'])
        ->and($drawer['timeline'][1])->toMatchArray(['state' => 'failed', 'code' => 'declined'])
        // Időrendben, UTC-ben.
        ->and(array_column($drawer['timeline'], 'at'))->toBe(collect(array_column($drawer['timeline'], 'at'))->sort()->values()->all());

    $raw = json_encode($drawer, JSON_THROW_ON_ERROR);

    expect($raw)->not->toContain('pi_titkos')->not->toContain('re_titkos')->not->toContain('dp_titkos')
        ->not->toContain('idem-titkos')->not->toContain('gateway');
});

it('a fiók metadata-ja CSAK olvasható: egyik erőforrásnak sincs metadata-tárolója', function () {
    [$id] = ($this->payment)();

    $drawer = ($this->drawer)('payments', $id);

    expect($drawer['metadata'])->toBe([])->and($drawer['metadataEditable'])->toBeFalse();
});

it('idegen vagy kitalált azonosító ugyanaz: a fiók üres (null), nem hiba és nem más bérlő sora', function () {
    $beta = Tenant::create(['slug' => 'drw-beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    $foreign = app(TenantContext::class)->runFor($beta->id, function () use ($beta) {
        $doc = $this->createBillingDocument($beta->id, 'HUF');
        $cust = (string) DB::table('billing_documents')->where('id', $doc)->value('customer_id');
        $id = (string) Str::uuid();
        DB::table('payments')->insert([
            'id' => $id, 'tenant_id' => $beta->id, 'billing_document_id' => $doc, 'customer_id' => $cust,
            'state' => 'failed', 'amount_minor' => 5, 'currency' => 'HUF', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }, Mode::Test);

    expect(($this->drawer)('payments', $foreign))->toBeNull()
        ->and(($this->drawer)('payments', (string) Str::uuid()))->toBeNull();
});

it('a másik világ (live) sora a test munkamenetben nem nyílik meg', function () {
    [$id] = ($this->payment)();

    $live = $this->withSession(($this->sessionAs)() + [AdminScope::MODE_SESSION_KEY => 'live'])
        ->get("/admin/payments?open={$id}")->assertOk()->viewData('page')['props']['drawer'];

    expect($live)->toBeNull();
});

it('a fiók a lista szerepkörét követi: a support a fizetés fiókját sem kapja', function () {
    [$id] = ($this->payment)();

    $this->withSession(($this->sessionAs)('support'))->get("/admin/payments?open={$id}")->assertForbidden();
});

it('részleges újratöltés (Inertia partial) csak a fiókot kéri — egy kis kérés', function () {
    [$id] = ($this->payment)();

    $version = $this->withSession(($this->sessionAs)())->get('/admin/payments')->viewData('page')['version'];

    $response = $this->withSession(($this->sessionAs)())->withHeaders([
        'X-Inertia' => 'true', 'X-Inertia-Version' => $version,
        'X-Inertia-Partial-Component' => 'Payments', 'X-Inertia-Partial-Data' => 'drawer',
    ])->get("/admin/payments?open={$id}")->assertOk();

    expect($response->json('props.drawer.id'))->toBe($id)
        // A lista sorait nem újraolvassa: nincs a válaszban.
        ->and($response->json('props'))->not->toHaveKey('payments');
});

it('az előfizetés fiókja: az állapotváltások idővonala a Domain lekérdezéséből', function () {
    $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    $subId = (string) DB::table('billing_documents')->where('id', $documentId)->value('subscription_id');

    foreach ([[null, 'incomplete', 'system', 30], ['incomplete', 'active', 'system', 20], ['active', 'past_due', 'correction', 10]] as [$from, $to, $reason, $ago]) {
        DB::table('subscription_events')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'subscription_id' => $subId,
            'from_state' => $from, 'to_state' => $to, 'reason' => $reason, 'reason_code' => $reason, 'actor_type' => 'system',
            'occurred_at' => now()->subMinutes($ago), 'created_at' => now(),
        ]);
    }

    $drawer = ($this->drawer)('subscriptions', $subId, 'readonly');

    expect(array_column($drawer['timeline'], 'state'))->toBe(['incomplete', 'active', 'past_due'])
        ->and(array_column($drawer['timeline'], 'code'))->toBe(['system', 'system', 'correction'])
        ->and(array_column($drawer['fields'], 'key'))->toContain('state', 'periodEnd');
});

it('a behajtási folyamat fiókja: indulás, kísérletek, vég', function () {
    $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    $document = DB::table('billing_documents')->where('id', $documentId)->first();
    $id = (string) Str::uuid();
    DB::table('dunning_processes')->insert([
        'id' => $id, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
        'subscription_id' => $document->subscription_id, 'customer_id' => $document->customer_id,
        'state' => 'exhausted', 'attempts' => 1, 'started_at' => now()->subDays(3), 'last_failure_code' => 'declined',
        'ended_at' => now()->subDay(), 'ended_reason' => 'schedule_spent', 'created_at' => now()->subDays(3), 'updated_at' => now(),
    ]);
    DB::table('dunning_attempts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'dunning_process_id' => $id, 'attempt' => 1,
        'scheduled_for' => now()->subDays(2), 'attempted_at' => now()->subDays(2), 'outcome' => 'failed', 'failure_code' => 'declined',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $drawer = ($this->drawer)('dunning', $id);

    expect(array_column($drawer['timeline'], 'kind'))->toBe(['dunning.started', 'dunning.attempt', 'dunning.ended'])
        ->and($drawer['timeline'][1])->toMatchArray(['state' => 'failed', 'code' => 'declined']);
});

it('az ügyfél fiókja (support): név, e-mail, létrehozás — személyes adat csak a support+ listán', function () {
    $id = (string) Str::uuid();
    DB::table('customers')->insert([
        'id' => $id, 'tenant_id' => $this->tenant->id, 'external_ref' => 'c-1', 'name' => 'Kovács Béla',
        'email' => 'bela@example.test', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $drawer = ($this->drawer)('customers', $id, 'support');

    expect(array_column($drawer['fields'], 'value', 'key'))->toMatchArray(['name' => 'Kovács Béla', 'email' => 'bela@example.test'])
        ->and(array_column($drawer['timeline'], 'kind'))->toBe(['customer.created']);

    $this->withSession(($this->sessionAs)('readonly'))->get("/admin/customers?open={$id}")->assertForbidden();
});

it('a token-pénztárca fiókja: egyenleg, és a mozgások időrendben, előjeles egységekkel', function () {
    $wallets = app(TokenWallets::class);
    $wallet = $wallets->open(app(Customers::class)->create('Béta Kft.')->id, 'ai-tokens');
    $wallets->purchase($wallet->id, 1_000, 'p-1', now()->addMonth());
    $wallets->consume($wallet->id, 300, 'k-'.$wallet->id);

    $drawer = ($this->drawer)('tokens', $wallet->id);

    expect(array_column($drawer['timeline'], 'kind'))->toBe(['token.purchase', 'token.consumption'])
        ->and(array_column($drawer['timeline'], 'amount'))->toBe(['1000', '-300'])
        ->and(array_column($drawer['fields'], 'value', 'key')['balance'])->toBe(700);
});

it('a bizonylat fiókja: állapot, összegek formázva, a fizetések az idővonalon', function () {
    [, $documentId] = ($this->payment)();

    $drawer = ($this->drawer)('documents', $documentId);
    $fields = array_column($drawer['fields'], 'value', 'key');

    expect($fields['total'])->toBeString()->and($fields['total'])->not->toBe('')
        ->and(array_column($drawer['timeline'], 'kind'))->toContain('payment.attempt');
});

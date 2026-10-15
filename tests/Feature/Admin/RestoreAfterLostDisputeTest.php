<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Dunning\Domain\Contracts\DisputeHolds;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * HUMAN-QUEUE #105 (b): az újraaktiválás gomb elvesztett vita után — ugyanaz a
 * Domain-művelet, mint a `ventpay:restore-after-lost-dispute` parancsé
 * (`DisputeHolds::restore`), owner-only, indoklással, auditálva,
 * idempotencia-kulccsal.
 */
beforeEach(function () {
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'rst-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->other = Tenant::create(['slug' => 'rst-beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role, ?string $tenantId = null): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $tenantId ?? $this->tenant->id,
    ];

    // Egy elvesztett vita miatt `unpaid` előfizetés, tartással.
    $this->held = fn (?string $tenantId = null): array => app(TenantContext::class)->runFor($tenantId ?? $this->tenant->id, function () use ($tenantId): array {
        $tenantId ??= $this->tenant->id;
        $documentId = $this->createBillingDocument($tenantId, 'HUF');
        $subscriptionId = (string) DB::table('billing_documents')->where('id', $documentId)->value('subscription_id');

        // The ordinary road to `unpaid`: a state change needs its event row.
        $subscriptions = app(Subscriptions::class);
        $subscriptions->transition($subscriptionId, SubscriptionState::PastDue, 'dunning');
        $subscriptions->transition($subscriptionId, SubscriptionState::Unpaid, 'dispute_lost');

        app(DisputeHolds::class)->hold($subscriptionId, (string) Str::uuid(), $documentId);

        return [$subscriptionId, $documentId];
    }, Mode::Test);

    $this->restore = fn (string $subscription, string $as = 'owner', ?string $key = null, array $body = ['reason' => 'Az ügyfél másképp rendezte a vitatott összeget.']) => $this
        ->withSession(($this->sessionAs)($as))
        ->withHeaders($key === '' ? [] : ['Idempotency-Key' => $key ?? (string) Str::uuid()])
        ->postJson("/admin/subscriptions/{$subscription}/restore-after-dispute", $body);
});

it('az owner visszaállítja: aktív lesz, a tartás lezárul, az audit hivatkozással rögzít', function () {
    [$subscription] = ($this->held)();

    ($this->restore)($subscription)->assertOk()->assertJsonPath('restored', true);

    expect(DB::table('subscriptions')->where('id', $subscription)->value('state'))->toBe('active')
        ->and(DB::table('dunning_dispute_holds')->where('subscription_id', $subscription)->value('end_reason'))->toBe('restored');

    $audit = DB::table('audit_logs')->where('action', 'subscription.restored_after_lost_dispute')->first();
    $changes = json_decode((string) $audit->changes, true);

    expect($audit->actor_id)->toBe('sso-anna')
        ->and($changes)->not->toHaveKey('reason')
        ->and(app(Reasons::class)->find($changes['reason_ref']))->toBe('Az ügyfél másképp rendezte a vitatott összeget.');
});

it('csak az owner: finance és admin 403, a tartás érintetlen', function (string $role) {
    [$subscription] = ($this->held)();

    ($this->restore)($subscription, $role)->assertForbidden();

    expect(DB::table('subscriptions')->where('id', $subscription)->value('state'))->toBe('unpaid')
        ->and(DB::table('dunning_dispute_holds')->whereNull('ended_at')->count())->toBe(1);
})->with(['admin', 'finance', 'support', 'readonly']);

it('indoklás és kulcs nélkül nincs írás', function (array $body, ?string $key) {
    [$subscription] = ($this->held)();

    expect(($this->restore)($subscription, 'owner', $key, $body)->status())->toBeIn([400, 422])
        ->and(DB::table('subscriptions')->where('id', $subscription)->value('state'))->toBe('unpaid');
})->with([
    'no reason' => [['reason' => ''], null],
    'short reason' => [['reason' => 'rövid'], null],
    'no key' => [['reason' => 'Elég hosszú indoklás.'], ''],
]);

it('IDEMPOTENCIA: ugyanaz a kulcs egyszer fut; új kulccsal a tartás nélküli előfizetés 404, nem csendes siker', function () {
    [$subscription] = ($this->held)();
    $key = (string) Str::uuid();

    $first = ($this->restore)($subscription, 'owner', $key)->assertOk();
    $replay = ($this->restore)($subscription, 'owner', $key)->assertOk()->assertHeader('Idempotent-Replay', 'true');

    expect($replay->getContent())->toBe($first->getContent())
        ->and(DB::table('audit_logs')->where('action', 'subscription.restored_after_lost_dispute')->count())->toBe(1);

    ($this->restore)($subscription)->assertNotFound();

    expect(DB::table('audit_logs')->where('action', 'subscription.restored_after_lost_dispute')->count())->toBe(1);
});

it('másik tenant előfizetése 404, és a tartása érintetlen', function () {
    [$foreign] = ($this->held)($this->other->id);

    ($this->restore)($foreign)->assertNotFound();

    expect(app(TenantContext::class)->runFor($this->other->id, fn () => DB::table('subscriptions')->where('id', $foreign)->value('state'), Mode::Test))->toBe('unpaid');
});

it('a fizetés oldala csak az ownernek és csak tartás esetén ajánlja fel a gombot', function () {
    [$subscription, $documentId] = ($this->held)();
    $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
    $payment = (string) Str::uuid();
    DB::table('payments')->insert([
        'id' => $payment, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId, 'customer_id' => $customerId,
        'state' => 'succeeded', 'amount_minor' => 10_000, 'currency' => 'HUF', 'gateway_reference' => 'x',
        'settled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->withSession(($this->sessionAs)('owner'))->get("/admin/payments/{$payment}")
        ->assertInertia(fn (Assert $page) => $page->where('restore.subscriptionId', $subscription)->etc());
    $this->withSession(($this->sessionAs)('finance'))->get("/admin/payments/{$payment}")
        ->assertInertia(fn (Assert $page) => $page->where('restore', null)->etc());

    ($this->restore)($subscription)->assertOk();
    $this->withSession(($this->sessionAs)('owner'))->get("/admin/payments/{$payment}")
        ->assertInertia(fn (Assert $page) => $page->where('restore', null)->etc());
});

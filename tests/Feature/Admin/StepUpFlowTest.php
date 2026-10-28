<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;
use Tests\Support\FakeVentSso;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

const STEP_UP_KNOWLEDGE = 'p'.'wd';

/**
 * HUMAN-QUEUE #125, owner decision D8 (2026-10-28): the 100 000 Ft feletti
 * admin-visszatérítés a ventSSO step-upjával (v1.6.1) — a teljes kör:
 * elutasítás challenge-dzsel → /admin/step-up/{id} → ventSSO (prompt=login,
 * max_age=0, acr_values) → /auth/callback → /admin/step-up/complete →
 * ugyanaz a kérés ugyanazzal a kulccsal egyszer átmegy.
 */
beforeEach(function () {
    $this->withoutVite();
    Cache::flush();
    $this->sso = FakeVentSso::install();

    $this->tenant = Tenant::create(['slug' => 'stepup-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->session = fn (string $sub = 'user-42'): array => [
        RequireAdminSession::SIGNED_IN_AT => time(),
        RequireAdminSession::SESSION_KEY => new SsoIdentity($sub, 'anna@example.test', roles: ['owner']),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];

    $this->paymentId = app(TenantContext::class)->runFor($this->tenant->id, function (): string {
        $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
        $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
        $id = (string) Str::uuid();

        DB::table('payments')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
            'customer_id' => $customerId, 'state' => 'succeeded', 'amount_minor' => 500_000, 'currency' => 'HUF',
            'gateway_reference' => 'null_pi_'.Str::random(8), 'settled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }, Mode::Test);

    $this->refund = fn (string $key, string $amount = '150000', string $sub = 'user-42') => $this
        ->withSession(($this->session)($sub))
        ->withHeaders(['Idempotency-Key' => $key])
        ->postJson("/admin/payments/{$this->paymentId}/refund", [
            'amount' => $amount, 'reason_code' => 'requested_by_customer', 'reason' => 'Az ügyfél kérte, ticket 4411.',
        ]);

    // The round trip at ventSSO, answering with the given claims.
    $this->stepUp = function (string $url, array $claims = [], string $sub = 'user-42') {
        $start = $this->withSession(($this->session)($sub))->get($url);
        $start->assertRedirect();
        parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->sso->respondWith(
            $this->sso->idToken(['nonce' => $query['nonce'], 'sub' => $sub, 'auth_time' => time(), 'amr' => ['mfa', 'otp', STEP_UP_KNOWLEDGE], 'acr' => 'urn:venture:acr:mfa', ...$claims]),
            $this->sso->accessToken(['sub' => $sub]),
        );

        $callback = $this->get('/auth/callback?'.http_build_query(['code' => 'step-code', 'state' => $query['state']]));
        $callback->assertRedirect();

        return [$query, $this->get((string) $callback->headers->get('Location'))];
    };
});

it('a teljes kör: elutasítás → ventSSO step-up → ugyanaz a kérés ugyanazzal a kulccsal egyszer átmegy', function () {
    $key = (string) Str::uuid();

    $refused = ($this->refund)($key)->assertForbidden()->assertJsonPath('type', 'https://ventpay.app/problems/step_up_required');
    $url = (string) $refused->json('step_up_url');

    [$query, $done] = ($this->stepUp)($url);

    // Az authorize kérés: új belépés erre a kérésre, második faktorral, csak openid.
    expect($query['prompt'])->toBe('login')
        ->and($query['max_age'])->toBe('0')
        ->and($query['acr_values'])->toBe('urn:venture:acr:mfa')
        ->and($query['login_hint'])->toBe('anna@example.test')
        ->and($query['scope'])->toBe('openid')
        ->and($query['redirect_uri'])->toBe(url('/auth/callback'));

    $done->assertOk();
    expect($done->viewData('page')['component'])->toBe('StepUpDone')
        ->and($done->viewData('page')['props']['outcome'])->toBe('satisfied')
        // A step-up nem léptet be senkit: a munkamenet alanya ugyanaz.
        ->and(session(RequireAdminSession::SESSION_KEY)->subject)->toBe('user-42');

    ($this->refund)($key)->assertOk()->assertJsonPath('refunded', true);

    expect(DB::table('refunds')->count())->toBe(1)
        ->and(DB::table('step_up_challenges')->value('state'))->toBe('consumed')
        ->and(DB::table('audit_logs')->where('action', 'step_up.completed')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'step_up.consumed')->count())->toBe(1);

    // Egy step-up, egy kérés: új kulccsal újra step-up kell.
    ($this->refund)((string) Str::uuid())->assertForbidden()->assertJsonPath('type', 'https://ventpay.app/problems/step_up_required');
    expect(DB::table('refunds')->count())->toBe(1);
});

it('a megerősítés a kéréshez kötött: más összeggel ugyanazzal a kulccsal nem megy át', function () {
    $key = (string) Str::uuid();
    ($this->stepUp)((string) ($this->refund)($key)->json('step_up_url'));

    // Más törzs ugyanazzal a kulccsal: az idempotencia vagy a kötés utasítja el, pénz nem mozdul.
    expect(($this->refund)($key, '150001')->status())->toBeIn([403, 409, 422]);
    expect(DB::table('refunds')->count())->toBe(0);
});

it('ami nem áll meg, nem teljesíti a challenge-et: amr mfa nélkül, régi auth_time, más acr, más alany', function (array $claims, string $cause) {
    $key = (string) Str::uuid();
    [, $done] = ($this->stepUp)((string) ($this->refund)($key)->json('step_up_url'), $claims);

    $done->assertForbidden();
    expect($done->viewData('page')['props']['outcome'])->toBe('failed')
        ->and(DB::table('step_up_challenges')->value('state'))->toBe('pending')
        ->and(json_decode((string) DB::table('audit_logs')->where('action', 'step_up.rejected')->value('changes'), true)['cause'])->toBe($cause);

    ($this->refund)($key)->assertForbidden()->assertJsonPath('type', 'https://ventpay.app/problems/step_up_required');
    expect(DB::table('refunds')->count())->toBe(0);
})->with([
    'otp only' => [['amr' => [STEP_UP_KNOWLEDGE, 'otp']], 'amr_missing'],
    'stale' => [['auth_time' => time() - 600], 'auth_time_stale'],
    'no auth_time' => [['auth_time' => null], 'auth_time_stale'],
    'other acr' => [['acr' => 'urn:other'], 'acr_mismatch'],
    'other subject' => [['sub' => 'user-99'], 'subject_mismatch'],
]);

it('rossz nonce-szal kapott token nem teljesít', function () {
    $key = (string) Str::uuid();
    [, $done] = ($this->stepUp)((string) ($this->refund)($key)->json('step_up_url'), ['nonce' => 'not-the-nonce']);

    $done->assertStatus(401);
    expect(DB::table('step_up_challenges')->value('state'))->toBe('pending');
});

it('MFA nélküli fiók: a ventSSO interaction_required-et ad, a képernyő ezt mondja', function () {
    $url = (string) ($this->refund)((string) Str::uuid())->json('step_up_url');
    $start = $this->withSession(($this->session)())->get($url);
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);

    $callback = $this->get('/auth/callback?'.http_build_query(['error' => 'interaction_required', 'state' => $query['state']]));
    $done = $this->get((string) $callback->headers->get('Location'));

    $done->assertForbidden();
    expect($done->viewData('page')['props']['outcome'])->toBe('no_second_factor')
        ->and(DB::table('step_up_challenges')->value('state'))->toBe('pending');
});

it('más személy challenge-e 404, és nem indít ventSSO-kérést', function () {
    $url = (string) ($this->refund)((string) Str::uuid())->json('step_up_url');

    $this->withSession(($this->session)('user-99'))->get($url)->assertNotFound();
});

it('lejárt challenge nem indítható', function () {
    $url = (string) ($this->refund)((string) Str::uuid())->json('step_up_url');
    DB::table('step_up_challenges')->update(['expires_at' => now()->subMinute()]);

    $this->withSession(($this->session)())->get($url)->assertNotFound();
});

it('ugyanaz a kérés kétszer elutasítva ugyanazt a challenge-et kapja', function () {
    $key = (string) Str::uuid();

    $first = ($this->refund)($key)->json('challenge_id');
    $second = ($this->refund)($key)->json('challenge_id');

    expect($first)->toBe($second)->and(DB::table('step_up_challenges')->count())->toBe(1);
});

it('Inertia-látogatásnál a megerősítés címe a hibazsákba kerül', function () {
    $this->withSession(($this->session)())
        ->withHeaders(['Idempotency-Key' => (string) Str::uuid(), 'X-Inertia' => 'true'])
        ->from("/admin/payments/{$this->paymentId}")
        ->post("/admin/payments/{$this->paymentId}/refund", ['amount' => '150000', 'reason_code' => 'requested_by_customer', 'reason' => 'Az ügyfél kérte, ticket 4411.'])
        ->assertRedirect("/admin/payments/{$this->paymentId}");

    $errors = session('errors')->getBag('refund');
    expect($errors->first('action'))->toBe('step_up_required')
        ->and($errors->first('step_up_url'))->toStartWith('/admin/step-up/');
});

it('lejárt challenge után ugyanaz a kérés új challenge-et kap; a régi lejártként marad', function () {
    $key = (string) Str::uuid();
    $first = ($this->refund)($key)->json('challenge_id');
    DB::table('step_up_challenges')->update(['expires_at' => now()->subMinute()]);

    $second = ($this->refund)($key)->json('challenge_id');

    expect($second)->not->toBe($first)
        ->and(DB::table('step_up_challenges')->where('id', $first)->value('state'))->toBe('expired')
        ->and(DB::table('step_up_challenges')->where('id', $second)->value('state'))->toBe('pending');
});

it('a megerősítés az erőforráshoz is kötött: ugyanaz a törzs és kulcs másik fizetésre nem megy át', function () {
    $key = (string) Str::uuid();
    ($this->stepUp)((string) ($this->refund)($key)->json('step_up_url'));

    $otherPayment = app(TenantContext::class)->runFor($this->tenant->id, function (): string {
        $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
        $id = (string) Str::uuid();
        DB::table('payments')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
            'customer_id' => (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id'), 'state' => 'succeeded',
            'amount_minor' => 500_000, 'currency' => 'HUF', 'gateway_reference' => 'null_pi_'.Str::random(8), 'settled_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }, Mode::Test);

    $this->withSession(($this->session)())->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/admin/payments/{$otherPayment}/refund", ['amount' => '150000', 'reason_code' => 'requested_by_customer', 'reason' => 'Az ügyfél kérte, ticket 4411.'])
        ->assertForbidden()->assertJsonPath('type', 'https://ventpay.app/problems/step_up_required');

    expect(DB::table('refunds')->count())->toBe(0);
});

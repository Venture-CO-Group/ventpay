<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Fx\Domain\AppliedRate;
use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\FxConversion;
use App\Modules\Fx\Domain\FxRateTooOld;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * U9 (ADR 0005): az admin felület emberi visszatérítése és jóváírása.
 *
 * A sorrend: szerepkör (route) → tenant-hatókör (404) → a Domain plafonja
 * (visszatérítendő / jóváírható) → referenciaösszeg → LIMIT → STEP-UP →
 * végrehajtás a meglévő Domain-szerződésen. A step-up fail-closed: amíg a
 * ventSSO nem adja (HUMAN-QUEUE #125), a küszöb (100 000 Ft) FELETTI művelet
 * senkinek nem megy, az ownernek sem. Vészút nincs (D11).
 */
beforeEach(function () {
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'mny-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->other = Tenant::create(['slug' => 'mny-beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role, ?string $tenantId = null, string $sub = 'sso-anna'): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity($sub, roles: [$role]),
        AdminScope::SESSION_KEY => $tenantId ?? $this->tenant->id,
    ];

    // Egy beszedett fizetés közvetlen beszúrással; a Null gateway fogadja a refundot.
    $this->payment = fn (int $amount = 200_000, string $currency = 'HUF', ?string $tenantId = null): string => app(TenantContext::class)->runFor($tenantId ?? $this->tenant->id, function () use ($amount, $currency, $tenantId): string {
        $tenantId ??= $this->tenant->id;
        $documentId = $this->createBillingDocument($tenantId, $currency);
        $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
        $id = (string) Str::uuid();

        DB::table('payments')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'billing_document_id' => $documentId,
            'customer_id' => $customerId, 'state' => 'succeeded', 'amount_minor' => $amount, 'currency' => $currency,
            'gateway_reference' => 'null_pi_'.Str::random(8), 'settled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }, Mode::Test);

    $this->limit = fn (string $role, int $perTransaction, ?int $daily = null) => DB::table('role_limits')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'role' => $role,
        'per_transaction_limit_minor' => $perTransaction, 'daily_limit_minor' => $daily ?? $perTransaction,
        'currency' => 'HUF', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->refund = fn (string $payment, array $body, string $as = 'finance', ?string $key = null, ?string $tenantId = null) => $this
        ->withSession(($this->sessionAs)($as, $tenantId))
        ->withHeaders($key === '' ? [] : ['Idempotency-Key' => $key ?? (string) Str::uuid()])
        ->postJson("/admin/payments/{$payment}/refund", $body + ['reason_code' => 'requested_by_customer', 'reason' => 'Az ügyfél kérte, ticket 4411.']);

    $this->refunds = fn () => DB::table('refunds')->count();
});

it('a finance a limiten belül visszatérít: a Domain refundján át, indoklás hivatkozással, auditálva', function () {
    ($this->limit)('finance', 100_000);
    $payment = ($this->payment)();

    ($this->refund)($payment, ['amount' => '60000'])->assertOk()->assertJsonPath('refunded', true);

    $refund = DB::table('refunds')->first();
    expect((int) $refund->amount_minor)->toBe(60_000)
        ->and($refund->reason_code)->toBe('requested_by_customer')
        ->and($refund->payment_id)->toBe($payment);

    $audit = DB::table('audit_logs')->where('action', 'admin.refund.performed')->first();
    $changes = json_decode((string) $audit->changes, true);

    expect($audit->actor_type)->toBe('member')
        ->and($audit->actor_id)->toBe('sso-anna')
        ->and($audit->resource_id)->toBe($payment)
        // A hivatkozás, soha nem a szöveg.
        ->and($changes)->not->toHaveKey('reason')
        ->and(app(Reasons::class)->find($changes['reason_ref']))->toBe('Az ügyfél kérte, ticket 4411.')
        ->and($changes['amount_minor'])->toBe(60_000)
        ->and($changes['reference_minor'])->toBe(60_000)
        ->and($changes['fx_rate_ids'])->toBe([]);
});

it('support és readonly nem érheti el, sem a nem finance szerepkör', function (string $role) {
    ($this->limit)('finance', 100_000);
    $payment = ($this->payment)();

    ($this->refund)($payment, ['amount' => '1000'], $role)->assertForbidden();

    expect(($this->refunds)())->toBe(0);
})->with(['support', 'readonly']);

it('indoklás nélkül, kulcs nélkül, vagy értelmetlen összeggel nincs írás', function (array $body, ?string $key) {
    ($this->limit)('finance', 100_000);
    $payment = ($this->payment)();

    $response = ($this->refund)($payment, $body, 'finance', $key);

    expect($response->status())->toBeIn([400, 422])
        ->and(($this->refunds)())->toBe(0);
})->with([
    'no reason' => [['amount' => '1000', 'reason' => ''], null],
    'short reason' => [['amount' => '1000', 'reason' => 'rövid'], null],
    'no key' => [['amount' => '1000'], ''],
    'float amount' => [['amount' => '10.5'], null],
    'string amount' => [['amount' => '1e3'], null],
    'zero' => [['amount' => '0'], null],
    'negative' => [['amount' => '-5'], null],
    'free-text code' => [['amount' => '1000', 'reason_code' => 'Az ügyfél kérte'], null],
]);

it('LIMIT szerepkörönként: a tranzakciós limit felett 403 limit_exceeded, a limit.denied auditálva, nincs írás', function () {
    ($this->limit)('finance', 30_000);
    ($this->limit)('admin', 80_000);
    $payment = ($this->payment)();

    ($this->refund)($payment, ['amount' => '30001'])
        ->assertForbidden()
        ->assertJsonPath('type', 'https://ventpay.app/problems/limit_exceeded');

    expect(($this->refunds)())->toBe(0);

    $denied = DB::table('audit_logs')->where('action', 'limit.denied')->first();
    expect($denied)->not->toBeNull()
        ->and(json_decode((string) $denied->changes, true))->toMatchArray(['cause' => 'limit_exceeded', 'reference_minor' => 30_001, 'limit_minor' => 30_000]);

    // Pontosan a limit: átmegy. Az admin magasabb limitje a sajátja.
    ($this->refund)($payment, ['amount' => '30000'])->assertOk();
    ($this->refund)($payment, ['amount' => '50000'], 'admin')->assertOk();
});

it('sor nélkül a limit 0: a nem owner semmit nem térít vissza (fail-closed)', function () {
    $payment = ($this->payment)();

    ($this->refund)($payment, ['amount' => '1'])->assertForbidden()->assertJsonPath('type', 'https://ventpay.app/problems/limit_exceeded');

    expect(($this->refunds)())->toBe(0);
});

it('NAPI LIMIT: az összeg és az új tétel együtt a napi limit felett — 403 daily_limit_exceeded', function () {
    ($this->limit)('finance', 50_000, 70_000);
    $payment = ($this->payment)();

    ($this->refund)($payment, ['amount' => '50000'])->assertOk();
    ($this->refund)($payment, ['amount' => '30000'])
        ->assertForbidden()->assertJsonPath('type', 'https://ventpay.app/problems/daily_limit_exceeded');
    ($this->refund)($payment, ['amount' => '20000'])->assertOk();

    expect(($this->refunds)())->toBe(2);
});

it('a Domain által elutasított visszatérítés nem fogyasztja a napi keretet', function () {
    ($this->limit)('finance', 100_000, 100_000);
    $payment = ($this->payment)(40_000);

    // Több, mint a fizetés: a Domain RefundTooLarge-ja.
    ($this->refund)($payment, ['amount' => '50000'])->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/refund_too_large');
    ($this->refund)($payment, ['amount' => '40000'])->assertOk();

    expect((int) DB::table('role_limit_usages')->sum('used_minor'))->toBe(40_000);
});

it('PLAFON: soha több a visszatérítendőnél — részletek összege sem', function () {
    ($this->limit)('finance', 100_000, 1_000_000);
    $payment = ($this->payment)(90_000);

    ($this->refund)($payment, ['amount' => '60000'])->assertOk();
    ($this->refund)($payment, ['amount' => '30001'])->assertStatus(422);
    ($this->refund)($payment, ['amount' => '30000'])->assertOk();
    ($this->refund)($payment, ['amount' => '1'])->assertStatus(422);

    expect((int) DB::table('refunds')->sum('amount_minor'))->toBe(90_000);
});

it('STEP-UP: 100 000 Ft felett az owner is 403 step_up_required, a megerősítés címével — vészút nincs', function () {
    $payment = ($this->payment)(500_000);

    // Pontosan a küszöb: nincs step-up.
    ($this->refund)($payment, ['amount' => '100000'], 'owner')->assertOk();

    // Szigorúan fölötte: elutasítva, a kulcs elhasználatlan marad.
    $key = (string) Str::uuid();
    $refused = ($this->refund)($payment, ['amount' => '100001'], 'owner', $key)
        ->assertForbidden()
        ->assertJsonPath('type', 'https://ventpay.app/problems/step_up_required');

    $challenge = (string) $refused->json('challenge_id');
    expect($refused->json('step_up_url'))->toBe("/admin/step-up/{$challenge}")
        ->and($refused->json('expires_at'))->toBeString()
        ->and(DB::table('step_up_challenges')->where('id', $challenge)->value('state'))->toBe('pending');

    expect(($this->refunds)())->toBe(1)
        // A kulcs visszaadva: soha nem lett kész, a step-up után ugyanazzal újraküldhető.
        ->and(DB::table('idempotency_keys')->where('idempotency_key', $key)->whereNotNull('completed_at')->count())->toBe(0);
});

it('a nem owner a limit miatt akkor sem jut a step-upig — ha a limitjét a küszöb fölé emelték, ott step-up kell', function () {
    ($this->limit)('admin', 400_000);
    $payment = ($this->payment)(500_000);

    ($this->refund)($payment, ['amount' => '150000'], 'admin')
        ->assertForbidden()->assertJsonPath('type', 'https://ventpay.app/problems/step_up_required');
    ($this->refund)($payment, ['amount' => '400001'], 'admin')
        ->assertForbidden()->assertJsonPath('type', 'https://ventpay.app/problems/limit_exceeded');

    expect(($this->refunds)())->toBe(0);
});

it('devizás összegnél az Fx modul MNB-átváltása dönt, a rate id-val az auditban; árfolyam nélkül fail-closed', function () {
    ($this->limit)('finance', 100_000);
    $payment = ($this->payment)(100_000, 'EUR');

    app()->instance(Fx::class, new class implements Fx
    {
        public function convert(Money $amount, Currency $into, string $onDate): FxConversion
        {
            // 1 EUR = 400 HUF.
            return new FxConversion(Money::of($amount->amountMinor * 4, $into), $onDate, [new AppliedRate('rate-1', 'EUR', '400', 1, $onDate)]);
        }
    });

    // 100.00 EUR = 40 000 HUF: belefér; 300.00 EUR = 120 000 HUF: nem.
    ($this->refund)($payment, ['amount' => '300.00'])->assertForbidden();
    ($this->refund)($payment, ['amount' => '1.00'])->assertOk();

    $changes = json_decode((string) DB::table('audit_logs')->where('action', 'admin.refund.performed')->value('changes'), true);
    expect($changes['currency'])->toBe('EUR')
        ->and($changes['reference_minor'])->toBe(400)
        ->and($changes['fx_rate_ids'])->toBe(['rate-1']);

    app()->instance(Fx::class, new class implements Fx
    {
        public function convert(Money $amount, Currency $into, string $onDate): FxConversion
        {
            throw FxRateTooOld::for('EUR', '2026-01-01', $onDate, 5);
        }
    });

    ($this->refund)($payment, ['amount' => '1.00'])
        ->assertForbidden()->assertJsonPath('type', 'https://ventpay.app/problems/fx_rate_unavailable');

    expect(($this->refunds)())->toBe(1);
});

it('IDEMPOTENCIA: ugyanaz a kulcs egyszer térít, a második ugyanazt a választ kapja', function () {
    ($this->limit)('finance', 100_000);
    $payment = ($this->payment)();
    $key = (string) Str::uuid();

    $first = ($this->refund)($payment, ['amount' => '10000'], 'finance', $key)->assertOk();
    $second = ($this->refund)($payment, ['amount' => '10000'], 'finance', $key)->assertOk()->assertHeader('Idempotent-Replay', 'true');

    expect($second->getContent())->toBe($first->getContent())
        ->and(($this->refunds)())->toBe(1)
        ->and((int) DB::table('role_limit_usages')->sum('used_minor'))->toBe(10_000)
        ->and(DB::table('audit_logs')->where('action', 'admin.refund.performed')->count())->toBe(1);

    // Ugyanaz a kulcs másik összeggel: 422, semmi nem fut.
    ($this->refund)($payment, ['amount' => '20000'], 'finance', $key)->assertStatus(422);
    expect(($this->refunds)())->toBe(1);
});

it('PÁRHUZAMOS dupla küldés: két külön kulccsal csak az első fér a plafonba', function () {
    ($this->limit)('finance', 100_000, 1_000_000);
    $payment = ($this->payment)(50_000);

    // A kettős kattintás két kulccsal: csak egy térít, a másik a plafonon áll meg.
    ($this->refund)($payment, ['amount' => '50000'], 'finance', (string) Str::uuid())->assertOk();
    ($this->refund)($payment, ['amount' => '50000'], 'finance', (string) Str::uuid())->assertStatus(422);

    expect((int) DB::table('refunds')->sum('amount_minor'))->toBe(50_000)
        ->and((int) DB::table('role_limit_usages')->sum('used_minor'))->toBe(50_000);
});

it('másik tenant fizetése 404 — a limit, a step-up és a Domain előtt', function () {
    ($this->limit)('finance', 100_000);
    $foreign = ($this->payment)(50_000, 'HUF', $this->other->id);

    ($this->refund)($foreign, ['amount' => '1000'])->assertNotFound();

    expect(DB::table('refunds')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'admin.refund.performed')->count())->toBe(0);
});

it('a /v1-es gépi visszatérítés érintetlen (D14): a Domain-hívás se limitet, se step-upot nem kér', function () {
    // Nincs kötött admin-ember: a rendszer maga hív, ahogy egy gépi kliens kérése is.
    $payment = ($this->payment)(900_000);

    $refund = app(Payments::class)
        ->refund($payment, Money::of(750_000, new Currency('HUF', 0)), 'requested_by_customer', 'machine-1');

    expect($refund->amount->amountMinor)->toBe(750_000)
        ->and(DB::table('role_limit_usages')->count())->toBe(0);
});

it('JÓVÁÍRÁS: a Domain credit-jén át, kódolt okkal, az indoklás hivatkozás; a limit és a plafon érvényes', function () {
    ($this->limit)('finance', 5_000);
    $documentId = $this->createFinalizableDocument($this->tenant->id, 12_700, 2_700);
    app(BillingDocuments::class)->finalize($documentId);

    $credit = fn (array $body, string $as = 'finance', ?string $key = null) => $this
        ->withSession(($this->sessionAs)($as))
        ->withHeaders(['Idempotency-Key' => $key ?? (string) Str::uuid()])
        ->postJson("/admin/documents/{$documentId}/credit", $body + ['reason_code' => 'goodwill', 'reason' => 'Kiesett a szolgáltatás két napra.']);

    $credit(['amount' => '5001'])->assertForbidden()->assertJsonPath('type', 'https://ventpay.app/problems/limit_exceeded');
    $credit(['amount' => '12701'], 'owner')->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/credit_too_large');

    $key = (string) Str::uuid();
    $credit(['amount' => '5000'], 'finance', $key)->assertOk()->assertJsonPath('credited', true);
    $credit(['amount' => '5000'], 'finance', $key)->assertOk()->assertHeader('Idempotent-Replay', 'true');

    expect(DB::table('billing_document_credits')->count())->toBe(1)
        ->and(DB::table('billing_document_credits')->value('reason'))->toBe('goodwill');

    $audit = DB::table('audit_logs')->where('action', 'admin.credit.performed')->first();
    $changes = json_decode((string) $audit->changes, true);
    expect($changes)->not->toHaveKey('reason')
        ->and(app(Reasons::class)->find($changes['reason_ref']))->toBe('Kiesett a szolgáltatás két napra.');

    // A Domain saját audit-sora sem hordoz szabad szöveget.
    expect(DB::table('audit_logs')->where('action', 'billing_document.credited')->value('changes'))->not->toContain('Kiesett');
});

it('jóváírás: step-up kell a küszöb felett, másik tenant bizonylata 404', function () {
    $documentId = $this->createFinalizableDocument($this->tenant->id, 300_000, 63_000);
    app(BillingDocuments::class)->finalize($documentId);
    $foreign = app(TenantContext::class)->runFor($this->other->id, fn () => $this->createFinalizableDocument($this->other->id, 10_000, 2_000), Mode::Test);

    $post = fn (string $id, int $amount, string $as = 'owner') => $this
        ->withSession(($this->sessionAs)($as))
        ->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/admin/documents/{$id}/credit", ['amount' => (string) $amount, 'reason_code' => 'billing_error', 'reason' => 'Hibás tétel a számlán.']);

    $post($documentId, 100_001)->assertForbidden()->assertJsonPath('type', 'https://ventpay.app/problems/step_up_required');
    $post($foreign, 1_000)->assertNotFound();

    expect(DB::table('billing_document_credits')->count())->toBe(0);
});

it('EUR-nál a begépelt 12 tizenkét euró (1200 cent), nem 0,12 — a tizedes szöveget a szerver olvassa a pénznem kitevőjével', function () {
    ($this->limit)('finance', 100_000);
    $payment = ($this->payment)(100_000, 'EUR');
    app()->instance(Fx::class, new class implements Fx
    {
        public function convert(Money $amount, Currency $into, string $onDate): FxConversion
        {
            return new FxConversion(Money::of($amount->amountMinor * 4, $into), $onDate, [new AppliedRate('rate-1', 'EUR', '400', 1, $onDate)]);
        }
    });

    ($this->refund)($payment, ['amount' => '12'])->assertOk();
    ($this->refund)($payment, ['amount' => '12,5'])->assertOk();

    expect(DB::table('refunds')->orderBy('created_at')->pluck('amount_minor')->map(fn ($v) => (int) $v)->sort()->values()->all())->toBe([1200, 1250]);
});

it('a pénznem kitevőjéhez nem illő, nulla vagy nem tizedes összeg 422 az „amount” mezőn, és semmi nem íródik', function (string $currency, mixed $amount) {
    ($this->limit)('finance', 100_000);
    $payment = ($this->payment)(100_000, $currency);

    ($this->refund)($payment, ['amount' => $amount])->assertStatus(422)->assertJsonValidationErrors('amount');

    expect(($this->refunds)())->toBe(0);
})->with([
    'eur three decimals' => ['EUR', '12.345'],
    'huf has no decimals' => ['HUF', '12.5'],
    'zero' => ['EUR', '0.00'],
    'exponent' => ['EUR', '1e3'],
    'legacy minor field is not an amount' => ['HUF', null],
]);

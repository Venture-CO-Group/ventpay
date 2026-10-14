<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * A fizetések képernyője (specifikáció 20.1, 6): intent, kísérlet, refund,
 * dispute — és a tranzakció money railje (20.2).
 *
 * `finance` SZEREPKÖR. A szolgáltató belső azonosítói (`pi_…`, `re_…`, `dp_…`)
 * és az idempotencia-kulcsok SOHA nem mennek ki: a hetedik tiltás a
 * PSP-specifikus mezőt minden felületről kitiltja, ami nem gateway-adapter.
 */
beforeEach(function () {
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'pay-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    $this->huf = app(Currencies::class)->get('HUF');

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];
    $this->session = ($this->sessionAs)('finance');

    // Egy fizetés egy bizonylatra, közvetlen beszúrással — a képernyő
    // olvasását mérjük, nem a fizetési utat.
    $this->payment = function (string $state = 'succeeded', ?Carbon $createdAt = null, ?string $documentId = null): array {
        $documentId ??= $this->createBillingDocument($this->tenant->id, 'HUF');
        $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
        $id = (string) Str::uuid();
        $at = $createdAt ?? now();

        DB::table('payments')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
            'customer_id' => $customerId, 'state' => $state, 'amount_minor' => 16_510, 'currency' => 'HUF',
            'gateway_reference' => 'pi_titkos_szolgaltatoi_azonosito',
            'failure_code' => $state === 'failed' ? 'declined' : null,
            'settled_at' => $state === 'succeeded' ? $at : null,
            'created_at' => $at, 'updated_at' => $at,
        ]);

        return [$id, $documentId];
    };
});

it('a lista a fizetéseket mutatja, az összeg FORMÁZVA és a rail állapota a fizetés állapota', function () {
    [$id] = ($this->payment)('failed');

    $row = $this->withSession($this->session)->get('/admin/payments')->assertOk()->viewData('page')['props']['payments'][0];

    expect($row['id'])->toBe($id)
        ->and($row['state'])->toBe('failed')
        ->and($row['amount'])->toBe(Money::of(16_510, $this->huf)->displayIn('en'))
        ->and($row['customerName'])->toBe('Teszt Ügyfél')
        ->and($row['failureCode'])->toBe('declined');
});

it('a lista CSAK a rögzített mezőket viszi ki', function () {
    ($this->payment)();

    $row = $this->withSession($this->session)->get('/admin/payments')->viewData('page')['props']['payments'][0];

    expect(array_keys($row))->toEqualCanonicalizing([
        'id', 'billingDocumentId', 'customerId', 'customerName', 'state', 'amount', 'failureCode', 'settledAt', 'createdAt', 'attention',
    ]);
});

it('állapotra szűrhető, és az értelmetlen szűrő mindet mutatja', function () {
    ($this->payment)('succeeded');
    ($this->payment)('failed');

    $failed = $this->withSession($this->session)->get('/admin/payments?state=failed')->viewData('page')['props'];
    $junk = $this->withSession($this->session)->get('/admin/payments?state=%FF')->viewData('page')['props'];

    expect(array_column($failed['payments'], 'state'))->toBe(['failed'])
        ->and($junk['payments'])->toHaveCount(2)
        ->and($junk['state'])->toBeNull();
});

it('a részletnézet a kísérleteket, a visszatérítéseket és a vitákat mutatja — szolgáltatói azonosító nélkül', function () {
    [$id] = ($this->payment)();

    DB::table('payment_attempts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'payment_id' => $id, 'ordinal' => 1,
        'idempotency_key' => 'idem-titkos-kulcs', 'off_session' => true, 'state' => 'succeeded',
        'gateway_reference' => 'pi_titkos_kiserlet', 'attempted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('refunds')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'payment_id' => $id, 'amount_minor' => 1_000,
        'currency' => 'HUF', 'state' => 'succeeded', 'reason_code' => 'requested_by_customer',
        'gateway_reference' => 're_titkos_visszaterites', 'refunded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('disputes')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'payment_id' => $id,
        'gateway_reference' => 'dp_titkos_vita', 'state' => 'needs_response', 'reason' => 'fraudulent',
        'amount_minor' => 16_510, 'currency' => 'HUF', 'opened_at' => now(), 'respond_by' => now()->addDays(7),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $props = $this->withSession($this->session)->get("/admin/payments/{$id}")->assertOk()->viewData('page')['props'];

    expect($props['payment']['id'])->toBe($id)
        ->and($props['attempts'])->toHaveCount(1)
        ->and($props['attempts'][0])->toMatchArray(['ordinal' => 1, 'offSession' => true, 'state' => 'succeeded'])
        ->and($props['refunds'][0])->toMatchArray([
            'amount' => Money::of(1_000, $this->huf)->displayIn('en'), 'state' => 'succeeded', 'reasonCode' => 'requested_by_customer',
        ])
        ->and($props['disputes'][0])->toMatchArray([
            'state' => 'needs_response', 'amount' => Money::of(16_510, $this->huf)->displayIn('en'), 'withheld' => true,
            // HUMAN-QUEUE #92 (a): a DOMAIN reason now, not the provider's own
            // word — the fixture row happens to share Stripe's spelling (see
            // `DisputeReason`'s own docblock for why), but what goes out is
            // the mapped enum value, never `$row->reason` unmapped.
            'reason' => 'fraudulent',
        ]);

    $raw = json_encode($props, JSON_THROW_ON_ERROR);

    expect($raw)->not->toContain('pi_titkos')->not->toContain('re_titkos')->not->toContain('dp_titkos')
        ->not->toContain('idem-titkos-kulcs')->not->toContain('gatewayReference');
});

it('a readonly és a support NEM látja a fizetéseket — a finance igen', function () {
    [$id] = ($this->payment)();

    foreach (['readonly', 'support'] as $role) {
        $this->withSession(($this->sessionAs)($role))->get('/admin/payments')->assertForbidden();
        $this->withSession(($this->sessionAs)($role))->get("/admin/payments/{$id}")->assertForbidden();
    }

    $this->withSession($this->session)->get("/admin/payments/{$id}")->assertOk();
});

it('idegen, nem létező és értelmetlen azonosító 404 — pozitív kontrollal', function (string $bad) {
    [$own] = ($this->payment)();

    $this->withSession($this->session)->get("/admin/payments/{$own}")->assertOk();
    $this->withSession($this->session)->get('/admin/payments/'.rawurlencode($bad))->assertNotFound();
})->with(['nem létező' => '0192f4a0-0000-7000-8000-000000000099', 'nem uuid' => 'pi_123', 'sortörés' => "x\ny"]);

it('idegen bérlő fizetése 404', function () {
    $other = Tenant::create(['slug' => 'pay-beta', 'name' => 'Béta', 'timezone' => 'Europe/Budapest']);
    $foreign = app(TenantContext::class)->runFor($other->id, function () use ($other): string {
        $doc = $this->createBillingDocument($other->id, 'HUF');
        $id = (string) Str::uuid();
        DB::table('payments')->insert([
            'id' => $id, 'tenant_id' => $other->id, 'billing_document_id' => $doc,
            'customer_id' => DB::table('billing_documents')->where('id', $doc)->value('customer_id'),
            'state' => 'succeeded', 'amount_minor' => 1, 'currency' => 'HUF', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }, Mode::Test);
    [$own] = ($this->payment)();

    $this->withSession($this->session)->get("/admin/payments/{$own}")->assertOk();
    $this->withSession($this->session)->get("/admin/payments/{$foreign}")->assertNotFound();
});

it('a lapozás kurzoros, átfedés nélkül', function () {
    foreach (range(1, 3) as $_) {
        ($this->payment)();
    }

    $first = $this->withSession($this->session)->get('/admin/payments?limit=2')->viewData('page')['props'];
    $second = $this->withSession($this->session)->get('/admin/payments?limit=2&cursor='.$first['nextCursor'])->viewData('page')['props'];

    $a = array_column($first['payments'], 'id');
    $b = array_column($second['payments'], 'id');

    expect($a)->toHaveCount(2)->and($b)->toHaveCount(1)->and(array_intersect($a, $b))->toBe([]);
});

it('a kontraktus KÖTETLEN bérlő mellett semmit nem ad vissza', function () {
    ($this->payment)();
    app(TenantContext::class)->forget();

    expect(app(PaymentBrowse::class)->page()->payments)->toBe([]);
});

it('bérlő nélkül a választást kéri', function () {
    $props = $this->withSession([
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['finance']),
    ])->get('/admin/payments')->viewData('page')['props'];

    expect($props['tenant'])->toBeNull()->and($props['payments'])->toBe([]);
});

it('a BIZONYLAT részletnézete mutatja a hozzá tartozó fizetéseket és a visszatérítéseket', function () {
    // A c-2a nyitott kérdése: a „fizetés után jóváírva" mellé ott kell
    // lennie, mi ment vissza ténylegesen — különben a képernyő egy olyan
    // képernyőre mutatott, ami nem létezett.
    [$id, $documentId] = ($this->payment)();
    DB::table('refunds')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'payment_id' => $id, 'amount_minor' => 1_000,
        'currency' => 'HUF', 'state' => 'succeeded', 'reason_code' => 'requested_by_customer',
        'refunded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    // A FAILED refund moved no money. Counting it would tell a finance
    // reader a customer was paid back who was not.
    DB::table('refunds')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'payment_id' => $id, 'ordinal' => 2, 'amount_minor' => 500,
        'currency' => 'HUF', 'state' => 'failed', 'reason_code' => 'requested_by_customer',
        'failure_code' => 'insufficient_funds', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $props = $this->withSession($this->session)->get("/admin/documents/{$documentId}")->viewData('page')['props'];

    expect($props['payments'])->toHaveCount(1)
        ->and($props['payments'][0])->toMatchArray([
            'id' => $id, 'state' => 'succeeded', 'amount' => Money::of(16_510, $this->huf)->displayIn('en'),
            'refunded' => Money::of(1_000, $this->huf)->displayIn('en'),
        ]);
});

/**
 * Egy fizetésen mozgó pénz, ahogy a RENDSZER számolja — nem csak a sikeres
 * visszatérítés.
 *
 * A review mérte: 10 000 Ft sikeres fizetés, rajta 4 000 Ft `unknown`
 * visszatérítés és 6 000 Ft elvesztett vita — a képernyő egészséges sínt és
 * „0 Ft visszautalva"-t mutatott, miközben az írási oldal
 * (`committedOutflow`) ugyanezt a pénzt már elkötelezettnek számolja.
 */
function outflow_payment(object $test): array
{
    [$id, $documentId] = ($test->payment)();
    DB::table('payments')->where('id', $id)->update(['amount_minor' => 10_000]);
    DB::table('refunds')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $test->tenant->id, 'payment_id' => $id, 'ordinal' => 1,
        'amount_minor' => 4_000, 'currency' => 'HUF', 'state' => 'unknown', 'reason_code' => 'requested_by_customer',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('disputes')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $test->tenant->id, 'payment_id' => $id,
        'gateway_reference' => 'dp_1', 'state' => 'lost', 'amount_minor' => 6_000, 'currency' => 'HUF',
        'opened_at' => now(), 'resolved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return [$id, $documentId];
}

it('a részletnézet a FOLYAMATBAN lévő visszatérítést és a VISSZATARTOTT vitát is mutatja', function () {
    [$id] = outflow_payment($this);

    $payment = $this->withSession($this->session)->get("/admin/payments/{$id}")->viewData('page')['props']['payment'];

    expect($payment['refunded'])->toBe(Money::of(0, $this->huf)->displayIn('en'))
        ->and($payment['refundsInFlight'])->toBe(Money::of(4_000, $this->huf)->displayIn('en'))
        ->and($payment['withheld'])->toBe(Money::of(6_000, $this->huf)->displayIn('en'));
});

it('a lista és a bizonylat is JELZI, ha a pénz egy része nincs a helyén', function () {
    [$id, $documentId] = outflow_payment($this);
    [$clean] = ($this->payment)();

    $rows = collect($this->withSession($this->session)->get('/admin/payments')->viewData('page')['props']['payments'])->keyBy('id');
    $onDocument = $this->withSession($this->session)->get("/admin/documents/{$documentId}")->viewData('page')['props']['payments'][0];

    expect($rows[$id]['attention'])->toBeTrue()
        ->and($rows[$clean]['attention'])->toBeFalse()
        ->and($onDocument['refundsInFlight'])->toBe(Money::of(4_000, $this->huf)->displayIn('en'))
        ->and($onDocument['withheld'])->toBe(Money::of(6_000, $this->huf)->displayIn('en'));
});

it('egy ELŐZETES megkeresés és egy MEGNYERT vita nem visszatartott pénz', function (string $state) {
    [$id] = ($this->payment)();
    DB::table('disputes')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'payment_id' => $id,
        'gateway_reference' => 'dp_2', 'state' => $state, 'amount_minor' => 16_510, 'currency' => 'HUF',
        'opened_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $props = $this->withSession($this->session)->get("/admin/payments/{$id}")->viewData('page')['props'];

    expect($props['disputes'][0]['withheld'])->toBeFalse()
        ->and($props['payment']['withheld'])->toBe(Money::of(0, $this->huf)->displayIn('en'));
})->with(['warning_needs_response', 'won']);

it('más pénznemű visszatérítés nem számít bele a forintos összegbe', function () {
    [$id] = ($this->payment)();
    DB::table('refunds')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'payment_id' => $id, 'ordinal' => 1,
        'amount_minor' => 5_000, 'currency' => 'EUR', 'state' => 'succeeded', 'reason_code' => 'x',
        'refunded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $payment = $this->withSession($this->session)->get("/admin/payments/{$id}")->viewData('page')['props']['payment'];

    expect($payment['refunded'])->toBe(Money::of(0, $this->huf)->displayIn('en'));
});

it('egy elvesztett vita ÖNMAGÁBAN is figyelmet kelt, visszatérítés nélkül', function () {
    [$id] = ($this->payment)();
    DB::table('disputes')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'payment_id' => $id,
        'gateway_reference' => 'dp_3', 'state' => 'lost', 'amount_minor' => 16_510, 'currency' => 'HUF',
        'opened_at' => now(), 'resolved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $row = $this->withSession($this->session)->get('/admin/payments')->viewData('page')['props']['payments'][0];

    expect($row['attention'])->toBeTrue();
});

it('az admin a SZEMÉLY nyelvén szól — a böngészője szerint, és a képernyő ezt kapja (2026-09-28)', function () {
    $response = $this->withSession($this->session)->get('/admin/payments', ['Accept-Language' => 'hu-HU,hu;q=0.9']);

    expect($response->viewData('page')['props']['locale'])->toBe('hu')
        ->and($response->getContent())->toContain('<html lang="hu"');

    expect($this->withSession($this->session)->get('/admin/payments')->viewData('page')['props']['locale'])->toBe('en');
});

<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Dunning\Domain\Contracts\DunningBrowse;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * A dunning-képernyő (specifikáció 20.1, 7): folyamatban lévő kampányok és
 * ütemterv. A FELÜLBÍRÁLÁS nincs itt: az írás pénzügyi következménnyel, az
 * admin felület első ilyenje, és külön csomagot kap (PHASE.md).
 *
 * `finance` szerepkör: a behajtás pénzügyi művelet.
 */
beforeEach(function () {
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');
    config()->set('ventpay.dunning.schedule_days', [1, 3, 5, 7]);

    $this->tenant = Tenant::create(['slug' => 'dun-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];
    $this->session = ($this->sessionAs)('finance');

    // Egy behajtási folyamat egy bizonylatra, közvetlen beszúrással.
    $this->process = function (string $state = 'active', int $attempts = 2, ?Carbon $startedAt = null): array {
        $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
        $document = DB::table('billing_documents')->where('id', $documentId)->first();
        $id = (string) Str::uuid();
        $started = $startedAt ?? Carbon::parse('2026-09-01 10:00:00');
        $open = in_array($state, ['active', 'awaiting_customer'], true);

        DB::table('dunning_processes')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
            'subscription_id' => $document->subscription_id, 'customer_id' => $document->customer_id,
            'state' => $state, 'attempts' => $attempts, 'started_at' => $started,
            'next_attempt_at' => $state === 'active' ? $started->copy()->addDays(5) : null,
            'last_failure_code' => 'declined',
            'ended_at' => $open ? null : $started->copy()->addDays(10),
            'ended_reason' => $open ? null : 'schedule_spent',
            'created_at' => $started, 'updated_at' => $started,
        ]);

        return [$id, $documentId, (string) $document->subscription_id];
    };
});

it('a lista a folyamatokat mutatja: állapot, kísérlet, következő időpont, ügyfél', function () {
    [$id] = ($this->process)();

    $row = $this->withSession($this->session)->get('/admin/dunning')->assertOk()->viewData('page')['props']['processes'][0];

    expect($row)->toMatchArray([
        'id' => $id, 'state' => 'active', 'attempts' => 2, 'plannedAttempts' => 4,
        'customerName' => 'Teszt Ügyfél', 'lastFailureCode' => 'declined',
    ])->and($row['nextAttemptAt'])->not->toBeNull();
});

it('a lista CSAK a rögzített mezőket viszi ki', function () {
    ($this->process)();

    $row = $this->withSession($this->session)->get('/admin/dunning')->viewData('page')['props']['processes'][0];

    expect(array_keys($row))->toEqualCanonicalizing([
        'id', 'billingDocumentId', 'customerId', 'customerName', 'state', 'attempts', 'plannedAttempts',
        'nextAttemptAt', 'lastFailureCode', 'startedAt', 'endedAt',
    ]);
});

it('állapotra szűrhető; az értelmetlen szűrő mindet mutatja', function () {
    ($this->process)('active');
    ($this->process)('exhausted', 4);

    $active = $this->withSession($this->session)->get('/admin/dunning?state=active')->viewData('page')['props'];
    $junk = $this->withSession($this->session)->get('/admin/dunning?state=%0A')->viewData('page')['props'];

    expect(array_column($active['processes'], 'state'))->toBe(['active'])
        ->and($junk['processes'])->toHaveCount(2)->and($junk['state'])->toBeNull();
});

it('a részletnézet a kísérleteket és az ÜTEMTERVET mutatja — ugyanazzal a számítással, ami terhel', function () {
    [$id] = ($this->process)('active', 2);
    foreach ([1 => 'failed', 2 => 'skipped'] as $n => $outcome) {
        DB::table('dunning_attempts')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'dunning_process_id' => $id,
            'attempt' => $n, 'scheduled_for' => now(), 'attempted_at' => now(), 'outcome' => $outcome,
            'failure_code' => $outcome === 'failed' ? 'declined' : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $props = $this->withSession($this->session)->get("/admin/dunning/{$id}")->assertOk()->viewData('page')['props'];

    expect($props['attempts'])->toHaveCount(2)
        ->and(array_column($props['attempts'], 'outcome'))->toBe(['failed', 'skipped'])
        ->and($props['schedule'])->toHaveCount(4)
        ->and(array_column($props['schedule'], 'attempt'))->toBe([1, 2, 3, 4])
        ->and(array_column($props['schedule'], 'done'))->toBe([true, true, false, false])
        // The payment the attempt created is ours, but it is not needed here.
        ->and(json_encode($props))->not->toContain('payment_id');
});

it('a readonly és a support NEM látja — a finance igen', function () {
    [$id] = ($this->process)();

    foreach (['readonly', 'support'] as $role) {
        $this->withSession(($this->sessionAs)($role))->get('/admin/dunning')->assertForbidden();
        $this->withSession(($this->sessionAs)($role))->get("/admin/dunning/{$id}")->assertForbidden();
    }

    $this->withSession($this->session)->get("/admin/dunning/{$id}")->assertOk();
});

it('idegen, nem létező és értelmetlen azonosító 404 — pozitív kontrollal', function (string $bad) {
    [$own] = ($this->process)();

    $this->withSession($this->session)->get("/admin/dunning/{$own}")->assertOk();
    $this->withSession($this->session)->get('/admin/dunning/'.rawurlencode($bad))->assertNotFound();
})->with(['nem létező' => '0192f4a0-0000-7000-8000-000000000099', 'nem uuid' => 'x', 'sortörés' => "a\nb"]);

it('a lapozás kurzoros, átfedés nélkül', function () {
    foreach (range(1, 3) as $i) {
        ($this->process)('active', 1, Carbon::parse('2026-09-0'.$i.' 10:00:00'));
    }

    $first = $this->withSession($this->session)->get('/admin/dunning?limit=2')->viewData('page')['props'];
    $second = $this->withSession($this->session)->get('/admin/dunning?limit=2&cursor='.$first['nextCursor'])->viewData('page')['props'];

    $a = array_column($first['processes'], 'id');
    $b = array_column($second['processes'], 'id');

    expect($a)->toHaveCount(2)->and($b)->toHaveCount(1)->and(array_intersect($a, $b))->toBe([]);
});

it('a kontraktus KÖTETLEN bérlő mellett semmit nem ad vissza', function () {
    ($this->process)();
    app(TenantContext::class)->forget();

    expect(app(DunningBrowse::class)->page()->processes)->toBe([]);
});

it('a money rail dunning-lépése VÉGRE forrást kap: a folyamat kísérletszáma', function () {
    // M5.1b óta nyitott: a rail pulzusa a behajtási lépéssel gyorsul
    // (specifikáció 20.2), de nem volt olvasás, ami megmondta volna, hányadik
    // kísérletnél tart egy előfizetés. Most van.
    [, , $subscriptionId] = ($this->process)('active', 3);
    DB::table('subscriptions')->where('id', $subscriptionId)->update(['state' => 'past_due']);

    $row = collect($this->withSession($this->session)->get('/admin/subscriptions')->viewData('page')['props']['subscriptions'])
        ->firstWhere('id', $subscriptionId);

    expect($row['dunningStep'])->toBe(3);
});

it('lezárt folyamat nem ad lépést — a rail nem pulzál egy lezárt behajtásra', function () {
    [, , $subscriptionId] = ($this->process)('exhausted', 4);

    $row = collect($this->withSession($this->session)->get('/admin/subscriptions')->viewData('page')['props']['subscriptions'])
        ->firstWhere('id', $subscriptionId);

    expect($row['dunningStep'])->toBeNull();
});

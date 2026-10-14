<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Dunning\Domain\Contracts\DunningBrowse;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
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
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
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
        ->and(array_column($props['schedule'], 'step'))->toBe([1, 2, 3, 4])
        ->and(array_column($props['schedule'], 'status'))->toBe(['done', 'done', 'next', 'planned'])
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

/**
 * Az ütemterv azt mutatja, amit a rendszer TESZ — állapotonként.
 *
 * Az első alak minden lépést felsorolt, és csak annyit jelölt, hogy kész-e:
 * egy lopott kártya miatt leállított folyamat hátralévő három lépése
 * „tervezett"-ként állt, mintha még háromszor megterhelnénk; az ügyfélre váró
 * folyamat jövőbeli időpontokat mutatott; az elhalasztott kísérlet valódi
 * időpontja sehol nem látszott. A kód azt állította, hogy ez nem történhet
 * meg — nem volt mérve.
 */
function schedule_of(object $test, string $id): array
{
    return $test->withSession($test->session)->get("/admin/dunning/{$id}")->viewData('page')['props']['schedule'];
}

it('LEÁLLÍTOTT folyamatnál a hátralévő lépések ELMARADNAK — nem tervezettek', function (string $state) {
    [$id] = ($this->process)($state, 1);

    $schedule = schedule_of($this, $id);

    $rest = $state === 'recovered' ? 'not_needed' : 'cancelled';

    expect(array_column($schedule, 'status'))->toBe(['done', $rest, $rest, $rest])
        ->and(array_column(array_slice($schedule, 1), 'at'))->toBe([null, null, null]);
})->with(['stopped', 'exhausted', 'recovered']);

it('ÜGYFÉLRE VÁRÓ folyamatnál nincs időpont — a rendszer nem fog próbálkozni', function () {
    [$id] = ($this->process)('awaiting_customer', 1);

    $schedule = schedule_of($this, $id);

    expect(array_column($schedule, 'status'))->toBe(['done', 'awaiting_customer', 'awaiting_customer', 'awaiting_customer'])
        ->and(array_column(array_slice($schedule, 1), 'at'))->toBe([null, null, null]);
});

it('a KÖVETKEZŐ lépés a valódi next_attempt_at — egy elhalasztott kísérlet után is', function () {
    // Deferral: our side failed, the retry is an hour away — not the nominal
    // schedule day, which may already be in the past.
    [$id] = ($this->process)('active', 1);
    $retry = Carbon::parse('2026-09-24 15:00:00');
    DB::table('dunning_processes')->where('id', $id)->update(['next_attempt_at' => $retry]);

    $props = $this->withSession($this->session)->get("/admin/dunning/{$id}")->viewData('page')['props'];
    $next = collect($props['schedule'])->firstWhere('status', 'next');

    expect(Carbon::parse($next['at'])->equalTo($retry))->toBeTrue()
        // And the page carries it, for the template to show.
        ->and(Carbon::parse($props['process']['nextAttemptAt'])->equalTo($retry))->toBeTrue();
});

it('a KÉSZ lépés időpontja a tényleges kísérleté, nem újraszámolt', function () {
    [$id] = ($this->process)('active', 1);
    $actual = Carbon::parse('2026-09-02 11:37:00');
    // A skipped row first: it does not count as one of the customer's chances.
    DB::table('dunning_attempts')->insert([
        ['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'dunning_process_id' => $id, 'attempt' => 1,
            'scheduled_for' => $actual->copy()->subDay(), 'attempted_at' => $actual->copy()->subDay(), 'outcome' => 'skipped',
            'failure_code' => null, 'created_at' => now(), 'updated_at' => now()],
        ['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'dunning_process_id' => $id, 'attempt' => 2,
            'scheduled_for' => $actual, 'attempted_at' => $actual, 'outcome' => 'failed',
            'failure_code' => 'declined', 'created_at' => now(), 'updated_at' => now()],
    ]);

    $done = schedule_of($this, $id)[0];

    expect($done['status'])->toBe('done')->and(Carbon::parse($done['at'])->equalTo($actual))->toBeTrue();
});

it('két nyitott folyamatból a HALADÓBB adja a rail lépését — determinisztikusan', function () {
    [, $documentId, $subscriptionId] = ($this->process)('active', 3);
    // A second open process on the same subscription (another document).
    $second = $this->createBillingDocument($this->tenant->id, 'HUF');
    // The previous period's document: one live document per subscription
    // period is a constraint, and rightly.
    DB::table('billing_documents')->where('id', $second)->update([
        'subscription_id' => $subscriptionId,
        'period_start' => now()->subMonths(2), 'period_end' => now()->subMonth(),
    ]);
    DB::table('dunning_processes')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'billing_document_id' => $second,
        'subscription_id' => $subscriptionId,
        'customer_id' => DB::table('billing_documents')->where('id', $second)->value('customer_id'),
        'state' => 'active', 'attempts' => 0, 'started_at' => now(), 'next_attempt_at' => now()->addDay(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('subscriptions')->where('id', $subscriptionId)->update(['state' => 'past_due']);

    $row = collect($this->withSession($this->session)->get('/admin/subscriptions')->viewData('page')['props']['subscriptions'])
        ->firstWhere('id', $subscriptionId);

    expect($row['dunningStep'])->toBe(3);
});

it('a lépés CSAK lejárt (past_due) előfizetésnél megy ki — a readonly lista ennyit lát', function () {
    // The rail pulses for past-due subscriptions (spec 20.2); an active one
    // with a stray open process has no pulse to drive. The subscription list
    // is readonly-visible, so the number goes out only where it is needed.
    [, , $subscriptionId] = ($this->process)('active', 2);

    $row = collect($this->withSession($this->session)->get('/admin/subscriptions')->viewData('page')['props']['subscriptions'])
        ->firstWhere('id', $subscriptionId);

    expect($row['state'])->toBe('active')->and($row['dunningStep'])->toBeNull();
});

it('a nevező soha nem kisebb a megtett kísérleteknél — rövidített ütemterv után sem', function () {
    [$id] = ($this->process)('active', 3);
    config()->set('ventpay.dunning.schedule_days', [1, 3]);

    $row = $this->withSession($this->session)->get('/admin/dunning')->viewData('page')['props']['processes'][0];

    expect($row['attempts'])->toBe(3)->and($row['plannedAttempts'])->toBeGreaterThanOrEqual(3);

    // And the next charge still shows: the sweep will make it.
    $next = collect(schedule_of($this, $id))->firstWhere('status', 'next');

    expect($next)->not->toBeNull()->and($next['step'])->toBe(4);
});

it('IDEGEN bérlő folyamata 404, és a lépése nem látszik — pozitív kontrollal', function () {
    $other = Tenant::create(['slug' => 'dun-beta', 'name' => 'Béta', 'timezone' => 'Europe/Budapest']);
    $foreign = app(TenantContext::class)->runFor($other->id, function () use ($other): string {
        $doc = $this->createBillingDocument($other->id, 'HUF');
        $row = DB::table('billing_documents')->where('id', $doc)->first();
        $id = (string) Str::uuid();
        DB::table('dunning_processes')->insert([
            'id' => $id, 'tenant_id' => $other->id, 'billing_document_id' => $doc,
            'subscription_id' => $row->subscription_id, 'customer_id' => $row->customer_id,
            'state' => 'active', 'attempts' => 2, 'started_at' => now(), 'next_attempt_at' => now()->addDay(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }, Mode::Test);
    [$own] = ($this->process)();

    $this->withSession($this->session)->get("/admin/dunning/{$own}")->assertOk();
    $this->withSession($this->session)->get("/admin/dunning/{$foreign}")->assertNotFound();
    expect($this->withSession($this->session)->get('/admin/dunning')->viewData('page')['props']['processes'])->toHaveCount(1);
});

it('egy SZÜNETELT kísérlet a részletnézetben megjelenik — nem 500 (HUMAN-QUEUE #71 b)', function () {
    [$id] = ($this->process)('active', 0);
    DB::table('dunning_attempts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'dunning_process_id' => $id,
        'attempt' => 1, 'scheduled_for' => now(), 'attempted_at' => now(), 'outcome' => 'paused',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $props = $this->withSession($this->session)->get("/admin/dunning/{$id}")->assertOk()->viewData('page')['props'];

    expect(array_column($props['attempts'], 'outcome'))->toBe(['paused']);
});

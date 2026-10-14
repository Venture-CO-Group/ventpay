<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * A dunning felülbírálása (specifikáció 20.1, 7; tulajdonosi döntés 2026-09-24):
 * az admin felület első pénzmozgató írása.
 *
 * `finance` szerepkör, KÖTELEZŐ szöveges indoklás, audit (ki, mikor, miért,
 * miből mi lett), idempotencia-kulcs. Két művelet, és egyik sem terhel
 * közvetlenül:
 *  - ÁTÜTEMEZÉS: a következő kísérlet most, vagy egy későbbi időpontban — a
 *    terhelést a szokásos futás végzi, a foglalással (c-3d1), ugyanazokkal az
 *    őrökkel;
 *  - LEÁLLÍTÁS: a behajtás vége, a mi okunkkal.
 *
 * Élő foglalás alatt — egy futás épp a szolgáltatónál van — mindkettő
 * elutasítva: az a kísérlet már úton van.
 */
beforeEach(function () {
    Queue::fake();
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');
    config()->set('ventpay.dunning.schedule_days', [1, 3, 5, 7]);
    Carbon::setTestNow(Carbon::parse('2026-09-03T09:00:00+02:00'));

    $this->tenant = Tenant::create(['slug' => 'ovr-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role, ?string $tenantId = null): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $tenantId ?? $this->tenant->id,
    ];
    $this->session = ($this->sessionAs)('finance');

    $this->process = function (string $state = 'active', ?string $tenantId = null): string {
        $tenantId ??= $this->tenant->id;
        $documentId = $this->createBillingDocument($tenantId, 'HUF');
        $document = DB::table('billing_documents')->where('id', $documentId)->first();
        $id = (string) Str::uuid();
        $started = Carbon::parse('2026-09-01T08:00:00Z');

        DB::table('dunning_processes')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'billing_document_id' => $documentId,
            'subscription_id' => $document->subscription_id, 'customer_id' => $document->customer_id,
            'state' => $state, 'attempts' => 1, 'started_at' => $started,
            'next_attempt_at' => $state === 'active' ? Carbon::parse('2026-09-06T08:00:00Z') : null,
            'last_failure_code' => 'insufficient_funds',
            'ended_at' => in_array($state, ['active', 'awaiting_customer'], true) ? null : $started,
            'ended_reason' => in_array($state, ['active', 'awaiting_customer'], true) ? null : 'paid',
            'created_at' => $started, 'updated_at' => $started,
        ]);

        return $id;
    };

    $this->post = fn (string $path, array $data, ?string $key = null, ?array $session = null) => $this
        ->withSession($session ?? $this->session)
        ->withHeaders($key === '' ? [] : ['Idempotency-Key' => $key ?? (string) Str::uuid()])
        ->post($path, $data);
});

afterEach(fn () => Carbon::setTestNow());

it('ÁTÜTEMEZÉS most: a következő kísérlet most esedékes, és az audit megmondja, ki, miért, miből mire', function () {
    $id = ($this->process)();

    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'now', 'reason' => 'Az ügyfél telefonált, új kártyát adott meg.'])
        ->assertRedirect("/admin/dunning/{$id}");

    $row = DB::table('dunning_processes')->where('id', $id)->first();
    expect(Carbon::parse((string) $row->next_attempt_at)->equalTo(Carbon::now()))->toBeTrue()
        ->and($row->state)->toBe('active');

    $audit = DB::table('audit_logs')->where('action', 'dunning.rescheduled')->first();
    $changes = json_decode((string) $audit->changes, true);

    expect($audit->actor_type)->toBe('member')
        // The pseudonymous ventSSO subject — never an e-mail address.
        ->and($audit->actor_id)->toBe('sso-anna')
        ->and($audit->resource_id)->toBe($id)
        // The reference only (HUMAN-QUEUE #72) — never the text itself, which
        // lives in `reasons` and is pruned on its own retention.
        ->and($changes)->not->toHaveKey('reason')
        ->and($changes['reason_ref'])->toBeString()
        ->and(app(Reasons::class)->find($changes['reason_ref']))->toBe('Az ügyfél telefonált, új kártyát adott meg.')
        ->and($changes['from'])->toBe('2026-09-06T08:00:00+00:00')
        ->and($changes['to'])->toBe(Carbon::now()->utc()->toIso8601String());
});

it('ÁTÜTEMEZÉS későbbre: a megadott időpontra, legfeljebb harminc nappal előre', function () {
    $id = ($this->process)();

    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'at', 'at' => '2026-09-15T10:00:00+02:00', 'reason' => 'Fizetésnap után próbáljuk újra.'])
        ->assertRedirect("/admin/dunning/{$id}");

    expect(Carbon::parse((string) DB::table('dunning_processes')->where('id', $id)->value('next_attempt_at'))
        ->equalTo(Carbon::parse('2026-09-15T08:00:00Z')))->toBeTrue();

    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'at', 'at' => '2026-12-01T10:00:00+01:00', 'reason' => 'Túl messzire toljuk.'])
        ->assertSessionHasErrors('at', null, 'reschedule');

    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'at', 'at' => '2026-09-01T10:00:00+02:00', 'reason' => 'Múltbeli időpont nem lehet.'])
        ->assertSessionHasErrors('at', null, 'reschedule');
});

it('LEÁLLÍTÁS: a folyamat a mi okunkkal áll meg, esemény és audit indoklással', function () {
    $id = ($this->process)();

    ($this->post)("/admin/dunning/{$id}/stop", ['reason' => 'Részletfizetésben állapodtunk meg.'])
        ->assertRedirect("/admin/dunning/{$id}");

    $row = DB::table('dunning_processes')->where('id', $id)->first();
    expect($row->state)->toBe('stopped')
        ->and($row->ended_reason)->toBe('admin_override')
        ->and($row->next_attempt_at)->toBeNull()
        ->and(DB::table('outbox_events')->where('name', 'dunning.stopped')->count())->toBe(1);

    $audit = DB::table('audit_logs')->where('action', 'dunning.stopped_by_admin')->first();
    $changes = json_decode((string) $audit->changes, true);
    expect($changes)->not->toHaveKey('reason')
        ->and($changes['reason_ref'])->toBeString()
        ->and(app(Reasons::class)->find($changes['reason_ref']))->toBe('Részletfizetésben állapodtunk meg.')
        ->and($changes['state_before'])->toBe('active')
        ->and($audit->actor_type)->toBe('member')
        ->and($audit->actor_id)->toBe('sso-anna');
});

it('az ügyfélre váró folyamat is leállítható', function () {
    $id = ($this->process)('awaiting_customer');

    ($this->post)("/admin/dunning/{$id}/stop", ['reason' => 'Az ügyfél jelezte, hogy felmond.'])->assertRedirect();

    expect(DB::table('dunning_processes')->where('id', $id)->value('state'))->toBe('stopped');
});

it('indoklás nélkül (vagy túl röviden) nincs írás', function (array $data) {
    $id = ($this->process)();

    ($this->post)("/admin/dunning/{$id}/stop", $data)->assertSessionHasErrors('reason', null, 'stop');

    expect(DB::table('dunning_processes')->where('id', $id)->value('state'))->toBe('active')
        ->and(DB::table('audit_logs')->where('action', 'like', 'dunning.%')->count())->toBe(0);
})->with([
    'hiányzik' => [[]],
    'túl rövid' => [['reason' => 'mert']],
]);

it('idempotencia-kulcs nélkül nincs írás', function () {
    $id = ($this->process)();

    ($this->post)("/admin/dunning/{$id}/stop", ['reason' => 'Részletfizetésben állapodtunk meg.'], '')->assertStatus(400);

    expect(DB::table('dunning_processes')->where('id', $id)->value('state'))->toBe('active');
});

it('UGYANAZ a kulcs kétszer: egy írás, egy audit — a második ugyanazt a választ kapja', function () {
    $id = ($this->process)();
    $key = (string) Str::uuid();

    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'now', 'reason' => 'Az ügyfél telefonált, új kártyát adott meg.'], $key)->assertRedirect("/admin/dunning/{$id}");
    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'now', 'reason' => 'Az ügyfél telefonált, új kártyát adott meg.'], $key)->assertRedirect("/admin/dunning/{$id}");

    expect(DB::table('audit_logs')->where('action', 'dunning.rescheduled')->count())->toBe(1);
});

it('ugyanaz a kulcs MÁS kéréssel: elutasítva', function () {
    $id = ($this->process)();
    $key = (string) Str::uuid();

    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'now', 'reason' => 'Az ügyfél telefonált, új kártyát adott meg.'], $key)->assertRedirect();
    ($this->post)("/admin/dunning/{$id}/stop", ['reason' => 'Részletfizetésben állapodtunk meg.'], $key)->assertStatus(422);

    expect(DB::table('dunning_processes')->where('id', $id)->value('state'))->toBe('active');
});

it('élő foglalás alatt — egy futás épp a szolgáltatónál van — mindkét művelet elutasítva', function (string $path, array $data) {
    $id = ($this->process)();
    DB::table('dunning_processes')->where('id', $id)->update([
        'attempt_claimed_at' => now(),
        'attempt_claimed_for' => DB::raw('next_attempt_at'),
    ]);

    // Told on the screen, in the form's own error bag — not a raw error page.
    ($this->post)("/admin/dunning/{$id}/{$path}", $data)->assertSessionHasErrors(['override' => 'in_flight'], null, $path);

    expect(DB::table('dunning_processes')->where('id', $id)->value('state'))->toBe('active')
        ->and(DB::table('audit_logs')->where('action', 'like', 'dunning.%')->count())->toBe(0);
})->with([
    'átütemezés' => ['reschedule', ['when' => 'now', 'reason' => 'Az ügyfél telefonált, új kártyát adott meg.']],
    'leállítás' => ['stop', ['reason' => 'Részletfizetésben állapodtunk meg.']],
]);

it('lezárt folyamat nem írható felül', function () {
    $id = ($this->process)('recovered');

    ($this->post)("/admin/dunning/{$id}/stop", ['reason' => 'Részletfizetésben állapodtunk meg.'])->assertSessionHasErrors(['override' => 'not_overridable'], null, 'stop');
    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'now', 'reason' => 'Az ügyfél telefonált, új kártyát adott meg.'])->assertSessionHasErrors(['override' => 'not_overridable'], null, 'reschedule');
});

it('az ügyfélre váró folyamat nem ütemezhető át — az ügyfél lépése kell hozzá', function () {
    $id = ($this->process)('awaiting_customer');

    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'now', 'reason' => 'Az ügyfél telefonált, új kártyát adott meg.'])->assertSessionHasErrors(['override' => 'not_overridable'], null, 'reschedule');
});

it('a readonly és a support nem írhat felül — a finance igen', function () {
    $id = ($this->process)();

    foreach (['readonly', 'support'] as $role) {
        ($this->post)("/admin/dunning/{$id}/stop", ['reason' => 'Részletfizetésben állapodtunk meg.'], null, ($this->sessionAs)($role))->assertForbidden();
    }

    expect(DB::table('dunning_processes')->where('id', $id)->value('state'))->toBe('active');
});

it('másik bérlő folyamata és egy nem-azonosító: 404', function () {
    $other = Tenant::create(['slug' => 'ovr-beta', 'name' => 'Béta Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($other->id, Mode::Test);
    $foreign = ($this->process)('active', $other->id);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    ($this->post)("/admin/dunning/{$foreign}/stop", ['reason' => 'Részletfizetésben állapodtunk meg.'])->assertNotFound();
    ($this->post)('/admin/dunning/nem-uuid/stop', ['reason' => 'Részletfizetésben állapodtunk meg.'])->assertNotFound();

    app(TenantContext::class)->bind($other->id, Mode::Test);
    expect(DB::table('dunning_processes')->where('id', $foreign)->value('state'))->toBe('active');
});

it('a részletnézet megmondja, melyik felülbírálás elérhető — ugyanazokkal az állapotokkal, amiket az írás kikényszerít', function (string $state, bool $reschedule, bool $stop) {
    $id = ($this->process)($state);

    $overrides = $this->withSession($this->session)->get("/admin/dunning/{$id}")->assertOk()->viewData('page')['props']['overrides'];

    expect($overrides)->toBe(['reschedule' => $reschedule, 'stop' => $stop, 'maxDaysAhead' => 30]);
})->with([
    'aktív' => ['active', true, true],
    'ügyfélre vár' => ['awaiting_customer', false, true],
    'visszaszerzett' => ['recovered', false, false],
]);

it('egy validációs hiba után UGYANAZZAL a kulccsal a javított kérés átmegy — a kulcs nem ragad be', function () {
    $id = ($this->process)();
    $key = (string) Str::uuid();

    ($this->post)("/admin/dunning/{$id}/stop", ['reason' => 'mert'], $key)->assertSessionHasErrors('reason', null, 'stop');
    ($this->post)("/admin/dunning/{$id}/stop", ['reason' => 'Részletfizetésben állapodtunk meg.'], $key)->assertRedirect("/admin/dunning/{$id}");

    expect(DB::table('dunning_processes')->where('id', $id)->value('state'))->toBe('stopped')
        ->and(DB::table('audit_logs')->where('action', 'dunning.stopped_by_admin')->count())->toBe(1);
});

it('egy elutasított felülbírálás (élő foglalás) után ugyanazzal a kulccsal később átmegy', function () {
    $id = ($this->process)();
    $key = (string) Str::uuid();
    DB::table('dunning_processes')->where('id', $id)->update(['attempt_claimed_at' => now(), 'attempt_claimed_for' => DB::raw('next_attempt_at')]);

    ($this->post)("/admin/dunning/{$id}/stop", ['reason' => 'Részletfizetésben állapodtunk meg.'], $key)->assertSessionHasErrors(['override' => 'in_flight'], null, 'stop');

    DB::table('dunning_processes')->where('id', $id)->update(['attempt_claimed_at' => null, 'attempt_claimed_for' => null]);
    ($this->post)("/admin/dunning/{$id}/stop", ['reason' => 'Részletfizetésben állapodtunk meg.'], $key)->assertRedirect("/admin/dunning/{$id}");

    expect(DB::table('dunning_processes')->where('id', $id)->value('state'))->toBe('stopped');
});

it('az eltolás nélküli időpont a BÉRLŐ zónájában értendő — ahogy a datetime-local mező küldi', function () {
    $id = ($this->process)();

    // Friday 23:00 in Budapest, as the field sends it: no offset.
    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'at', 'at' => '2026-09-11T23:00', 'reason' => 'Péntek este próbáljuk.'])
        ->assertRedirect("/admin/dunning/{$id}");

    expect(Carbon::parse((string) DB::table('dunning_processes')->where('id', $id)->value('next_attempt_at'))
        ->equalTo(Carbon::parse('2026-09-11T21:00:00Z')))->toBeTrue();
});

it('hétvégére nem ütemez, ha a bérlő csak munkanapon terhel — a következő munkanap kísérleti órájára tolja', function () {
    config()->set('ventpay.dunning.business_hours_only', true);
    $id = ($this->process)();

    // Sunday 03:00 in Budapest.
    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'at', 'at' => '2026-09-06T03:00', 'reason' => 'Vasárnap hajnalban próbálnánk.'])
        ->assertRedirect("/admin/dunning/{$id}");

    $next = Carbon::parse((string) DB::table('dunning_processes')->where('id', $id)->value('next_attempt_at'))->setTimezone('Europe/Budapest');
    expect($next->format('Y-m-d H:i'))->toBe('2026-09-07 10:00');

    $changes = json_decode((string) DB::table('audit_logs')->where('action', 'dunning.rescheduled')->value('changes'), true);
    expect($changes['requested'])->toBe('2026-09-06T01:00:00+00:00')
        ->and($changes['to'])->toBe('2026-09-07T08:00:00+00:00');
});

it('egy nemrég megkérdezett kártyát nem lehet azonnal újra kérdeztetni — minimális szünet a legutóbbi kísérlet óta', function () {
    config()->set('ventpay.dunning.override_min_interval_hours', 4);
    $id = ($this->process)();
    DB::table('dunning_attempts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'dunning_process_id' => $id,
        'attempt' => 1, 'scheduled_for' => now()->subHours(2), 'attempted_at' => now()->subHours(2),
        'outcome' => 'failed', 'failure_code' => 'insufficient_funds',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'now', 'reason' => 'Az ügyfél telefonált, új kártyát adott meg.'])
        ->assertSessionHasErrors(['override' => 'too_soon'], null, 'reschedule');

    // Two hours later the interval has passed.
    Carbon::setTestNow(now()->addHours(2)->addMinute());
    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'now', 'reason' => 'Az ügyfél telefonált, új kártyát adott meg.'])
        ->assertRedirect("/admin/dunning/{$id}");
});

it('egy lejárt foglalás mellett a felülbírálás átmegy', function () {
    $id = ($this->process)();
    DB::table('dunning_processes')->where('id', $id)->update([
        'attempt_claimed_at' => now()->subHours(3),
        'attempt_claimed_for' => DB::raw('next_attempt_at'),
    ]);

    ($this->post)("/admin/dunning/{$id}/stop", ['reason' => 'Részletfizetésben állapodtunk meg.'])->assertRedirect("/admin/dunning/{$id}");

    expect(DB::table('dunning_processes')->where('id', $id)->value('state'))->toBe('stopped');
});

it('munkamenet-bérlő nélkül nincs írás', function () {
    $id = ($this->process)();

    ($this->post)("/admin/dunning/{$id}/stop", ['reason' => 'Részletfizetésben állapodtunk meg.'], null, [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['finance']),
    ])->assertNotFound();

    expect(DB::table('dunning_processes')->where('id', $id)->value('state'))->toBe('active');
});

it('a minimális szünet a BEÁLLÍTOTT időpontra vonatkozik — egy napokkal későbbre ütemezés nemrég bukott kártyánál is átmegy', function () {
    config()->set('ventpay.dunning.override_min_interval_hours', 4);
    $id = ($this->process)();
    DB::table('dunning_attempts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'dunning_process_id' => $id,
        'attempt' => 1, 'scheduled_for' => now()->subHours(2), 'attempted_at' => now()->subHours(2),
        'outcome' => 'failed', 'failure_code' => 'insufficient_funds',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    // Payday is on the 15th: six days out, far past the floor.
    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'at', 'at' => '2026-09-15T10:00', 'reason' => 'Fizetésnap után próbáljuk újra.'])
        ->assertRedirect("/admin/dunning/{$id}")
        ->assertSessionHasNoErrors();

    // But a moment still inside the floor is refused.
    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'at', 'at' => now()->setTimezone('Europe/Budapest')->addHour()->format('Y-m-d\TH:i'), 'reason' => 'Egy óra múlva próbálnánk.'])
        ->assertSessionHasErrors(['override' => 'too_soon'], null, 'reschedule');
});

it('a siker után a képernyő megkapja, mire lett ténylegesen ütemezve — a bérlő zónájában', function () {
    config()->set('ventpay.dunning.business_hours_only', true);
    $id = ($this->process)();

    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'at', 'at' => '2026-09-06T03:00', 'reason' => 'Vasárnap hajnalban próbálnánk.']);

    $overridden = $this->withSession($this->session + ['overridden' => session('overridden')])
        ->get("/admin/dunning/{$id}")->viewData('page')['props']['overridden'];

    expect($overridden)->toBe(['action' => 'reschedule', 'at' => '2026-09-07T10:00:00+02:00', 'moved' => true]);
});

it('az időpont szigorú formátumú — relatív szöveg (tomorrow, +2 hours) nem csúszik át', function (string $at) {
    $id = ($this->process)();

    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'at', 'at' => $at, 'reason' => 'Relatív időpontot próbálunk.'])
        ->assertSessionHasErrors('at', null, 'reschedule');
})->with(['tomorrow', '+2 hours', '@1790000000', '2026-09-31T10:00']);

it('egy függőben lévő (deferred, fizetéssel) kísérlet is kérdezésnek számít a minimális szünetnél', function () {
    config()->set('ventpay.dunning.override_min_interval_hours', 4);
    $id = ($this->process)();
    DB::table('dunning_attempts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'dunning_process_id' => $id,
        'attempt' => 1, 'scheduled_for' => now()->subHour(), 'attempted_at' => now()->subHour(),
        'outcome' => 'deferred', 'payment_id' => (string) Str::uuid(),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'now', 'reason' => 'Az ügyfél telefonált, új kártyát adott meg.'])
        ->assertSessionHasErrors(['override' => 'too_soon'], null, 'reschedule');
});

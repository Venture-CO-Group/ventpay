<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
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
    app(TenantContext::class)->bind($this->tenant->id);

    $this->sessionAs = fn (string $role, ?string $tenantId = null): array => [
        RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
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
        ->and($audit->resource_id)->toBe($id)
        ->and($changes['reason'])->toBe('Az ügyfél telefonált, új kártyát adott meg.')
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
        ->assertSessionHasErrors('at');

    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'at', 'at' => '2026-09-01T10:00:00+02:00', 'reason' => 'Múltbeli időpont nem lehet.'])
        ->assertSessionHasErrors('at');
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

    $changes = json_decode((string) DB::table('audit_logs')->where('action', 'dunning.stopped_by_admin')->value('changes'), true);
    expect($changes['reason'])->toBe('Részletfizetésben állapodtunk meg.');
});

it('az ügyfélre váró folyamat is leállítható', function () {
    $id = ($this->process)('awaiting_customer');

    ($this->post)("/admin/dunning/{$id}/stop", ['reason' => 'Az ügyfél jelezte, hogy felmond.'])->assertRedirect();

    expect(DB::table('dunning_processes')->where('id', $id)->value('state'))->toBe('stopped');
});

it('indoklás nélkül (vagy túl röviden) nincs írás', function (array $data) {
    $id = ($this->process)();

    ($this->post)("/admin/dunning/{$id}/stop", $data)->assertSessionHasErrors('reason');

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

    ($this->post)("/admin/dunning/{$id}/{$path}", $data)->assertStatus(409);

    expect(DB::table('dunning_processes')->where('id', $id)->value('state'))->toBe('active')
        ->and(DB::table('audit_logs')->where('action', 'like', 'dunning.%')->count())->toBe(0);
})->with([
    'átütemezés' => ['reschedule', ['when' => 'now', 'reason' => 'Az ügyfél telefonált, új kártyát adott meg.']],
    'leállítás' => ['stop', ['reason' => 'Részletfizetésben állapodtunk meg.']],
]);

it('lezárt folyamat nem írható felül', function () {
    $id = ($this->process)('recovered');

    ($this->post)("/admin/dunning/{$id}/stop", ['reason' => 'Részletfizetésben állapodtunk meg.'])->assertStatus(409);
    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'now', 'reason' => 'Az ügyfél telefonált, új kártyát adott meg.'])->assertStatus(409);
});

it('az ügyfélre váró folyamat nem ütemezhető át — az ügyfél lépése kell hozzá', function () {
    $id = ($this->process)('awaiting_customer');

    ($this->post)("/admin/dunning/{$id}/reschedule", ['when' => 'now', 'reason' => 'Az ügyfél telefonált, új kártyát adott meg.'])->assertStatus(409);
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
    app(TenantContext::class)->bind($other->id);
    $foreign = ($this->process)('active', $other->id);
    app(TenantContext::class)->bind($this->tenant->id);

    ($this->post)("/admin/dunning/{$foreign}/stop", ['reason' => 'Részletfizetésben állapodtunk meg.'])->assertNotFound();
    ($this->post)('/admin/dunning/nem-uuid/stop', ['reason' => 'Részletfizetésben állapodtunk meg.'])->assertNotFound();

    app(TenantContext::class)->bind($other->id);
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

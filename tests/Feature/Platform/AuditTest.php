<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\TenantContextMissing;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->audit = app(AuditLog::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
});

it('rögzíti, hogy ki, mit, mivel csinált', function () {
    $this->audit->record(
        action: 'subscription.canceled',
        resourceType: 'subscription',
        resourceId: 'sub_1',
        actor: AuditActor::member('sso-1', 'HU'),
        changes: ['status' => ['active', 'canceled']],
    );

    /** @var object{action: string, resource_type: string, resource_id: string, actor_type: string, actor_id: string, actor_country: string, changes: string, trace_id: string} $row */
    $row = DB::table('audit_logs')->first();

    expect($row->action)->toBe('subscription.canceled')
        ->and($row->resource_type)->toBe('subscription')
        ->and($row->resource_id)->toBe('sub_1')
        ->and($row->actor_type)->toBe('member')
        ->and($row->actor_id)->toBe('sso-1')
        ->and($row->actor_country)->toBe('HU')
        ->and($row->trace_id)->not->toBeNull()
        ->and(json_decode((string) $row->changes, true))->toBe(['status' => ['active', 'canceled']]);
});

it('az előtte-utána diffet tárolja, nem a teljes rekordot', function () {
    $this->audit->recordChange(
        action: 'plan.updated',
        resourceType: 'plan',
        resourceId: 'plan_1',
        actor: AuditActor::system(),
        before: ['name' => 'Régi', 'interval' => 'month', 'active' => true],
        after: ['name' => 'Új', 'interval' => 'month', 'active' => true],
    );

    /** @var object{changes: string} $row */
    $row = DB::table('audit_logs')->first();

    // Csak ami változott: a diff olvasható, a teljes rekord kétszer nem.
    expect(json_decode((string) $row->changes, true))->toBe(['name' => ['Régi', 'Új']]);
});

it('a tenantot a kontextus adja, nem a hívó', function () {
    $this->audit->record('customer.created', 'customer', 'cus_1', AuditActor::system());

    expect(DB::table('audit_logs')->value('tenant_id'))->toBe($this->tenant->id);
});

it('tenant kötés nélkül nem ír auditsort', function () {
    $this->context->forget();

    expect(fn () => $this->audit->record('customer.created', 'customer', 'cus_1', AuditActor::system()))
        ->toThrow(TenantContextMissing::class);
});

it('az auditsor nem módosítható — a DB fogja, nem az alkalmazás', function () {
    $this->audit->record('customer.created', 'customer', 'cus_1', AuditActor::system());

    expect(fn () => DB::update('update audit_logs set action = ?', ['hamisítva']))
        ->toThrow(QueryException::class);
});

it('az auditsor nem törölhető', function () {
    $this->audit->record('customer.created', 'customer', 'cus_1', AuditActor::system());

    expect(fn () => DB::delete('delete from audit_logs'))->toThrow(QueryException::class);
});

it('az append-only a grantben él, nem triggerben', function () {
    foreach (['update', 'delete', 'truncate'] as $privilege) {
        /** @var object{granted: bool} $result */
        $result = DB::selectOne(
            'select has_table_privilege(current_user, ?, ?) as granted',
            ['audit_logs', $privilege]
        );

        expect($result->granted)->toBeFalse("Az audit_logs táblán {$privilege} jog van");
    }

    foreach (['select', 'insert'] as $privilege) {
        /** @var object{granted: bool} $result */
        $result = DB::selectOne(
            'select has_table_privilege(current_user, ?, ?) as granted',
            ['audit_logs', $privilege]
        );

        expect($result->granted)->toBeTrue();
    }
});

it('nem tárol nyers IP-t, csak országkódot', function () {
    $columns = array_map(
        fn (object $c): string => (string) $c->column_name,
        DB::select(
            "select column_name from information_schema.columns
             where table_schema = 'public' and table_name = 'audit_logs'"
        )
    );

    expect($columns)->toContain('actor_country')
        ->and($columns)->not->toContain('ip_address')
        ->and($columns)->not->toContain('ip');
});

it('egy kérésen belül minden auditsor ugyanazt a trace_id-t viseli', function () {
    $this->audit->record('a.happened', 'thing', '1', AuditActor::system());
    $this->audit->record('b.happened', 'thing', '2', AuditActor::system());

    $traceIds = DB::table('audit_logs')->pluck('trace_id')->unique();

    expect($traceIds)->toHaveCount(1);
});

it('a szolgáltató-kliens is azonosítható aktor', function () {
    $this->audit->record('report.read', 'report', 'mrr', AuditActor::serviceClient('ventos'));

    /** @var object{actor_type: string, actor_id: string} $row */
    $row = DB::table('audit_logs')->first();

    expect($row->actor_type)->toBe('service_client')
        ->and($row->actor_id)->toBe('ventos');
});

it('változás nélküli írásra nem ír sort', function () {
    $this->audit->recordChange(
        action: 'plan.updated',
        resourceType: 'plan',
        resourceId: 'plan_1',
        actor: AuditActor::system(),
        before: ['name' => 'Ugyanaz'],
        after: ['name' => 'Ugyanaz'],
    );

    // Egy „semmi nem változott" sor csak zajt tesz az auditba.
    expect(DB::table('audit_logs')->count())->toBe(0);
});

it('az eltávolított mezőt is diffként rögzíti', function () {
    $this->audit->recordChange(
        action: 'plan.updated',
        resourceType: 'plan',
        resourceId: 'plan_1',
        actor: AuditActor::system(),
        before: ['name' => 'Terv', 'trial_days' => 14],
        after: ['name' => 'Terv'],
    );

    /** @var object{changes: string} $row */
    $row = DB::table('audit_logs')->first();

    expect(json_decode((string) $row->changes, true))->toBe(['trial_days' => [14, null]]);
});

it('tiltott kulcsnevű értéket nem ír be, hanem kimaszkol', function (string $field) {
    $this->audit->recordChange(
        action: 'payment_method.updated',
        resourceType: 'payment_method',
        resourceId: 'pm_1',
        actor: AuditActor::system(),
        before: [$field => 'régi'],
        // Sentinel, nem valódi alakú kártyaszám: a tizennégy tiltás szerint a
        // repóban sehol nem lehet PAN — a maszkolás a kulcsnév alapján dönt,
        // tehát ez pontosan ugyanazt bizonyítja.
        after: [$field => 'MUST-NOT-BE-STORED'],
    );

    /** @var object{changes: string} $row */
    $row = DB::table('audit_logs')->first();

    expect((string) $row->changes)->not->toContain('MUST-NOT-BE-STORED')
        ->and((string) $row->changes)->toContain('[redacted]');
})->with([
    'card_number', 'cardNumber', 'customer_card_number', 'pan', 'cvv', 'cvc',
    'password', 'api_key', 'stripe_secret', 'access_token', 'iban',
]);

it('a hasonló, de ártalmatlan mezőneveket olvashatóan hagyja', function (string $field) {
    $this->audit->recordChange(
        action: 'plan.updated',
        resourceType: 'plan',
        resourceId: 'plan_1',
        actor: AuditActor::system(),
        before: [$field => 'régi'],
        after: [$field => 'új'],
    );

    /** @var object{changes: string} $row */
    $row = DB::table('audit_logs')->first();

    expect((string) $row->changes)->toContain('új');
})->with(['plan', 'company', 'panel_layout', 'expansion']);

it('a beágyazott tiltott kulcsot is kimaszkolja', function () {
    $this->audit->record(
        action: 'gateway_account.updated',
        resourceType: 'gateway_account',
        resourceId: 'ga_1',
        actor: AuditActor::system(),
        changes: ['credentials' => ['api_key' => ['old_key', 'new_key']]],
    );

    /** @var object{changes: string} $row */
    $row = DB::table('audit_logs')->first();

    expect((string) $row->changes)->not->toContain('new_key')
        ->and((string) $row->changes)->toContain('[redacted]');
});

it('a túl hosszú értéket levágja — a diff nem payload-tároló', function () {
    $this->audit->record(
        action: 'webhook.received',
        resourceType: 'webhook',
        resourceId: 'wh_1',
        actor: AuditActor::system(),
        changes: ['body' => str_repeat('x', 2_000)],
    );

    /** @var object{changes: string} $row */
    $row = DB::table('audit_logs')->first();

    expect(strlen((string) $row->changes))->toBeLessThan(1_000);
});

it('az aktor azonosítója pszeudonim, nem e-mail cím', function () {
    // Egy e-mail cím egy nyolc évig tartott, alkalmazásból nem törölhető
    // táblában nem pszeudonimizált azonosító.
    expect(fn () => AuditActor::member('director@ventureco.group'))
        ->toThrow(InvalidArgumentException::class);
});

it('a napló sorrendje azonos időbélyeg mellett is egyértelmű', function () {
    // Az append-only napló azért létezik, hogy megmondja, mi UTÁN mi történt.
    // Egy kérésen belül minden sor ugyanazt a `created_at`-et kapja — a
    // `now()` a kérésre befagy —, tehát időbélyeg szerint rendezve a válasz
    // véletlenszerű volt, és a katalógus auditteszte ezen ingadozott.
    Carbon::setTestNow(Carbon::parse('2026-03-01T12:00:00Z'));

    foreach (['first', 'second', 'third', 'fourth'] as $index => $action) {
        $this->audit->record(
            action: $action,
            resourceType: 'probe',
            resourceId: 'probe_'.$index,
            actor: AuditActor::system(),
        );
    }

    // A premissza kimondva: tényleg egyetlen időbélyeg van, tehát a sorrendet
    // nem az adja.
    expect(DB::table('audit_logs')->pluck('created_at')->unique())->toHaveCount(1)
        ->and(DB::table('audit_logs')->orderBy('sequence')->pluck('action')->all())
        ->toBe(['first', 'second', 'third', 'fourth']);

    Carbon::setTestNow();
});

it('a sorszámot az alkalmazás nem írhatja felül', function () {
    // Ha az alkalmazás megadhatná, a sorrend ugyanúgy állítható volna, mint a
    // többi mező — és a napló épp attól napló, hogy nem az.
    $this->audit->record(
        action: 'probe',
        resourceType: 'probe',
        resourceId: 'probe_1',
        actor: AuditActor::system(),
    );

    expect(fn () => DB::update('update audit_logs set sequence = 1'))
        ->toThrow(QueryException::class);
});

it('az audit-sor a kötött világot rögzíti (ADR 0004)', function () {
    $tenant = Tenant::create(['slug' => 'aud-'.Str::random(4), 'name' => 'Audit', 'timezone' => 'UTC']);
    $context = app(TenantContext::class);

    foreach ([Mode::Test, Mode::Live] as $mode) {
        $context->runFor($tenant->id, fn () => app(AuditLog::class)->record(
            action: 'probe.world', resourceType: 'probe', resourceId: $mode->value,
            actor: AuditActor::system(),
        ), $mode);
    }

    $rows = $context->runFor($tenant->id, fn () => DB::table('audit_logs')->where('action', 'probe.world')->pluck('livemode', 'resource_id')->all(), Mode::Test);

    expect(array_map(fn ($v): bool => (bool) $v, $rows))->toEqual(['test' => false, 'live' => true]);
});
